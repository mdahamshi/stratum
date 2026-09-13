<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\LxcMountOutcome;
use App\Enums\RestoreSafetyResult;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Backup;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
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
 * Invariant: docker rm -f runs in finally so no scratch container is ever left behind.
 */
class RestoreTestRunner
{
    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
        protected ResticWrapper $resticWrapper,
        protected RestoreSafetyChecker $safetyChecker,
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
            ->latest('completed_at')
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
        $startedAt = microtime(true);

        try {
            // Step 1: restore data from backup into scratch target
            $env = $this->resticRepository->build($backup->destination)['env'];
            $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $env);
            $target = $this->buildScratchTarget($server, $run);
            $this->resticWrapper->restore($server, $backup->snapshot_id, $target, $env);

            // Step 2: spin up scratch container from application image
            $this->executor->execute($server, "docker rm -f {$scratchContainer} 2>/dev/null || true");

            $cmd = "docker run -d --name {$scratchContainer}"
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
                ],
            ]);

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
        } finally {
            $this->executor->execute($server, "docker rm -f {$scratchContainer} 2>/dev/null || true");
            $this->executor->disconnect($server);
        }
    }

    /**
     * Build a scratch target path for the restore test, scoped by run to avoid collisions.
     */
    private function buildScratchTarget(Server $server, VerificationRun $run): string
    {
        $base = Config::get('restore.base_dir', '/var/tmp/stratum/restores');

        return "{$base}/scratch-test/{$server->getKey()}/{$run->getKey()}";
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
     */
    private function fail(VerificationRun $run, string $message): void
    {
        $run->update([
            'status' => VerificationRunStatus::FAILED,
            'completed_at' => now(),
            'results' => [
                'health_check' => 'error',
                'error' => $message,
            ],
        ]);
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
