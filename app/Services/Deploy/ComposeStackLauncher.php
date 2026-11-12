<?php

namespace App\Services\Deploy;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Support\CommandRedactor;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Launcher for a single docker compose project stack.
 *
 * Encapsulates the start/fail surface for one plan project:
 * - assertNotRunning: guards against already-running containers
 * - pull: detached image pull via helper container + RemoteContainerProbe
 * - up: detached compose up via helper container + RemoteContainerProbe, with down-on-failure
 * - down: best-effort non-detached compose down (never -v)
 * - lastLogTail: bounded, scrubbed log tail from most recent pull/up failure
 *
 * @internal
 */
final class ComposeStackLauncher
{
    private string $lastLogTail = '';

    public function __construct(
        protected ServerExecutor $executor,
        protected ComposeCommandBuilder $compose,
        protected RemoteContainerProbe $probe,
    ) {}

    /**
     * Assert no containers are running for the project.
     *
     * Runs `docker compose ps -q` non-detached with a 60s timeout.
     * Exit 0 with non-empty trimmed stdout throws RuntimeException (running containers).
     * Exit 0 with empty/whitespace stdout passes (stopped containers allowed).
     * Non-zero exit throws RuntimeException carrying the compose error text
     * (stderr, falling back to stdout).
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     *
     * @throws RuntimeException If the project already has running containers (exit 0, non-empty stdout)
     * @throws RuntimeException If the compose ps command fails (non-zero exit); message carries the compose error text
     */
    public function assertNotRunning(Server $target, array $project): void
    {
        $psCmd = $this->compose->build($project, 'ps -q');
        $result = $this->executor->execute($target, $psCmd, 60);

        if ($result->exitCode !== 0) {
            $errorText = trim($result->stderr) !== '' ? $result->stderr : $result->stdout;

            throw new RuntimeException("project {$project['slug']}: ".trim($errorText));
        }

        if (trim($result->stdout) !== '') {
            throw new RuntimeException("project {$project['slug']} already has running containers");
        }
    }

    /**
     * Pull images for the project via a detached helper container.
     *
     * Runs `docker compose pull` in a detached helper container named
     * `stratum-deploy-pull-<slug>-<uniqid>`, polls to completion via
     * RemoteContainerProbe, captures logs on failure, removes the container,
     * and throws on non-zero exit.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     * @param  list<string>|null  $services  Service names to pull; null pulls all
     *
     * @throws RuntimeException If image pull fails
     */
    public function pull(Server $target, array $project, ?array $services = null): void
    {
        $containerName = $this->helperContainerName('pull', $project['slug']).'-'.uniqid();
        $subcommand = 'pull';
        if ($services !== null) {
            $subcommand .= ' '.implode(' ', $services);
        }
        $pullCmd = $this->compose->build($project, $subcommand, true, $containerName);

        $pollOptions = PollOptions::simple(
            Config::get('deploy.up_timeout_seconds'),
            Config::get('deploy.db_poll_interval_ms')
        );

        $pollResult = $this->probe->runAndPoll($target, $containerName, $pullCmd, $pollOptions);

        try {
            if (! $pollResult->isSuccess()) {
                $this->lastLogTail = $this->captureFailureLogs($target, $containerName, $pollResult);
                throw new RuntimeException("image pull failed for project {$project['slug']}");
            }
        } finally {
            $this->probe->cleanupContainer($target, $containerName);
        }
    }

    /**
     * Bring up the project via a detached helper container.
     *
     * Runs `docker compose up -d` in a detached helper container named
     * `stratum-deploy-up-<slug>-<uniqid>`, polls to completion via
     * RemoteContainerProbe, captures logs on failure, runs `down` best-effort,
     * removes the container, and throws on non-zero exit.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     *
     * @throws RuntimeException If compose up fails
     */
    public function up(Server $target, array $project): void
    {
        $containerName = $this->helperContainerName('up', $project['slug']).'-'.uniqid();
        $upCmd = $this->compose->build($project, 'up -d', true, $containerName);

        $pollOptions = PollOptions::simple(
            Config::get('deploy.up_timeout_seconds'),
            Config::get('deploy.db_poll_interval_ms')
        );

        $pollResult = $this->probe->runAndPoll($target, $containerName, $upCmd, $pollOptions);

        try {
            if (! $pollResult->isSuccess()) {
                $this->lastLogTail = $this->captureFailureLogs($target, $containerName, $pollResult);

                // Best-effort down before throwing
                $this->down($target, $project);

                throw new RuntimeException("compose up failed for project {$project['slug']}");
            }
        } finally {
            $this->probe->cleanupContainer($target, $containerName);
        }
    }

    /**
     * Bring down the project non-detached.
     *
     * Runs `docker compose down` (never `down -v`) with a 300s timeout.
     * Non-zero exit is swallowed (best-effort cleanup).
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     */
    public function down(Server $target, array $project): void
    {
        $downCmd = $this->compose->build($project, 'down');
        $this->executor->execute($target, $downCmd, 300);
        // Non-zero exit is intentionally swallowed
    }

    /**
     * Return the bounded, scrubbed log tail from the most recent pull/up failure.
     *
     * Returns empty string when nothing has failed yet.
     */
    public function lastLogTail(): string
    {
        return $this->lastLogTail;
    }

    /**
     * Capture and scrub failure logs, preferring launch_error for launch failures.
     *
     * Returns a scrubbed tail bounded to config('deploy.log_tail_lines') lines.
     */
    private function captureFailureLogs(
        Server $target,
        string $containerName,
        ContainerPollResult $pollResult
    ): string {
        // For launch failures, the container may not exist; use the launch error
        if ($pollResult->health_status === 'launch_failed' && $pollResult->launch_error !== null) {
            $raw = $pollResult->launch_error;
        } else {
            $raw = $this->fetchLogs($target, $containerName);
        }

        // Redact credentials first, then tail by lines (not kilobytes)
        $redacted = CommandRedactor::redact($raw);
        $maxLines = (int) Config::get('deploy.log_tail_lines', 200);

        $lines = explode("\n", $redacted);
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, -$maxLines);
        }

        return implode("\n", $lines);
    }

    /**
     * Build the name of a detached helper container for a pull or up run.
     */
    private function helperContainerName(string $kind, string $slug): string
    {
        return match ($kind) {
            'pull' => 'stratum-deploy-pull-'.$slug,
            'up' => 'stratum-deploy-up-'.$slug,
            default => throw new \InvalidArgumentException("Unknown helper container kind: {$kind}"),
        };
    }

    /**
     * Fetch container logs with configured tail lines.
     */
    private function fetchLogs(Server $target, string $containerName): string
    {
        $tailLines = Config::get('deploy.log_tail_lines');
        $cmd = "docker logs --tail {$tailLines} {$containerName} 2>&1";
        $result = $this->executor->execute($target, $cmd);

        return $result->stdout;
    }
}
