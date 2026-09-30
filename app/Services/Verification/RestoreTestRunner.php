<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\LxcMountOutcome;
use App\Enums\RestoreSafetyResult;
use App\Enums\RestoreTreeKind;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreTreeRetention;
use App\Support\ByteSize;
use Illuminate\Support\Facades\Config;

/**
 * Deep orchestrator for the five-step scratch-container verified restore test
 * (verification-model.md §1).
 *
 * Mirrors RestoreRunner/RunRestoreJob: run() accepts an existing QUEUED or
 * RUNNING RESTORE_TEST row. The row IS the result — the caller owns
 * QUEUED→RUNNING; this runner owns PASSED/FAILED + rto_seconds + timestamps
 * + results.
 *
 * Invariant: docker rm -f runs in finally so no scratch container is ever left
 * behind, and the same finally removes the scratch data tree the restore wrote
 * (a PASSED run always, a FAILED run only once its retention window has been
 * set to 0) — a verified restore test must not leak a full copy of a snapshot
 * onto the host every time it runs. The scratch container is booted with no
 * network and hard memory/CPU caps: it exists to prove the data boots, never to
 * serve traffic or be able to take the host down with it.
 *
 * Auditing: three terminal paths write the row — the health result, the fail()
 * helper, and the catch. Each records its outcome beside the status write that
 * produced it; that is one row per status write, not one row per run. The
 * health-result path keeps going inside the same try (restore-safety), so a
 * throwable there lands in the catch and records a second FAILURE row for the
 * same run. Both rows carry the same run id.
 */
class RestoreTestRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
        protected RestoreSafetyChecker $safetyChecker,
        protected ScratchRetentionSweeper $scratchSweeper,
        protected RestoreTreeRetention $retention,
        protected AuditLogger $audit,
    ) {}

    /**
     * Run the verified restore test on an existing QUEUED or RUNNING row.
     *
     * The row is updated in-place — no new model is created.
     * Never throws: all errors are caught and the row is marked FAILED.
     */
    public function run(VerificationRun $run): void
    {
        $server = $run->server;

        $run->update([
            'started_at' => now(),
        ]);

        $backup = $server->backups()
            ->where('status', BackupStatus::COMPLETED)
            ->whereNotNull('snapshot_id')
            // nulls last: a RUNNING run's NULL completed_at would win on plain DESC (Postgres)
            ->orderByRaw('completed_at desc nulls last, id desc')
            ->first();

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');
            $this->executor->disconnect($server);

            return;
        }

        $application = $server->applications()->first();

        if ($application === null || $application->image === null) {
            $this->fail($run, 'No application with image found on server');
            $this->executor->disconnect($server);

            return;
        }

        $scratchContainer = 'stratum-restore-test-'.uniqid();
        // Built before the try so the finally can tear it down on every terminal
        // path, including the ones that throw before restic creates anything.
        $target = $this->buildScratchTarget($server, $run);
        $startedAt = microtime(true);

        try {
            // Step 0: reap scratch trees from earlier runs that aged out, then
            // prove the scratch base dir can hold a restored copy of this
            // snapshot before a single byte is written.
            $this->sweepExpiredScratchTargets($server);

            $diskSpace = $this->checkScratchSpace($server, $backup);

            if (! $diskSpace['sufficient']) {
                $this->fail(
                    $run,
                    sprintf(
                        'Insufficient disk space for restore test: %s required on the scratch base dir, %s free',
                        ByteSize::from($diskSpace['required_bytes'])->toHuman(),
                        ByteSize::from($diskSpace['free_bytes'])->toHuman(),
                    ),
                    ['disk_space' => $diskSpace],
                );

                return;
            }

            // Step 1: restore data from backup into scratch target
            $env = $this->resticRepository->build($backup->destination)['env'];
            $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $env);
            $this->resticWrapper->restore($server, $backup->snapshot_id, $target, $env);

            // Step 2: spin up scratch container from application image
            $this->executor->execute($server, "docker rm -f {$scratchContainer} 2>/dev/null || true");

            $cmd = "docker run -d --name {$scratchContainer}"
                .$this->scratchIsolationFlags()
                .' -v '.self::shellQuote($target).':'.self::shellQuote($target)
                .' '.$application->image;

            $launchResult = $this->executor->execute($server, $cmd);

            if ($launchResult->failed()) {
                throw new \RuntimeException("Failed to launch scratch container: {$launchResult->stderr}");
            }

            // Step 3: wait for health check
            $healthResult = $this->pollHealth($server, $scratchContainer);
            $rtoSeconds = (int) round(microtime(true) - $startedAt);

            // Step 4: tear down (in finally)

            // Step 5: record result
            $healthStatus = $healthResult['status'];
            $passed = $healthStatus === 'healthy'
                || ($healthResult['exit_code'] === 0 && in_array($healthStatus, ['exited', 'no_healthcheck'], true));

            $run->update([
                'status' => $passed ? VerificationRunStatus::PASSED : VerificationRunStatus::FAILED,
                'rto_seconds' => $rtoSeconds,
                'completed_at' => now(),
                'results' => [
                    'health_check' => $healthStatus,
                    'restore_safety' => null,
                    'disk_space' => $diskSpace,
                ],
            ]);

            // Audit the outcome next to the status write that produced it.
            $this->audit->record(
                AuditAction::VERIFICATION_RUN,
                $passed ? AuditResult::SUCCESS : AuditResult::FAILURE,
                VerificationRun::class,
                $run->getKey(),
                "Verification run #{$run->getKey()} for {$server->name}",
                [
                    'verification_run_id' => $run->getKey(),
                    'server_id' => $server->getKey(),
                    'health_check' => $healthStatus,
                ],
                $server->user_id,
            );

            // Restore-safety integration
            $this->handleRestoreSafety($run, $server, $backup, $snapshotPaths, $passed);

        } catch (\Throwable $e) {
            $run->update([
                'status' => VerificationRunStatus::FAILED,
                'rto_seconds' => (int) round(microtime(true) - $startedAt),
                'completed_at' => now(),
                'results' => [
                    'health_check' => 'error',
                    'error' => $e->getMessage(),
                ],
            ]);

            $this->audit->record(
                AuditAction::VERIFICATION_RUN,
                AuditResult::FAILURE,
                VerificationRun::class,
                $run->getKey(),
                "Verification run #{$run->getKey()} for {$server->name}",
                [
                    'verification_run_id' => $run->getKey(),
                    'server_id' => $server->getKey(),
                    'error' => $e->getMessage(),
                ],
                $server->user_id,
            );
        } finally {
            $this->executor->execute($server, "docker rm -f {$scratchContainer} 2>/dev/null || true");
            $this->cleanupScratchTarget($server, $run, $target);
            $this->executor->disconnect($server);
        }
    }

    /**
     * Build a scratch target path for the restore test, scoped by run to avoid collisions.
     */
    private function buildScratchTarget(Server $server, VerificationRun $run): string
    {
        return $this->buildScratchRoot($server)."/{$run->getKey()}";
    }

    /**
     * The per-server parent of every scratch target for this host.
     */
    private function buildScratchRoot(Server $server): string
    {
        $base = Config::get('restore.base_dir', '/var/tmp/stratum/restores');

        return rtrim((string) $base, '/')."/scratch-test/{$server->getKey()}";
    }

    /**
     * Reap scratch trees from earlier runs of this server that aged out.
     *
     * Housekeeping, never a reason to fail a verification: the trees a
     * successful sweep removes are exactly the ones whose retention already
     * expired, so a failed sweep only delays that cleanup to the next run.
     */
    private function sweepExpiredScratchTargets(Server $server): void
    {
        try {
            $this->scratchSweeper->sweep($server, $this->buildScratchRoot($server));
        } catch (\Throwable) {
            // Swallowed on purpose — see above.
        }
    }

    /**
     * Prove the scratch base dir can hold a restored copy of the snapshot.
     *
     * The scratch target lands on the TARGET host, so free space is a remote
     * fact: `df -Pk` reports the base dir's filesystem and the numbers are
     * parsed here, never on the host (architecture rule 2). The requirement is
     * the snapshot size from the manifest plus a configured floor, so a restore
     * that cannot fit fails here with the numbers attached instead of dying
     * halfway through a full disk.
     *
     * An unreadable probe is reported as "cannot prove" (free_bytes null) and
     * does not block: a flaky df must not disable verified restores, and the
     * restore itself fails loudly on a genuinely full disk.
     *
     * @return array{required_bytes: int, free_bytes: int|null, sufficient: bool}
     */
    private function checkScratchSpace(Server $server, Backup $backup): array
    {
        $base = rtrim((string) Config::get('restore.base_dir', '/var/tmp/stratum/restores'), '/');
        $result = $this->executor->execute($server, 'df -Pk '.self::shellQuote($base).' 2>/dev/null || df -Pk /');

        $free = $this->parseAvailableBytes($result->stdout);
        $snapshotBytes = (int) ($backup->manifest['snapshot']['total_bytes'] ?? 0);
        $required = max(0, $snapshotBytes)
            + max(0, (int) Config::get('restore.scratch_min_free_bytes', 2 * 1024 * 1024 * 1024));

        return [
            'required_bytes' => $required,
            'free_bytes' => $free,
            'sufficient' => $free === null || $free >= $required,
        ];
    }

    /**
     * Parse the Available column of `df -Pk` output (1K blocks) into bytes.
     *
     * @return int|null Null when the output carries no usable row.
     */
    private function parseAvailableBytes(string $stdout): ?int
    {
        $lines = preg_split('/\R/', $stdout);

        if ($lines === false) {
            return null;
        }

        $lines = array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
        $line = end($lines);

        if ($line === false) {
            return null;
        }

        // Filesystem 1024-blocks Used Available Capacity Mounted-on
        $fields = preg_split('/\s+/', $line);

        if ($fields === false || count($fields) < 4 || ! is_numeric($fields[3])) {
            return null;
        }

        return ((int) $fields[3]) * 1024;
    }

    /**
     * Remove the scratch tree, unless the retention policy says to keep it.
     *
     * Delegates to the shared retention policy (16i2) so a failed verified
     * restore test and a failed restore are decided in one place from the one
     * `restore.scratch_failed_retention_days` knob — see RestoreTreeRetention
     * for what the window means per tree kind. rm -rf of a directory that was
     * never created is a no-op, so every terminal path shares this teardown.
     */
    private function cleanupScratchTarget(Server $server, VerificationRun $run, string $target): void
    {
        $this->retention->tearDown(
            $server,
            $target,
            RestoreTreeKind::SCRATCH_TEST,
            $run->status === VerificationRunStatus::PASSED,
        );
    }

    /**
     * Network isolation + resource caps for the scratch container.
     *
     * Each value is validated against the shape docker accepts and falls back
     * to the safe default, so a mistyped config can neither drop the isolation
     * nor smuggle a second flag or a shell metacharacter into the command: the
     * patterns below admit no whitespace, no glob, and no leading dash.
     */
    private function scratchIsolationFlags(): string
    {
        return ' --network '.$this->scratchFlag('restore.scratch_network', 'none', '/^[a-z][a-z0-9:._-]*$/i')
            .' --memory '.$this->scratchFlag('restore.scratch_memory_limit', '512m', '/^\d+[bkmg]?$/i')
            .' --cpus '.$this->scratchFlag('restore.scratch_cpu_limit', '1.0', '/^\d+(\.\d+)?$/');
    }

    /**
     * Read a docker flag value from config, falling back to the safe default.
     */
    private function scratchFlag(string $key, string $default, string $pattern): string
    {
        $value = Config::get($key, $default);

        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            return $default;
        }

        return $value;
    }

    /**
     * Poll docker inspect for container health status.
     *
     * Spec: healthy = pass, unhealthy = fail now, no HEALTHCHECK = pass when
     * the container exits 0, timeout = fail.
     *
     * @return array{status: string, exit_code: int|null}
     */
    private function pollHealth(Server $server, string $containerName): array
    {
        $timeoutSeconds = Config::get('verification.health_check_timeout_seconds', 300);
        $pollIntervalMs = Config::get('verification.poll_interval_ms', 1000);
        $startTime = time();

        while (true) {
            if (time() - $startTime >= $timeoutSeconds) {
                return ['status' => 'timeout', 'exit_code' => null];
            }

            usleep($pollIntervalMs * 1000);

            $result = $this->executor->execute(
                $server,
                "docker inspect --format '{{json .State}}' {$containerName}"
            );

            $state = json_decode(trim($result->stdout), true);

            if (! is_array($state)) {
                return ['status' => 'error', 'exit_code' => null];
            }

            // Container stopped
            if (($state['Running'] ?? false) === false) {
                return ['status' => 'exited', 'exit_code' => $state['ExitCode'] ?? null];
            }

            // Container still running — check for HEALTHCHECK
            $health = $state['Health'] ?? null;

            if ($health !== null) {
                // HEALTHCHECK defined — poll health status
                $healthStatus = $health['Status'] ?? 'unknown';

                if ($healthStatus === 'healthy') {
                    return ['status' => 'healthy', 'exit_code' => null];
                }

                if ($healthStatus === 'unhealthy') {
                    return ['status' => 'unhealthy', 'exit_code' => null];
                }

                // Still starting or running — keep polling
                continue;
            }

            // No HEALTHCHECK defined — wait for the container to exit
            // The outer timeout handles the case where it never exits
        }
    }

    /**
     * Set the run to FAILED with a message.
     *
     * @param  array<string, mixed>  $detail  Extra result entries (e.g. the disk-space numbers)
     *                                        merged alongside the message.
     */
    private function fail(VerificationRun $run, string $message, array $detail = []): void
    {
        $run->update([
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now(),
            'results' => array_merge([
                'health_check' => 'error',
                'error' => $message,
            ], $detail),
        ]);

        $server = $run->server;

        $this->audit->record(
            AuditAction::VERIFICATION_RUN,
            AuditResult::FAILURE,
            VerificationRun::class,
            $run->getKey(),
            "Verification run #{$run->getKey()} for {$server->name}",
            [
                'verification_run_id' => $run->getKey(),
                'server_id' => $server->getKey(),
                'error' => $message,
            ],
            $server->user_id,
        );
    }

    /**
     * Handle restore-safety integration when an escalated advisory exists.
     *
     * Advisory selection mirrors RecoveryScoreCalculator::restoreSafetyScore():
     * first DiskLayoutAdvisory for the server (no guest-type filter, no latest()).
     * excludedLeakedIntoRestore considers ALL escalated paths across ALL the
     * server's advisories (union of mount_path + host_path).
     * Only PASS/FAIL outcomes record a RESTORE_SAFETY VerificationRun;
     * NEUTRAL records nothing per the interface spec.
     *
     * @param  list<string>  $snapshotPaths  Paths present in the restored backup
     */
    private function handleRestoreSafety(
        VerificationRun $run,
        Server $server,
        Backup $backup,
        array $snapshotPaths,
        bool $healthPassed,
    ): void {
        $advisory = DiskLayoutAdvisory::whereHas('storageItem', fn ($q) => $q->where('server_id', $server->getKey()))
            ->first();

        if ($advisory === null) {
            return;
        }

        // Union ALL escalated paths across ALL server advisories for the leak check
        $allEscalatedPaths = $this->getAllEscalatedPaths($server);
        $excludedLeaked = count(array_intersect($allEscalatedPaths, $snapshotPaths)) > 0;

        $escalatedMount = $advisory->storageItem?->mount_path;
        $mountPresent = is_string($escalatedMount) && in_array($escalatedMount, $snapshotPaths, true);

        if ($mountPresent) {
            $lxcOutcome = LxcMountOutcome::SURVIVED;
        } elseif ($healthPassed) {
            $lxcOutcome = LxcMountOutcome::RECREATED_PER_PROCEDURE;
        } else {
            $lxcOutcome = LxcMountOutcome::SILENTLY_WIPED;
        }

        $observation = new RestoreSafetyObservation(
            healthCheckPassed: $healthPassed,
            excludedLeakedIntoRestore: $excludedLeaked,
            lxcMountOutcome: $lxcOutcome,
        );

        $outcome = $this->safetyChecker->evaluate(
            $advisory,
            $advisory->proxmox_guest_type,
            $observation,
        );

        // Only PASS/FAIL record a RESTORE_SAFETY VerificationRun; NEUTRAL records nothing
        if ($outcome->result === RestoreSafetyResult::PASS) {
            $safetyStatus = VerificationRunStatus::PASSED;
        } elseif ($outcome->result === RestoreSafetyResult::FAIL) {
            $safetyStatus = VerificationRunStatus::FAILED;
        } else {
            return;
        }

        $safetyRun = VerificationRun::create([
            'server_id' => $server->getKey(),
            'kind' => VerificationRunKind::RESTORE_SAFETY,
            'status' => $safetyStatus,
            'started_at' => $run->started_at,
            'completed_at' => now(),
            'results' => [
                'result' => $outcome->result->value,
                'reasons' => $outcome->reasons,
            ],
        ]);

        $advisory->update(['last_restore_safety_result_id' => $safetyRun->getKey()]);

        $run->update(['results' => array_merge($run->results ?? [], ['restore_safety' => $outcome->result->value])]);
    }

    /**
     * Collect ALL escalated paths (mount_path + host_path) across ALL the
     * server's DiskLayoutAdvisories for the excludedLeakedIntoRestore check.
     *
     * @return list<string>
     */
    private function getAllEscalatedPaths(Server $server): array
    {
        $advisories = DiskLayoutAdvisory::whereHas('storageItem', fn ($q) => $q->where('server_id', $server->getKey()))
            ->with('storageItem')
            ->get();

        $paths = [];

        foreach ($advisories as $advisory) {
            $item = $advisory->storageItem;

            if ($item === null) {
                continue;
            }

            $paths[] = $item->mount_path;

            if ($item->host_path != null) {
                $paths[] = $item->host_path;
            }
        }

        return array_values(array_unique($paths));
    }

    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
