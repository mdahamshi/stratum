<?php

namespace App\Services\Deploy;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Shared\RootTree;
use App\Support\CommandFailure;
use App\Support\ShellQuote;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Host-side staging phase for one plan project.
 *
 * Stages compose files + .env, moves bind/volume data into the deploy root,
 * and writes the docker-compose.override.yml with volume/dump mounts.
 *
 * @phpstan-import-type Project from \App\Contracts\StackDatabaseBooterInterface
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
     * }  $project  One element of DeploymentPlanner::build()['projects'] (extends Project with verification-specific keys)
     * @param  array<string, mixed>|null  $verificationOptions  When set, rewrite for same-host verification and write the verification override instead of the deploy override.
     * @return list<string> Deduped container_name entries from the staged compose files
     *
     * @throws RuntimeException If any command fails or compose rewriting fails.
     */
    public function stage(Server $target, array $project, ?array $verificationOptions = null): array
    {
        $this->projectName = $project['project'];
        $composeDir = $project['compose_dir'];
        $deployPath = $project['deploy_path'];
        $volumesDir = $deployPath.'/volumes';

        $externalNetworks = [];

        $containerNames = [];

        // 0. Prepare the deploy root boundary through RootTree (root-written tree
        //    protocol): compose_dir, volumes dir, every bind destination dirname,
        //    and every volume destination dirname. The uid/gid probes run through
        //    RootTree::resolveIdentity (best-effort: a failed or invalid probe
        //    yields null, prepareAll returns false with its bool deliberately
        //    ignored, and the checked mkdir -p below surfaces connection
        //    failures; a dead connection propagates from the probe itself). The
        //    prep itself stays best-effort: its result is ignored and the
        //    stage's own mkdir -p below remains an idempotent no-op that still
        //    surfaces the original error if preparation failed.
        $pathsToPrepare = [$composeDir, $volumesDir];
        foreach ($project['binds'] as $bind) {
            $pathsToPrepare[] = dirname($bind['destination']);
        }
        foreach ($project['volumes'] as $volume) {
            $pathsToPrepare[] = dirname($volume['destination']);
        }
        $this->rootTree ??= new RootTree($this->executor);

        // Probe uid/gid once for RootTree::prepareAll and RootTree::move calls (amortizes the SSH round trip).
        $identity = $this->rootTree->resolveIdentity($target, null, null);

        $uid = $identity['uid'] ?? '';
        $gid = $identity['gid'] ?? '';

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
                foreach (DeployComposeRewriter::externalNetworks($yaml) as $networkName) {
                    $externalNetworks[$networkName] = true;
                }
            }

            // Collect container_name entries declared in the staged compose file
            // (parse in PHP, never on the host) so the deployer can detect stacks
            // that are already running on the target.
            foreach (DeployComposeRewriter::containerNames($yaml) as $containerName) {
                $containerNames[] = $containerName;
            }

            // Staged basenames for env_file resolution: file destination basenames
            // plus '.env' when the project carries an env file.
            $stagedBasenames = array_values(array_unique(array_merge(
                array_map(static fn (array $f): string => basename((string) $f['destination']), $project['files']),
                $project['env'] !== null ? ['.env'] : []
            )));

            // Rewrite the compose file
            $rewriter = new DeployComposeRewriter($project['working_dir'], $bindMap);
            $rewritten = $verificationOptions !== null
                ? $rewriter->rewriteForVerification($yaml, $source, $verificationOptions)
                : $rewriter->rewrite($yaml, $source, $stagedBasenames);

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
                $this->conditionalMove($target, $bind['source'], $bind['destination'], $uid, $gid);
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

            $this->conditionalMove($target, $volume['source'], $volume['destination'], $uid, $gid);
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
                    $this->executeChecked($target, 'docker network create '.ShellQuote::quote($networkName), 'already exists');
                }
            }
        }

        return array_values(array_unique($containerNames));
    }

    /**
     * Build the override YAML content.
     *
     * @param  Project  $project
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
     * Execute a command and throw on non-zero exit code, unless the failure is
     * tolerated (raw stderr contains the tolerated substring).
     *
     * @param  string|null  $tolerated  When non-null and the command fails with
     *                                  raw stderr containing this substring, the
     *                                  result is returned instead of throwing.
     *
     * @throws RuntimeException If the command fails and is not tolerated.
     */
    private function executeChecked(Server $target, string $command, ?string $tolerated = null): CommandResult
    {
        $result = $this->executor->execute($target, $command);
        if ($result->failed()) {
            if ($tolerated !== null && str_contains(strtolower($result->stderr), $tolerated)) {
                return $result;
            }

            CommandFailure::throwUnlessSuccessful($result, "deploy bundle stage failed for project {$this->projectName}");
        }

        return $result;
    }

    /**
     * Conditionally move a source path to a destination via RootTree.
     *
     * Runs an existence-conditional command as the SSH user:
     * - If destination exists: skip (no-op)
     * - If source exists: prepare parent dir and emit MOVE sentinel
     * - Else: skip (no-op)
     *
     * On MOVE sentinel, invokes RootTree::move (root mv + non-recursive chown).
     *
     * @throws RuntimeException If RootTree::move fails.
     */
    private function conditionalMove(Server $target, string $source, string $destination, string $uid, string $gid): void
    {
        $cmd = 'if [ -e '.ShellQuote::quote($destination).' ]; then true; elif [ -e '.ShellQuote::quote($source).' ]; then mkdir -p '.ShellQuote::quote(dirname($destination)).' && echo MOVE; else true; fi';
        $result = $this->executeChecked($target, $cmd);
        if (str_contains($result->stdout, 'MOVE')) {
            if (! $this->rootTree->move($target, $source, $destination, $uid, $gid)) {
                throw new RuntimeException("deploy bundle stage failed for project {$this->projectName}: root tree move failed");
            }
        }
    }
}
