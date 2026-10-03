<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Exceptions\TimeoutException;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use Illuminate\Support\Facades\Config;

/**
 * Wraps restic operations via ephemeral Docker containers.
 *
 * All operations use detached containers with polling to avoid the 30s
 * SSH read timeout. Credentials passed only via -e env vars.
 *
 * Every operation that belongs to a BACKUP RUN — initIfNeeded()'s probe/init
 * polls, backup(), and snapshotPaths() — takes an optional `?int $backupId` and
 * heartbeats that row's `updated_at` on every poll iteration (written before the
 * round trip, so a dropped SSH session is retried without going dark), so
 * `StaleInFlightBackupReaper` keys the RUNNING arm on heartbeat age (P1-7) and a
 * live run cannot be reaped mid-phase. `restore()` and `forget()` deliberately
 * pass no id: they run outside a backup run.
 */
class ResticWrapper
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Initialize the restic repository if it doesn't exist.
     *
     * Runs `restic cat config` to probe; exit 0 means the repo exists and init
     * is skipped. A non-zero exit (or a launch/poll failure) means the repo is
     * absent or unreachable, so `restic init` is run and, if init itself fails,
     * the error is thrown immediately (fail fast with the real reason).
     *
     * Uses the same detached-launch + poll pattern as backup()/snapshotPaths()
     * etc., and cleans up both containers with `docker rm -f`.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  int|null  $backupId  Optional backup ID — heartbeated while polling, so a
     *                              slow probe/init is not mistaken for a dead run (P1-7)
     *
     * @throws \RuntimeException If the probe or init launch fails, times out, or init exits non-zero.
     */
    public function initIfNeeded(Server $server, array $env, ?int $backupId = null): void
    {
        $resticImage = Config::get('backup.restic_image', 'restic/restic:latest');

        // --- Probe: `restic cat config` ---
        $probeContainer = 'stratum-restic-init-'.uniqid();
        $probeCmd = $this->buildResticCommand($probeContainer, $env, 'cat config', $resticImage);
        $probeLaunch = $this->executor->execute($server, $probeCmd);

        if ($probeLaunch->failed()) {
            throw new \RuntimeException("Failed to launch restic cat config probe: {$probeLaunch->stderr}");
        }

        $probeId = trim($probeLaunch->stdout);
        $probeResult = $this->pollContainer($server, $probeId, $probeContainer, $backupId);

        // Cleanup probe container
        $this->executor->execute($server, "docker rm -f {$probeContainer} 2>/dev/null || true");

        if ($probeResult['timed_out']) {
            throw new \RuntimeException('restic cat config probe timed out after max run time');
        }

        // Exit 0 → repo exists, init is skipped
        if ($probeResult['exit_code'] === 0) {
            return;
        }

        // --- Probe failed → run `restic init` ---
        $initContainer = 'stratum-restic-init-'.uniqid();
        $initCmd = $this->buildResticCommand($initContainer, $env, 'init', $resticImage);
        $initLaunch = $this->executor->execute($server, $initCmd);

        if ($initLaunch->failed()) {
            throw new \RuntimeException("Failed to launch restic init container: {$initLaunch->stderr}");
        }

        $initId = trim($initLaunch->stdout);
        $initResult = $this->pollContainer($server, $initId, $initContainer, $backupId);
        $initLogs = $this->executor->execute($server, "docker logs {$initContainer} 2>&1")->stdout;

        // Cleanup init container
        $this->executor->execute($server, "docker rm -f {$initContainer} 2>/dev/null || true");

        if ($initResult['timed_out']) {
            throw new \RuntimeException('restic init timed out after max run time');
        }

        if ($initResult['exit_code'] !== 0) {
            $errorTail = ResticJsonParser::tailErrorOutput($initLogs);

            throw new \RuntimeException("restic init failed with exit code {$initResult['exit_code']}: {$errorTail}");
        }
    }

    /**
     * Run restic backup for the given paths.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  list<string>  $paths  Host paths to back up (each will be mounted read-only)
     * @param  int|null  $backupId  Optional backup ID for heartbeat updates during polling
     * @return array{snapshot_id: string, files_new: int, bytes_added: int, total_files: int, total_bytes: int, raw_logs: string}
     *
     * @throws \RuntimeException If backup fails or times out
     */
    public function backup(
        Server $server,
        string $containerName,
        array $env,
        array $paths,
        ?int $backupId = null,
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
        $pollResult = $this->pollContainer($server, $containerId, $containerName, $backupId);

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
     * @param  int|null  $backupId  Optional backup ID — heartbeated while polling (P1-7)
     * @return list<string> Snapshot path roots.
     *
     * @throws \RuntimeException If restic snapshots fails or times out
     */
    public function snapshotPaths(Server $server, string $snapshotId, array $env, ?int $backupId = null): array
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

        $pollResult = $this->pollContainer($server, $containerId, $containerName, $backupId);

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
     * @param  int|null  $restoreId  Optional restore ID — heartbeated while polling, so a
     *                               slow restore is not mistaken for a dead run
     *
     * @throws \RuntimeException If restore fails or times out
     */
    public function restore(
        Server $server,
        string $snapshotId,
        string $target,
        array $env,
        array $includes = [],
        ?int $restoreId = null,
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

        $pollResult = $this->pollContainer($server, $containerId, $containerName, $restoreId);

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
     * Every iteration heartbeats `$runId` when one is given — the only place
     * in this class that touches the backups/restores tables (P1-7) — and it writes BEFORE
     * the round trip, so an iteration whose `docker inspect` times out and is
     * retried still refreshes the row.
     *
     * @param  int|null  $runId  Optional backup/restore ID for heartbeat updates
     * @return array{exit_code: int, timed_out: bool}
     */
    private function pollContainer(Server $server, string $containerId, string $containerName, ?int $runId = null): array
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

            // Heartbeat: touch the row's updated_at so the reaper sees a
            // fresh heartbeat. Written before the poll, not after it — an
            // iteration that ends in a dropped SSH session skips the block below
            // the `!running` return, and a run polling across a flapping host
            // would then stop looking alive and get reaped mid-run.
            if ($runId !== null) {
                // Determine if this is a backup or restore based on the container name prefix
                if (str_starts_with($containerName, 'stratum-restic-restore-')) {
                    Restore::whereKey($runId)->update(['updated_at' => now()]);
                } else {
                    Backup::whereKey($runId)->update(['updated_at' => now()]);
                }
            }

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
