<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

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
        protected ?RemoteContainerProbe $probe = null,
    ) {
        $this->probe = $probe ?? new RemoteContainerProbe($executor);
    }

    /**
     * Initialize the restic repository if it doesn't exist.
     *
     * Runs `restic cat config` to probe; exit 0 means the repo exists and init
     * is skipped. A non-zero exit (or a launch/poll failure) means the repo is
     * absent or unreachable, so `restic init` is run and, if init itself fails,
     * the error is thrown immediately (fail fast with the real reason).
     *
     * Uses the same detached-launch + poll pattern as backup()/snapshotPaths()
     * etc., and cleans up both containers with `docker rm -f` on every path.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  int|null  $backupId  Optional backup ID — heartbeated while polling, so a
     *                              slow probe/init is not mistaken for a dead run (P1-7)
     *
     * @throws \RuntimeException If the probe or init launch fails, times out, or init exits non-zero.
     */
    public function initIfNeeded(Server $server, array $env, ?int $backupId = null): void
    {
        $resticImage = Config::get('backup.restic_image');
        $options = $backupId !== null ? PollOptions::forBackup($backupId) : PollOptions::simple();

        // --- Probe: `restic cat config` ---
        $probeContainer = 'stratum-restic-init-'.uniqid();
        $probeCmd = $this->buildResticCommand($probeContainer, $env, 'cat config', $resticImage);
        $initContainer = null;

        try {
            $probeResult = $this->probe->runAndPoll($server, $probeContainer, $probeCmd, $options);

            if ($probeResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic cat config probe: {$probeResult->launch_error}");
            }

            if ($probeResult->timed_out) {
                throw new \RuntimeException('restic cat config probe timed out after max run time');
            }

            // Exit 0 → repo exists, init is skipped
            if ($probeResult->exit_code === 0) {
                return;
            }

            // --- Probe failed → run `restic init` ---
            $initContainer = 'stratum-restic-init-'.uniqid();
            $initCmd = $this->buildResticCommand($initContainer, $env, 'init', $resticImage);

            $initResult = $this->probe->runAndPoll($server, $initContainer, $initCmd, $options);

            if ($initResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic init container: {$initResult->launch_error}");
            }

            $initLogs = $this->executor->execute($server, "docker logs {$initContainer} 2>&1")->stdout;

            if ($initResult->timed_out) {
                throw new \RuntimeException('restic init timed out after max run time');
            }

            if ($initResult->exit_code !== 0) {
                $lowerLogs = strtolower($initLogs);

                if (
                    str_contains($lowerLogs, 'repository already exists')
                    || str_contains($lowerLogs, 'already initialized')
                    || str_contains($lowerLogs, 'config file already exists')
                ) {
                    throw new \RuntimeException('A repository already exists at this path with a different password. A legacy record deleted before the tombstone must use the recovery kit or have the remote repository deleted manually.');
                }

                $errorTail = ResticJsonParser::tailErrorOutput($initLogs);

                throw new \RuntimeException("restic init failed with exit code {$initResult->exit_code}: {$errorTail}");
            }
        } finally {
            $this->probe->cleanupContainer($server, $probeContainer);
            if (is_string($initContainer)) {
                $this->probe->cleanupContainer($server, $initContainer);
            }
        }
    }

    /**
     * Run restic backup for the given paths.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  list<string>  $paths  Host paths to back up (each will be mounted read-only)
     * @param  int|null  $backupId  Optional backup ID for heartbeat updates during polling
     * @param  list<string>  $excludes  Host paths to exclude from the backup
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
        array $excludes = [],
    ): array {
        $resticImage = Config::get('backup.restic_image');

        // Build volume mounts for each path
        $volumeMounts = [];
        foreach ($paths as $path) {
            if (str_contains($path, ':')) {
                throw new \InvalidArgumentException("Host path '{$path}' contains ':' — docker -v cannot carry it (docker -v has no escaping story).");
            }
            $volumeMounts[] = '-v '.ShellQuote::quote($path).':'.ShellQuote::quote($path).':ro';
        }
        $volumeString = implode(' ', $volumeMounts);

        // Build restic backup command with --json
        $pathArgs = implode(' ', array_map(fn ($p) => ShellQuote::quote($p), $paths));
        $resticCmd = 'backup --json --host '.ShellQuote::quote("stratum-{$server->getKey()}");
        foreach ($excludes as $exclude) {
            $resticCmd .= ' --exclude '.ShellQuote::quote($exclude);
        }
        $resticCmd .= " {$pathArgs}";

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage, $volumeString);

        // Build an onPoll closure that captures restic progress (best-effort, never fails the run).
        $recorder = new ResticProgressRecorder($this->executor);
        $onPoll = function () use ($server, $containerName, $backupId, $recorder): void {
            if ($backupId === null) {
                return;
            }

            try {
                $recorder->capture($server, $containerName, function (array $status) use ($backupId): void {
                    $backup = Backup::find($backupId);
                    if ($backup === null) {
                        return;
                    }

                    $backup->update(ResticProgressPersister::attributes($backup, $status));
                });
            } catch (\Throwable) {
                // Progress capture must never fail the run.
            }
        };

        // Run and poll via the shared probe (handles pre-cleanup, launch, poll)
        // Post-cleanup in finally after reading logs
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::forBackup($backupId ?? 0, $onPoll));

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic container: {$pollResult->launch_error}");
            }

            // Get logs for parsing
            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic backup timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                throw new \RuntimeException("Restic backup failed with exit code {$pollResult->exit_code}: {$errorTail}");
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
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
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
     * @param  int|null  $backupId  Optional backup ID — heartbeated while polling (P1-7).
     *                              Engine callers (BackupRunner, RestoreRunner, RestoreTestRunner)
     *                              pass this to keep the backup run's heartbeat. The
     *                              SnapshotBrowser browse path (TargetHostResticBrowser)
     *                              passes null and supplies its own stateless PollOptions
     *                              with no heartbeat.
     * @param  PollOptions|null  $pollOptions  Optional poll options. When provided,
     *                                         replaces the default PollOptions::forBackup().
     *                                         The browse path passes browse-specific options
     *                                         (restore.browse_timeout_seconds,
     *                                         restore.browse_poll_interval_ms) with no heartbeat.
     * @param  bool  $noLock  When true, adds --no-lock to the restic snapshots command.
     *                        The browse path passes true; engine callers default to false.
     * @return list<string> Snapshot path roots.
     *
     * @throws \RuntimeException If restic snapshots fails or times out
     */
    public function snapshotPaths(
        Server $server,
        string $snapshotId,
        array $env,
        ?int $backupId = null,
        ?PollOptions $pollOptions = null,
        bool $noLock = false,
    ): array {
        $resticImage = Config::get('backup.restic_image');
        $options = $pollOptions ?? PollOptions::forBackup($backupId ?? 0);
        $lockFlag = $noLock ? ' --no-lock' : '';

        // First attempt: with --summary
        $containerName = 'stratum-restic-snap-'.uniqid();
        $cmd = $this->buildResticCommand($containerName, $env, 'snapshots --summary '.ShellQuote::quote($snapshotId)."{$lockFlag} --json", $resticImage);

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, $options);

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic snapshots container: {$pollResult->launch_error}");
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('restic snapshots timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $this->probe->cleanupContainer($server, $containerName);

                // Check if error is a flag rejection (unknown/unsupported --summary flag)
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                if ($this->isFlagRejectionError($errorTail)) {
                    Log::warning('restic snapshots with --summary failed due to unsupported flag, retrying without --summary', [
                        'snapshot_id' => $snapshotId,
                    ]);

                    return $this->snapshotPathsWithoutSummary($server, $snapshotId, $env, $options, $lockFlag, $resticImage);
                }

                // Genuine error (locked repo, bad snapshot id, etc.) — throw immediately
                throw new \RuntimeException("restic snapshots failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }

            $paths = ResticJsonParser::parseSnapshotPaths($rawLogs);
            $this->probe->cleanupContainer($server, $containerName);

            return $paths;
        } catch (\Throwable $e) {
            $this->probe->cleanupContainer($server, $containerName);
            throw $e;
        }
    }

    /**
     * Capture the snapshot's repository footprint via `restic stats --mode raw-data`.
     *
     * Runs `restic stats <snapshotId> --mode raw-data --json` in a detached
     * `stratum-restic-stats-*` container, fetches `docker logs`, and parses
     * `total_size` with `ResticJsonParser::parseSnapshotStats()`.
     *
     * On launch failure, timeout, non-zero exit, or malformed output, logs a
     * warning with the snapshot id and returns null; this method never throws.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @return int|null The snapshot's stored bytes (total_size), or null on failure
     */
    public function snapshotFootprint(
        Server $server,
        string $snapshotId,
        array $env,
        ?PollOptions $pollOptions = null,
    ): ?int {
        $resticImage = Config::get('backup.restic_image');
        $options = $pollOptions ?? new PollOptions(
            maxRunSeconds: Config::get('backup.stats_timeout_seconds'),
            pollIntervalMs: Config::get('backup.poll_interval_ms'),
        );

        $containerName = 'stratum-restic-stats-'.uniqid();
        $resticCmd = 'stats '.ShellQuote::quote($snapshotId).' --mode raw-data --json';
        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, $options);

            if ($pollResult->health_status === 'launch_failed') {
                Log::warning('Failed to launch restic stats container', [
                    'snapshot_id' => $snapshotId,
                    'error' => $pollResult->launch_error,
                ]);

                return null;
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                Log::warning('restic stats timed out', [
                    'snapshot_id' => $snapshotId,
                ]);

                return null;
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                Log::warning('restic stats failed', [
                    'snapshot_id' => $snapshotId,
                    'exit_code' => $pollResult->exit_code,
                    'error' => $errorTail,
                ]);

                return null;
            }

            $storedBytes = ResticJsonParser::parseSnapshotStats($rawLogs);

            if ($storedBytes === null) {
                Log::warning('restic stats produced malformed output', [
                    'snapshot_id' => $snapshotId,
                ]);

                return null;
            }

            return $storedBytes;
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * Check if the error output indicates an unknown/unsupported flag error.
     *
     * restic prints errors like:
     *   "Fatal: unknown flag: --summary"
     *   "Fatal: flag provided but not defined: --summary"
     *   "Fatal: unknown shorthand flag: -s"
     */
    private function isFlagRejectionError(string $errorOutput): bool
    {
        $lower = strtolower($errorOutput);

        return str_contains($lower, 'unknown flag')
            || str_contains($lower, 'flag provided but not defined')
            || str_contains($lower, 'unknown shorthand flag');
    }

    /**
     * Run restic snapshots without --summary flag (retry path).
     *
     * @param  array<string, string>  $env
     * @return list<string> Snapshot path roots.
     *
     * @throws \RuntimeException If restic snapshots fails or times out
     */
    private function snapshotPathsWithoutSummary(
        Server $server,
        string $snapshotId,
        array $env,
        PollOptions $options,
        string $lockFlag,
        string $resticImage,
    ): array {
        $containerNameRetry = 'stratum-restic-snap-'.uniqid();
        $cmdRetry = $this->buildResticCommand($containerNameRetry, $env, 'snapshots '.ShellQuote::quote($snapshotId)."{$lockFlag} --json", $resticImage);

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerNameRetry, $cmdRetry, $options);

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic snapshots container: {$pollResult->launch_error}");
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerNameRetry} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('restic snapshots timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                throw new \RuntimeException("restic snapshots failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }

            $paths = ResticJsonParser::parseSnapshotPaths($rawLogs);
            $this->probe->cleanupContainer($server, $containerNameRetry);

            return $paths;
        } catch (\Throwable $e) {
            $this->probe->cleanupContainer($server, $containerNameRetry);
            throw $e;
        }
    }

    /**
     * List the contents of a directory in a restic snapshot.
     *
     * Uses a detached container with polling (same pattern as snapshotPaths).
     * No heartbeat: browse is stateless — no DB row exists to heartbeat.
     * A stateless operation cannot be reaped by StaleInFlight*Reaper, so there
     * is no row to keep alive. The timeout is a hard ceiling enforced here.
     *
     * Before launch, ensures the restic cache directory exists on the host
     * (via executor, so the SSH user owns it) and bind-mounts it with
     * RESTIC_CACHE_DIR set — browse containers only, backup/restore untouched.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  bool  $noLock  When true, adds --no-lock to the restic ls command.
     *                        The SnapshotBrowser browse path (TargetHostResticBrowser)
     *                        passes true; engine callers (RestoreRunner) default to false.
     * @return array{entries: list<array{path: string, name: string, type: string, size: int|null, mtime: string|null}>, truncated: bool}
     *
     * @throws \InvalidArgumentException If $snapshotId is empty/blank
     * @throws ResticRepositoryBusyException If the repository is locked by another process
     * @throws \RuntimeException If restic ls fails or times out
     */
    public function listDirectory(Server $server, string $snapshotId, string $dir, array $env, bool $noLock = false): array
    {
        if (trim($snapshotId) === '') {
            throw new \InvalidArgumentException('Snapshot ID must not be empty');
        }

        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-ls-'.uniqid();

        // Ensure restic cache directory exists on host (owned by SSH user, not root)
        $stagingDir = Config::get('backup.staging_dir');
        $cacheDir = rtrim($stagingDir, '/').'/restic-cache';
        $this->executor->execute($server, 'mkdir -p '.ShellQuote::quote($cacheDir));

        // Build volume mount for cache directory
        $cacheMount = '-v '.ShellQuote::quote($cacheDir).':'.ShellQuote::quote('/cache').':rw';

        // Build restic ls command with --json
        $lockFlag = $noLock ? ' --no-lock' : '';
        $resticCmd = 'ls '.ShellQuote::quote($snapshotId).' '.ShellQuote::quote($dir)."{$lockFlag} --json";

        // Add RESTIC_CACHE_DIR to container env
        $envWithCache = array_merge($env, ['RESTIC_CACHE_DIR' => '/cache']);

        $cmd = $this->buildResticCommand($containerName, $envWithCache, $resticCmd, $resticImage, $cacheMount);

        // Poll options from restore config (browse-specific)
        $timeoutSeconds = Config::get('restore.browse_timeout_seconds');
        $pollIntervalMs = Config::get('restore.browse_poll_interval_ms');
        $options = PollOptions::simple($timeoutSeconds, $pollIntervalMs);

        // Run and poll via the shared probe
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, $options);

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic ls container: {$pollResult->launch_error}");
            }

            // Cap raw output read
            $maxOutputBytes = (int) Config::get('restore.browse_max_output_bytes');
            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1 | head -c {$maxOutputBytes}");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                // No raw stderr here: a timeout is a budget fact, not an error to echo.
                throw new \RuntimeException("restic ls timed out after {$timeoutSeconds}s");
            }

            if ($pollResult->exit_code !== 0) {
                // tailErrorOutput applies CommandRedactor at the source (ADR-0001
                // decision 4) so no `-e KEY=value` credential can ever reach a message.
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);

                // Map repository lock contention to a typed, user-safe exception.
                // restic 0.19.1 (T1-verified) prints:
                //   unable to create lock in backend: repository is already locked exclusively by PID ...
                // Older builds print "lock on backend already exists"; some carry the
                // "Is there another process ..." hint.
                if (
                    str_contains($errorTail, 'unable to create lock')
                    || str_contains($errorTail, 'repository is already locked')
                    || str_contains($errorTail, 'lock on backend already exists')
                    || str_contains($errorTail, 'Is there another process')
                ) {
                    throw new ResticRepositoryBusyException;
                }

                throw new \RuntimeException("restic ls failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }

            // Parse with entry cap
            $maxEntries = (int) Config::get('restore.browse_max_entries');

            return ResticLsParser::parseListing($rawLogs, $dir, $maxEntries);
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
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
     * @param  callable|null  $onHeartbeat  Optional heartbeat callback invoked on every poll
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
        ?callable $onHeartbeat = null,
    ): void {
        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-restore-'.uniqid();

        if (str_contains($target, ':')) {
            throw new \InvalidArgumentException("Host path '{$target}' contains ':' — docker -v cannot carry it (docker -v has no escaping story).");
        }

        $targetMount = '-v '.ShellQuote::quote($target).':'.ShellQuote::quote($target);

        $restoreArgs = "restore --json {$snapshotId} --target ".ShellQuote::quote($target);
        foreach ($includes as $include) {
            $restoreArgs .= ' --include '.ShellQuote::quote($include);
        }

        $cmd = $this->buildResticCommand($containerName, $env, $restoreArgs, $resticImage, $targetMount);

        // Build an onPoll closure that captures restic progress (best-effort, never fails the run).
        $recorder = new ResticProgressRecorder($this->executor);
        $onPoll = function () use ($server, $containerName, $restoreId, $recorder, $onHeartbeat): void {
            if ($onHeartbeat !== null) {
                ($onHeartbeat)();
            }

            if ($restoreId === null) {
                return;
            }

            try {
                $recorder->capture($server, $containerName, function (array $status) use ($restoreId): void {
                    $restore = Restore::find($restoreId);
                    if ($restore === null) {
                        return;
                    }

                    $restore->update(ResticProgressPersister::attributes($restore, $status));
                });
            } catch (\Throwable) {
                // Progress capture must never fail the run.
            }
        };

        // Run and poll via the shared probe (handles pre-cleanup, launch, poll)
        // Post-cleanup in finally after reading logs
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::forRestore($restoreId ?? 0, $onPoll));

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic restore container: {$pollResult->launch_error}");
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic restore timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                throw new \RuntimeException("Restic restore failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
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
        ?string $host = null,
    ): array {
        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-forget-'.uniqid();

        // Build restic forget command
        $resticCmd = "forget --keep-daily {$keepDaily} --keep-weekly {$keepWeekly} --keep-monthly {$keepMonthly} --prune --json";
        if ($host !== null) {
            $resticCmd .= ' --host '.ShellQuote::quote($host);
        }

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        // Run and poll via the shared probe
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::simple((int) Config::get('backup.cleanup_timeout_seconds', 6900)));

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic forget container: {$pollResult->launch_error}");
            }

            // Get logs for parsing
            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic forget timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);
                throw new \RuntimeException("Restic forget failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }

            // Parse forget output to get pruned snapshot IDs
            $prunedSnapshots = ResticJsonParser::parseForgetOutput($rawLogs);

            return $prunedSnapshots;
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * Forget a single restic snapshot (no prune).
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     *
     * @throws \RuntimeException If forget fails to launch, times out, or exits non-zero
     *                           (except an already-gone snapshot, which is success).
     */
    public function forgetSnapshot(Server $server, array $env, string $snapshotId): void
    {
        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-forget-snap-'.uniqid();

        $resticCmd = 'forget '.ShellQuote::quote($snapshotId).' --json';

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::simple((int) Config::get('backup.forget_snapshot_timeout_seconds')));

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic forget container: {$pollResult->launch_error}");
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic forget timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $tail = ResticJsonParser::tailErrorOutput($rawLogs);

                if (preg_match('/no matching snapshot|snapshot .* not found/i', $tail)) {
                    return;
                }

                throw new \RuntimeException("Restic forget failed with exit code {$pollResult->exit_code}: {$tail}");
            }
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * Purge every snapshot from a repository (forget --keep-last 0 --prune).
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     *
     * @throws \RuntimeException If purge fails to launch, times out, or exits non-zero
     */
    public function purgeRepository(Server $server, array $env): void
    {
        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-purge-'.uniqid();

        $resticCmd = 'forget --keep-last 0 --prune --json';

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::simple((int) Config::get('backup.purge_timeout_seconds', 6900)));

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic purge container: {$pollResult->launch_error}");
            }

            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic purge timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $tail = ResticJsonParser::tailErrorOutput($rawLogs);

                throw new \RuntimeException("Restic purge failed with exit code {$pollResult->exit_code}: {$tail}");
            }
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * Run restic check --read-data to verify repository integrity.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     * @param  int|null  $backupId  Optional backup ID — heartbeated while polling (P1-7).
     *                              Passed by callers within a backup run to keep the
     *                              run's heartbeat alive during the check.
     * @param  string|null  $subsetPercent  Optional subset percentage (e.g., "10" for 10%)
     *                                      Adds --read-data-subset=<percent>% for egress-cost control.
     *                                      No current caller uses this; it exists for future use.
     * @return ResticCheckResult Parsed check result with pass/fail and damaged token IDs.
     *                           Returns the result object for both passed and failed
     *                           repository checks (exit code != 0 with errors); throws
     *                           only for operator failures (launch_failed, timed_out).
     *
     * @throws \RuntimeException If check fails to launch (launch_failed) or times out
     */
    public function check(
        Server $server,
        array $env,
        ?int $backupId = null,
        ?string $subsetPercent = null,
    ): ResticCheckResult {
        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-check-'.uniqid();

        // Build restic check command
        $resticCmd = 'check --read-data';
        if ($subsetPercent !== null) {
            $resticCmd .= " --read-data-subset={$subsetPercent}%";
        }

        // Ensure restic cache directory exists on host (owned by SSH user, not root)
        // This mirrors the pattern from listDirectory() for cache handling (task-149)
        $stagingDir = Config::get('backup.staging_dir');
        $cacheDir = rtrim($stagingDir, '/').'/restic-cache';
        $this->executor->execute($server, 'mkdir -p '.ShellQuote::quote($cacheDir));

        // Build volume mount for cache directory
        $cacheMount = '-v '.ShellQuote::quote($cacheDir).':'.ShellQuote::quote('/cache').':rw';

        // Add RESTIC_CACHE_DIR to container env
        $envWithCache = array_merge($env, ['RESTIC_CACHE_DIR' => '/cache']);

        $cmd = $this->buildResticCommand($containerName, $envWithCache, $resticCmd, $resticImage, $cacheMount, true);

        // Run and poll via the shared probe
        $options = $backupId !== null ? PollOptions::forBackup($backupId) : PollOptions::simple();

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, $options, $resticImage);

            if ($pollResult->health_status === 'image_failed') {
                throw new \RuntimeException("Failed to prepare restic check image: {$pollResult->launch_error}");
            }

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic check container: {$pollResult->launch_error}");
            }

            // Get logs for parsing
            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('Restic check timed out after max run time');
            }

            // Parse the plain-text output (check has no --json mode)
            $result = ResticCheckOutputParser::parse($rawLogs, $pollResult->exit_code);

            // Return the result object for both passed and failed repository checks.
            // Only operator failures (launch_failed, timed_out) throw above.
            // A legitimate failed check (damaged packs, etc.) returns result->passed = false
            // with damagedTokenIds populated.
            return $result;
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * Build the docker run command for restic.
     *
     * @param  array<string, string>  $env
     */
    /**
     * Dump a single file from a restic snapshot to stdout.
     *
     * @param  array<string, string>  $env
     */
    public function dump(Server $server, string $snapshotId, string $path, array $env, bool $noLock = false): string
    {
        if (trim($snapshotId) === '') {
            throw new \InvalidArgumentException('Snapshot ID must not be empty');
        }

        $resticImage = Config::get('backup.restic_image');
        $containerName = 'stratum-restic-dump-'.uniqid();

        $lockFlag = $noLock ? ' --no-lock' : '';
        $resticCmd = 'dump '.ShellQuote::quote($snapshotId).' '.ShellQuote::quote($path).$lockFlag;

        $cmd = $this->buildResticCommand($containerName, $env, $resticCmd, $resticImage);

        $options = PollOptions::simple();

        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, $options);

            if ($pollResult->health_status === 'launch_failed') {
                throw new \RuntimeException("Failed to launch restic dump container: {$pollResult->launch_error}");
            }

            $maxOutputBytes = (int) Config::get('restore.browse_max_output_bytes');
            $logsResult = $this->executor->execute($server, "docker logs {$containerName} 2>&1 | head -c {$maxOutputBytes}");
            $rawLogs = $logsResult->stdout;

            if ($pollResult->timed_out) {
                throw new \RuntimeException('restic dump timed out after max run time');
            }

            if ($pollResult->exit_code !== 0) {
                $errorTail = ResticJsonParser::tailErrorOutput($rawLogs);

                if (
                    str_contains($errorTail, 'unable to create lock')
                    || str_contains($errorTail, 'repository is already locked')
                    || str_contains($errorTail, 'lock on backend already exists')
                    || str_contains($errorTail, 'Is there another process')
                ) {
                    throw new ResticRepositoryBusyException;
                }

                throw new \RuntimeException("restic dump failed with exit code {$pollResult->exit_code}: {$errorTail}");
            }

            return $rawLogs;
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
    }

    /**
     * @param  array<string, string>  $env
     */
    private function buildResticCommand(
        string $containerName,
        array $env,
        string $resticSubcommand,
        string $resticImage,
        string $extraVolumeMounts = '',
        bool $pullNever = false,
    ): string {
        $envString = implode(' ', array_map(
            fn ($k, $v) => "-e {$k}=".ShellQuote::quote($v),
            array_keys($env),
            array_values($env),
        ));

        $pullNeverFlag = $pullNever ? ' --pull=never' : '';

        return "docker run -d --name {$containerName}{$pullNeverFlag} {$envString} {$extraVolumeMounts} {$resticImage} {$resticSubcommand}";
    }
}
