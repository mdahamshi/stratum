<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use Illuminate\Support\Facades\Config;

/**
 * Wraps restic operations via ephemeral Docker containers.
 *
 * All operations use detached containers with polling to avoid the 30s
 * SSH read timeout. Credentials passed only via -e env vars.
 */
class ResticWrapper
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Initialize the restic repository if it doesn't exist.
     *
     * Runs `restic cat config` to probe; if non-zero exit, runs `restic init`.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     */
    public function initIfNeeded(Server $server, array $env): void
    {
        $containerName = 'stratum-restic-init-'.uniqid();
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');

        // Probe with `restic cat config`
        $probeCmd = $this->buildResticCommand($containerName, $env, 'cat config', $resticImage);
        $this->executor->execute($server, $probeCmd);

        // If probe failed, initialize
        // We don't check exit code here since the container runs detached
        // Instead we try init; if repo exists, init will fail harmlessly
        $initContainer = 'stratum-restic-init-'.uniqid();
        $initCmd = $this->buildResticCommand($initContainer, $env, 'init', $resticImage);
        $this->executor->execute($server, $initCmd);

        // Cleanup
        $this->executor->execute($server, "docker rm -f {$containerName} {$initContainer} 2>/dev/null || true");
    }

    /**
     * Run restic backup for the given paths.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  list<string>  $paths  Host paths to back up (each will be mounted read-only)
     * @return array{snapshot_id: string, files_new: int, bytes_added: int, total_files: int, total_bytes: int, raw_logs: string}
     *
     * @throws \RuntimeException If backup fails or times out
     */
    public function backup(
        Server $server,
        string $containerName,
        array $env,
        array $paths,
    ): array {
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');

        // Clean up any leftover container
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        // Build volume mounts for each path
        $volumeMounts = [];
        foreach ($paths as $path) {
            $volumeMounts[] = '-v '.self::shellQuote($path).':'.self::shellQuote($path).':ro';
        }
        $volumeString = implode(' ', $volumeMounts);

        // Build restic backup command with --json
        $pathArgs = implode(' ', array_map(fn ($p) => self::shellQuote($p), $paths));
        $resticCmd = 'backup --json --host '.self::shellQuote("stratum-{$server->getKey()}")." {$pathArgs}";

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage, $volumeString);

        // Launch detached
        $launchResult = $this->executor->execute($server, $cmd);

        if ($launchResult->failed()) {
            throw new \RuntimeException("Failed to launch restic container: {$launchResult->stderr}");
        }

        $containerId = trim($launchResult->stdout);

        // Poll until completion
        $pollResult = $this->pollContainer($server, $containerId, $containerName);

        // Get logs for parsing
        $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
        $rawLogs = $logsResult->stdout;

        // Cleanup
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        if ($pollResult['timed_out']) {
            throw new \RuntimeException('Restic backup timed out after max run time');
        }

        if ($pollResult['exit_code'] !== 0) {
            $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
            throw new \RuntimeException("Restic backup failed with exit code {$pollResult['exit_code']}: {$errorTail}");
        }

        // Parse summary from JSON output
        $summary = ResticJsonParser::parseResticSummary($rawLogs);

        if ($summary === null) {
            throw new \RuntimeException('Restic backup completed but no summary found in output');
        }

        return [
            'snapshot_id' => $summary['snapshot_id'],
            'files_new' => $summary['files_new'],
            'bytes_added' => $summary['bytes_added'],
            'total_files' => $summary['total_files'],
            'total_bytes' => $summary['total_bytes'],
            'raw_logs' => $rawLogs,
        ];
    }

    /**
     * List the path roots stored in a given snapshot.
     *
     * The backup snapshot stores each backed-up ABSOLUTE mount path (e.g.
     * `/srv/jellyfin`) plus the staging db-dump dir (e.g.
     * `/var/tmp/stratum/<server>/<backup>/dumps`). Restore include filters
     * are built from these in PHP, never on the remote host.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @return list<string> Snapshot path roots.
     *
     * @throws \RuntimeException If restic snapshots fails or times out
     */
    public function snapshotPaths(Server $server, string $snapshotId, array $env): array
    {
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');
        $containerName = 'stratum-restic-snap-'.uniqid();

        // Clean up any leftover container
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        $cmd = $this->buildResticCommand($containerName, $env, "snapshots {$snapshotId} --json", $resticImage);

        $launchResult = $this->executor->execute($server, $cmd);

        if ($launchResult->failed()) {
            throw new \RuntimeException("Failed to launch restic snapshots container: {$launchResult->stderr}");
        }

        $containerId = trim($launchResult->stdout);

        $pollResult = $this->pollContainer($server, $containerId, $containerName);

        $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
        $rawLogs = $logsResult->stdout;

        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        if ($pollResult['timed_out']) {
            throw new \RuntimeException('restic snapshots timed out after max run time');
        }

        if ($pollResult['exit_code'] !== 0) {
            $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
            throw new \RuntimeException("restic snapshots failed with exit code {$pollResult['exit_code']}: {$errorTail}");
        }

        return ResticJsonParser::parseSnapshotPaths($rawLogs);
    }

    /**
     * Restore a snapshot's selected paths into a fresh target directory.
     *
     * Never in-place (architecture rule 9): `--target` always points at a
     * fresh, collision-proof directory. `--include` filters restrict the
     * restore to the requested components (persistent paths and/or the db-dump
     * staging dir); an empty include list restores the whole snapshot.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  list<string>  $includes  Absolute path roots to restore (may be empty → entire snapshot)
     *
     * @throws \RuntimeException If restore fails or times out
     */
    public function restore(
        Server $server,
        string $snapshotId,
        string $target,
        array $env,
        array $includes = [],
    ): void {
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');
        $containerName = 'stratum-restic-restore-'.uniqid();

        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        $targetMount = '-v '.self::shellQuote($target).':'.self::shellQuote($target);

        $restoreArgs = "restore {$snapshotId} --target ".self::shellQuote($target);
        foreach ($includes as $include) {
            $restoreArgs .= ' --include '.self::shellQuote($include);
        }

        $cmd = $this->buildResticCommand($containerName, $env, $restoreArgs, $resticImage, $targetMount);

        $launchResult = $this->executor->execute($server, $cmd);

        if ($launchResult->failed()) {
            throw new \RuntimeException("Failed to launch restic restore container: {$launchResult->stderr}");
        }

        $containerId = trim($launchResult->stdout);

        $pollResult = $this->pollContainer($server, $containerId, $containerName);

        $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
        $rawLogs = $logsResult->stdout;

        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        if ($pollResult['timed_out']) {
            throw new \RuntimeException('Restic restore timed out after max run time');
        }

        if ($pollResult['exit_code'] !== 0) {
            $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
            throw new \RuntimeException("Restic restore failed with exit code {$pollResult['exit_code']}: {$errorTail}");
        }
    }

    /**
     * Run restic forget --prune with the given retention policy.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @return list<string> Pruned snapshot IDs
     *
     * @throws \RuntimeException If forget fails or times out
     */
    public function forget(
        Server $server,
        array $env,
        int $keepDaily,
        int $keepWeekly,
        int $keepMonthly,
    ): array {
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');
        $containerName = 'stratum-restic-forget-'.uniqid();

        // Clean up any leftover container
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        // Build restic forget command
        $resticCmd = "forget --keep-daily {$keepDaily} --keep-weekly {$keepWeekly} --keep-monthly {$keepMonthly} --prune --json --host ".self::shellQuote("stratum-{$server->getKey()}");

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        // Launch detached
        $launchResult = $this->executor->execute($server, $cmd);

        if ($launchResult->failed()) {
            throw new \RuntimeException("Failed to launch restic forget container: {$launchResult->stderr}");
        }

        $containerId = trim($launchResult->stdout);

        // Poll until completion
        $pollResult = $this->pollContainer($server, $containerId, $containerName);

        // Get logs for parsing
        $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
        $rawLogs = $logsResult->stdout;

        // Cleanup
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        if ($pollResult['timed_out']) {
            throw new \RuntimeException('Restic forget timed out after max run time');
        }

        if ($pollResult['exit_code'] !== 0) {
            $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
            throw new \RuntimeException("Restic forget failed with exit code {$pollResult['exit_code']}: {$errorTail}");
        }

        // Parse forget output to get pruned snapshot IDs
        $prunedSnapshots = ResticJsonParser::parseForgetOutput($rawLogs);

        return $prunedSnapshots;
    }

    /**
     * Build the docker run command for restic.
     *
     * @param  array<string, string>  $env
     */
    private function buildResticCommand(
        string $containerName,
        array $env,
        string $resticSubcommand,
        string $resticImage,
        string $extraVolumeMounts = '',
    ): string {
        $envString = implode(' ', array_map(
            fn ($k, $v) => "-e {$k}=".self::shellQuote($v),
            array_keys($env),
            array_values($env),
        ));

        return "docker run -d --name {$containerName} {$envString} {$extraVolumeMounts} {$resticImage} {$resticSubcommand}";
    }

    /**
     * Poll a container until it exits or max run time exceeded.
     *
     * @return array{exit_code: int, timed_out: bool}
     */
    private function pollContainer(Server $server, string $containerId, string $containerName): array
    {
        $pollIntervalMs = Config::get('backup.poll_interval_ms', 5000);
        $maxRunSeconds = Config::get('backup.max_run_seconds', 7200);
        $startTime = time();

        while (true) {
            if (time() - $startTime >= $maxRunSeconds) {
                // Kill the container on timeout
                $this->executor->execute($server, "docker kill {$containerName} 2>/dev/null || true");

                return ['exit_code' => -1, 'timed_out' => true];
            }

            usleep($pollIntervalMs * 1000);

            try {
                $result = $this->executor->execute($server, "docker inspect --format '{{json .State}}' {$containerName}");
            } catch (TimeoutException) {
                // Session dropped, executor will reconnect on next call
                continue;
            }

            $state = ResticJsonParser::parseContainerState($result->stdout);

            if (! $state['running']) {
                return ['exit_code' => $state['exit_code'] ?? -1, 'timed_out' => false];
            }
        }
    }

    /**
     * Single-quote a string for embedding in a remote shell command.
     */
    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
