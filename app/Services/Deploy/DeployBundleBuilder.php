<?php

namespace App\Services\Deploy;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Services\Shared\RootTree;
use App\Support\ShellQuote;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Host-side staging phase for one plan project.
 *
 * Stages compose files + .env, moves bind/volume data into the deploy root,
 * and writes the docker-compose.override.yml with volume/dump mounts.
 */
class DeployBundleBuilder
{
    public function __construct(private readonly ServerExecutor $executor) {}

    private ?RootTree $rootTree = null;

    private string $projectName = '';

    /**
     * Stage the deployment bundle on the target server.
     *
     * @param  array{
     *     project: string,
     *     working_dir: string,
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{source: string, destination: string}>,
     *     env: array{source: string, destination: string}|null,
     *     services: list<array{name: string, image: string, engine: string|null}>,
     *     binds: list<array{host_path: string, source: string, destination: string, move: bool}>,
     *     volumes: list<array{key: string, source: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     * @param  array<string, mixed>|null  $verificationOptions  When set, rewrite for same-host verification and write the verification override instead of the deploy override.
     *
     * @throws RuntimeException If any command fails or compose rewriting fails.
     */
    public function stage(Server $target, array $project, ?array $verificationOptions = null): void
    {
        $this->projectName = $project['project'];
        $composeDir = $project['compose_dir'];
        $deployPath = $project['deploy_path'];
        $volumesDir = $deployPath.'/volumes';

        $externalNetworks = [];

        // 0. Prepare the deploy root boundary through RootTree (root-written tree
        //    protocol): compose_dir, volumes dir, every bind destination dirname,
        //    and every volume destination dirname. Best-effort; the stage's own
        //    mkdir -p below remains as an idempotent no-op and still surfaces
        //    the original error if preparation failed.
        $pathsToPrepare = [$composeDir, $volumesDir];
        foreach ($project['binds'] as $bind) {
            $pathsToPrepare[] = dirname($bind['destination']);
        }
        foreach ($project['volumes'] as $volume) {
            $pathsToPrepare[] = dirname($volume['destination']);
        }
        $this->rootTree ??= new RootTree($this->executor);

        // Probe uid/gid once for RootTree::prepareAll and RootTree::move calls (amortizes the SSH round trip).
        $uidResult = $this->executeChecked($target, 'id -u');
        $gidResult = $this->executeChecked($target, 'id -g');
        $uid = trim($uidResult->stdout);
        $gid = trim($gidResult->stdout);

        $this->rootTree->prepareAll($target, $pathsToPrepare, $uid, $gid);

        // 1. Create directories
        $this->executeChecked($target, 'mkdir -p '.ShellQuote::quote($composeDir).' '.ShellQuote::quote($volumesDir));

        // Build bind map for rewriting: host_path => bind destination
        $bindMap = [];
        foreach ($project['binds'] as $bind) {
            $bindMap[$bind['host_path']] = $bind['destination'];
        }

        // 2. Stage compose files with rewriting
        foreach ($project['files'] as $file) {
            $source = $file['source'];
            $destination = $file['destination'];

            // Read the compose file
            $result = $this->executeChecked($target, 'cat '.ShellQuote::quote($source));
            $yaml = $result->stdout;

            // Collect top-level networks declared as external so they can be
            // pre-created on the target (parse in PHP, never on the host).
            if ($verificationOptions === null) {
                try {
                    $parsedCompose = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
                } catch (\Throwable) {
                    $parsedCompose = null;
                }
                if (is_array($parsedCompose) && isset($parsedCompose['networks']) && is_array($parsedCompose['networks'])) {
                    foreach ($parsedCompose['networks'] as $networkKey => $networkDef) {
                        if (! is_string($networkKey) || $networkKey === '') {
                            continue;
                        }
                        $isExternal = false;
                        $networkName = $networkKey;
                        if (is_array($networkDef)) {
                            if (array_key_exists('external', $networkDef)) {
                                $external = $networkDef['external'];
                                if ($external === true || is_array($external)) {
                                    $isExternal = true;
                                }
                            }
                            if (isset($networkDef['name']) && is_string($networkDef['name']) && $networkDef['name'] !== '') {
                                $networkName = $networkDef['name'];
                            } elseif (is_array($networkDef['external'] ?? null) && isset($networkDef['external']['name']) && is_string($networkDef['external']['name']) && $networkDef['external']['name'] !== '') {
                                $networkName = $networkDef['external']['name'];
                            }
                        }
                        if ($isExternal) {
                            $externalNetworks[$networkName] = true;
                        }
                    }
                }
            }

            // Rewrite the compose file
            $rewriter = new DeployComposeRewriter($project['working_dir'], $bindMap);
            $rewritten = $verificationOptions !== null
                ? $rewriter->rewriteForVerification($yaml, $source, $verificationOptions)
                : $rewriter->rewrite($yaml, $source);

            // Write the rewritten compose file using base64 encoding
            $encoded = base64_encode($rewritten);
            $quotedEncoded = ShellQuote::quote($encoded);
            $quotedDestination = ShellQuote::quote($destination);
            $this->executeChecked($target, "printf %s {$quotedEncoded} | base64 -d > {$quotedDestination}");
        }

        // 3. Copy .env unchanged (not rewritten)
        if ($project['env'] !== null) {
            $this->executeChecked($target, 'cp -p '.ShellQuote::quote($project['env']['source']).' '.ShellQuote::quote($project['env']['destination']));
        }

        // 4. Move bind data
        foreach ($project['binds'] as $bind) {
            if ($bind['move']) {
                // Conditional move: if dest exists, skip; elif source exists, move via
                // RootTree (root mv + non-recursive chown); else skip. Existence checks
                // run as the SSH user (world-readable tree); the dirname mkdir stays.
                $cmd = 'if [ -e '.ShellQuote::quote($bind['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($bind['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($bind['destination'])).' && echo MOVE; else true; fi';
                $result = $this->executeChecked($target, $cmd);
                if (str_contains($result->stdout, 'MOVE')) {
                    if (! $this->rootTree->move($target, $bind['source'], $bind['destination'], $uid, $gid)) {
                        throw new RuntimeException("deploy bundle stage failed for project {$this->projectName}: root tree move failed");
                    }
                }
            } else {
                // move=false: always rm -rf && mkdir -p (clean destination for database dump import)
                $this->executeChecked($target, 'rm -rf '.ShellQuote::quote($bind['destination']).' && mkdir -p '.ShellQuote::quote($bind['destination']));
            }
        }

        // 5. Move volume data (same conditional logic as move=true binds).
        // When destination === source (verification volumes whose restored source
        // path is mounted directly) there is nothing to move — skip.
        foreach ($project['volumes'] as $volume) {
            if ($volume['destination'] === $volume['source']) {
                continue;
            }

            $cmd = 'if [ -e '.ShellQuote::quote($volume['destination']).' ]; then true; elif [ -e '.ShellQuote::quote($volume['source']).' ]; then mkdir -p '.ShellQuote::quote(dirname($volume['destination'])).' && echo MOVE; else true; fi';
            $result = $this->executeChecked($target, $cmd);
            if (str_contains($result->stdout, 'MOVE')) {
                if (! $this->rootTree->move($target, $volume['source'], $volume['destination'], $uid, $gid)) {
                    throw new RuntimeException("deploy bundle stage failed for project {$this->projectName}: root tree move failed");
                }
            }
        }

        // 6. Write docker-compose.override.yml. Verification always writes its
        //    own override (internal network + scratch mounts); deploy keeps the
        //    original volumes/databases condition.
        $override = null;
        if ($verificationOptions !== null) {
            $override = DeployComposeRewriter::verificationOverrideYaml($verificationOptions);
        } elseif ($project['volumes'] !== [] || $project['databases'] !== []) {
            $override = $this->buildOverrideYaml($project);
        }

        if ($override !== null) {
            $encoded = base64_encode($override);
            $quotedEncoded = ShellQuote::quote($encoded);
            $overridePath = $deployPath.'/docker-compose.override.yml';
            $quotedOverridePath = ShellQuote::quote($overridePath);
            $this->executeChecked($target, "printf %s {$quotedEncoded} | base64 -d > {$quotedOverridePath}");
        }

        // Pre-create declared external networks on the target (deploy path only).
        if ($verificationOptions === null) {
            foreach (array_keys($externalNetworks) as $networkName) {
                $inspectResult = $this->executor->execute($target, 'docker network inspect '.ShellQuote::quote($networkName));
                if ($inspectResult->failed()) {
                    $this->executeChecked($target, 'docker network create '.ShellQuote::quote($networkName));
                }
            }
        }
    }

    /**
     * Build the override YAML content.
     *
     * @param  array{
     *     databases: list<array{service: string, dump_source: string, dump_mount: string}>,
     *     volumes: list<array{key: string, destination: string}>,
     * }  $project
     * @return string YAML content
     */
    private function buildOverrideYaml(array $project): string
    {
        $data = [];

        // Services map (for databases)
        if ($project['databases'] !== []) {
            $data['services'] = [];
            foreach ($project['databases'] as $db) {
                $serviceName = $db['service'];
                $dumpDir = dirname($db['dump_source']);
                $dumpMount = $db['dump_mount'];
                $data['services'][$serviceName] = [
                    'volumes' => [
                        "{$dumpDir}:{$dumpMount}:ro",
                    ],
                ];
            }
        }

        // Volumes map (for named volumes)
        if ($project['volumes'] !== []) {
            $data['volumes'] = [];
            foreach ($project['volumes'] as $volume) {
                $data['volumes'][$volume['key']] = [
                    'driver_opts' => [
                        'type' => 'none',
                        'o' => 'bind',
                        'device' => $volume['destination'],
                    ],
                ];
            }
        }

        return Yaml::dump($data, 4, 2);
    }

    /**
     * Execute a command and throw on non-zero exit code.
     *
     * @throws RuntimeException If the command fails.
     */
    private function executeChecked(Server $target, string $command): CommandResult
    {
        $result = $this->executor->execute($target, $command);
        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("deploy bundle stage failed for project {$this->projectName}: {$errorTail}");
        }

        return $result;
    }
}
