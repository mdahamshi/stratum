<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\LxcMountOutcome;
use App\Enums\RestoreSafetyResult;
use App\Enums\RestoreTreeKind;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Services\Restore\RestoreTreeRetention;
use App\Support\ByteSize;
use App\Support\OutputLines;
use App\Support\ShellQuote;
use Illuminate\Support\Collection;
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
        protected RecoveryScoreCalculator $scoreCalculator,
        protected RestoreTestSubjectSelector $subjectSelector,
        protected ?RemoteContainerProbe $probe = null,
        protected ExecutionAlerts $alerts = new ExecutionAlerts,
    ) {
        $this->probe = $probe ?? new RemoteContainerProbe($executor);
    }

    /**
     * Release the cached server connection held by the underlying executor.
     *
     * Called by RunVerificationJob after each RESTORE_TEST invocation so the
     * session is evicted on success, early return, and throw.
     */
    public function disconnect(Server $server): void
    {
        $this->executor->disconnect($server);
    }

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

        $backup = $this->scoreCalculator->latestCompletedBackup($server, true);

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');
            $this->executor->disconnect($server);

            return;
        }

        $application = $this->subjectSelector->select($server)->first();

        if ($application === null || $application->image === null) {
            $this->fail($run, 'No application with image found on server');
            $this->executor->disconnect($server);

            return;
        }

        // Built before the try so the finally can tear it down on every terminal
        // path, including the ones that throw before restic creates anything.
        $target = $this->buildScratchTarget($server, $run).'/'.$application->getKey();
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

            $env = $this->resticRepository->build($backup->repository)['env'];
            $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $env);

            $result = $this->verifyApplication($server, $run, $backup, $application, $target, $snapshotPaths, true);

            $rtoSeconds = (int) $result['rto_seconds'];
            $healthStatus = (string) $result['health_check'];
            $passed = $result['status'] === VerificationRunStatus::PASSED;

            $results = array_merge($run->results ?? [], (array) $result);
            $results['disk_space'] = $diskSpace;
            if (($result['error'] ?? null) === null) {
                unset($results['error']);
            }

            $run->update([
                'status' => $passed ? VerificationRunStatus::PASSED : VerificationRunStatus::FAILED,
                'rto_seconds' => $rtoSeconds,
                'completed_at' => now(),
                'results' => $results,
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

            if (! $passed) {
                $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
                    'health_check' => $healthStatus,
                ]);
            }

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

            $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * Prepare one pending child row per subject application for a multi-app run.
     *
     * Idempotent: returns immediately (before any remote call) when the run
     * already has VerificationRunApplication child rows.
     */
    public function prepare(VerificationRun $run): void
    {
        if ($run->applications()->exists()) {
            return;
        }

        $server = $run->server;

        $backup = $this->scoreCalculator->latestCompletedBackup($server, true);
        $subjects = $this->subjectSelector->select($server);

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');

            return;
        }

        if ($subjects->isEmpty()) {
            $this->fail($run, 'No application with image found on server');

            return;
        }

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

        $run->update([
            'results' => array_merge($run->results ?? [], [
                'backup_id' => $backup->getKey(),
                'disk_space' => $diskSpace,
            ]),
        ]);

        foreach ($subjects as $application) {
            VerificationRunApplication::create([
                'verification_run_id' => $run->getKey(),
                'application_id' => $application->getKey(),
                'application_name' => $application->name,
                'status' => VerificationRunApplicationStatus::PENDING,
            ]);
        }
    }

    /**
     * Finalize a multi-application run from its child rows.
     *
     * Sets the run PASSED only when it has at least one VerificationRunApplication
     * child and every child is PASSED, otherwise FAILED. rto_seconds becomes the
     * maximum child rto_seconds (null when no child has one). Merges into the
     * run's existing results array, preserving backup_id, disk_space and
     * restore_safety, and writes health_check/error per the passed/failed rules.
     */
    public function finalize(VerificationRun $run): void
    {
        $children = $run->applications()->orderBy('id')->get();

        $passed = $children->isNotEmpty() && $children->every(
            fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::PASSED
        );

        $rtoSeconds = $children->pluck('rto_seconds')->filter(
            fn ($value): bool => $value !== null
        )->max();

        $rtoSeconds = $rtoSeconds === null ? null : (int) $rtoSeconds;

        $results = $run->results ?? [];

        if ($passed) {
            $results['health_check'] = 'healthy';
            unset($results['error']);
        } else {
            $failedChildren = $children->filter(
                fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::FAILED
            );

            $firstFailed = $failedChildren->first();
            $healthCheck = $firstFailed?->health_check;
            $results['health_check'] = $healthCheck !== null ? $healthCheck : 'unhealthy';

            if ($children->isEmpty()) {
                $error = 'No application results recorded';
            } else {
                $error = 'Failed applications: '.$failedChildren->pluck('application_name')->implode(', ');
            }

            $results['error'] = $error;
        }

        $run->update([
            'status' => $passed ? VerificationRunStatus::PASSED : VerificationRunStatus::FAILED,
            'rto_seconds' => $rtoSeconds,
            'completed_at' => now(),
            'results' => $results,
        ]);

        $server = $run->server;

        $auditResult = $passed ? AuditResult::SUCCESS : AuditResult::FAILURE;

        $context = [
            'verification_run_id' => $run->getKey(),
            'server_id' => $server->getKey(),
            'health_check' => $results['health_check'],
        ];

        if (! $passed) {
            $context['error'] = $results['error'];
        }

        $this->audit->record(
            AuditAction::VERIFICATION_RUN,
            $auditResult,
            VerificationRun::class,
            $run->getKey(),
            "Verification run #{$run->getKey()} for {$server->name}",
            $context,
            $server->user_id,
        );

        if (! $passed) {
            $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
                'error' => $results['error'],
                'health_check' => $results['health_check'],
            ]);
        }
    }

    /**
     * Process exactly one pending child application of a multi-app run.
     *
     * Returns true when another PENDING child remains after this call, false
     * otherwise (including when no PENDING child existed to begin with).
     */
    public function verifyNext(VerificationRun $run): bool
    {
        $child = $run->applications()
            ->where('status', VerificationRunApplicationStatus::PENDING)
            ->orderBy('id')
            ->first();

        if ($child === null) {
            return false;
        }

        $backupId = ($run->results ?? [])['backup_id'] ?? null;
        $backup = null;

        if (is_int($backupId) || (is_string($backupId) && ctype_digit($backupId))) {
            $backup = Backup::find((int) $backupId);
        }

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');

            return false;
        }

        $server = $run->server;

        $env = $this->resticRepository->build($backup->repository)['env'];
        $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $env);

        $child->update(['started_at' => now()]);

        if ($child->application === null) {
            $child->update([
                'status' => VerificationRunApplicationStatus::FAILED,
                'error' => 'Application no longer exists',
                'completed_at' => now(),
            ]);

            throw new \RuntimeException('Application no longer exists');
        }

        try {
            $result = $this->verifyApplication(
                $server,
                $run,
                $backup,
                $child->application,
                $this->buildScratchTarget($server, $run)."/{$child->application_id}",
                $snapshotPaths,
                $child->id === $run->applications()->orderBy('id')->value('id'),
            );
        } catch (\Throwable $e) {
            $child->update([
                'status' => VerificationRunApplicationStatus::FAILED,
                'error' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            throw $e;
        }

        $passed = $result['status'] === VerificationRunStatus::PASSED;

        $child->update([
            'status' => $passed ? VerificationRunApplicationStatus::PASSED : VerificationRunApplicationStatus::FAILED,
            'health_check' => $result['health_check'],
            'rto_seconds' => $result['rto_seconds'],
            'error' => $result['error'] ?? null,
            'completed_at' => now(),
        ]);

        return $run->applications()
            ->where('status', VerificationRunApplicationStatus::PENDING)
            ->exists();
    }

    /**
     * Per-application verified restore work extracted from run().
     *
     * @param  list<string>  $snapshotPaths
     * @return array{application_id: mixed, status: VerificationRunStatus, health_check: string, rto_seconds: int, error: string|null}
     */
    public function verifyApplication(
        Server $server,
        VerificationRun $run,
        Backup $backup,
        Application $application,
        string $target,
        array $snapshotPaths,
        bool $checkRestoreSafety,
    ): array {
        $scratchContainer = 'stratum-restore-test-'.uniqid();
        $startedAt = microtime(true);
        $passed = false;
        $healthStatus = 'error';
        $error = null;
        $rtoSeconds = 0;

        try {
            // Step 1: restore data from backup into scratch target
            $env = $this->resticRepository->build($backup->repository)['env'];

            // Compute the application's present storage items once from the restored
            // slice: an item is present when its host_path is restored. The same set
            // drives both the restic --include host_path list and the volume mounts,
            // so a mounted source path can never lie outside the restored tree.
            $storageItems = StorageItem::where('application_id', $application->getKey())
                ->whereNotNull('host_path')
                ->get();

            $includes = [];
            foreach ($storageItems as $storageItem) {
                if (in_array($storageItem->host_path, $snapshotPaths, true)) {
                    $includes[] = $storageItem->host_path;
                }
            }
            $includes = array_values(array_unique($includes));

            if (count($includes) > 0) {
                // Non-empty include slice: only items whose host_path was actually
                // restored are present. An item that matches only via mount_path or
                // a host_path prefix (and whose host_path is not restored) is
                // excluded.
                $presentItems = $storageItems->filter(
                    fn (StorageItem $item): bool => in_array($item->host_path, $includes, true)
                )->values();
                // Keep the include list in lockstep with the present set.
                $includes = array_values(array_unique($presentItems->pluck('host_path')->all()));
            } else {
                // Whole-snapshot fallback: keep the existing mount predicate.
                $presentItems = $storageItems->filter(function (StorageItem $item) use ($target, $snapshotPaths): bool {
                    $hostPathInTarget = $target.$item->host_path;

                    foreach ($snapshotPaths as $snapshotPath) {
                        if (str_starts_with($hostPathInTarget, $target.$snapshotPath)
                            || str_starts_with($target.$snapshotPath, $hostPathInTarget)
                            || $item->mount_path === $snapshotPath) {
                            return true;
                        }
                    }

                    return false;
                })->values();
            }

            $this->resticWrapper->restore($server, $backup->snapshot_id, $target, $env, $includes, null, function () use ($run): void {
                $run->update(['updated_at' => now()]);
            });

            // Step 2: spin up scratch container from application image and poll health
            $cmd = $this->buildScratchContainerCommand($server, $application, $scratchContainer, $target, $presentItems);

            $pollResult = $this->probe->runAndPoll($server, $scratchContainer, $cmd, PollOptions::forHealthCheck());

            $rtoSeconds = (int) round(microtime(true) - $startedAt);

            $healthStatus = $pollResult->health_status;
            $passed = $this->isRestoreTestPassed($pollResult);

            if (! $passed) {
                $error = $this->buildRestoreTestFailureError(
                    $pollResult,
                    $application,
                    $this->resolvedMemoryCap($application),
                );
            }

            if ($checkRestoreSafety) {
                $this->handleRestoreSafety($run, $server, $backup, $snapshotPaths, $passed);
            }

            return [
                'application_id' => $application->getKey(),
                'status' => $passed ? VerificationRunStatus::PASSED : VerificationRunStatus::FAILED,
                'health_check' => $healthStatus,
                'rto_seconds' => $rtoSeconds,
                'error' => $error,
            ];
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $rtoSeconds = (int) round(microtime(true) - $startedAt);

            throw $e;
        } finally {
            $this->probe->cleanupContainer($server, $scratchContainer);
            $this->retention->tearDown($server, $target, RestoreTreeKind::SCRATCH_TEST, $passed);
        }
    }

    /**
     * Build the docker run command for the scratch container.
     *
     * Uses the subject app's captured runtime environment (from Application.runtime_env,
     * captured at discovery time) and mounts the subject app's storage items that have
     * a non-null host_path present in the restored tree.
     *
     * @param  Collection<int, StorageItem>|array<int, StorageItem>  $presentItems
     */
    private function buildScratchContainerCommand(
        Server $server,
        Application $application,
        string $scratchContainer,
        string $target,
        Collection|array $presentItems
    ): string {
        // Get the captured runtime env from the application record
        $envVars = $this->getCapturedRuntimeEnv($application);

        // Build volume mounts from the same present-items set used for --include
        $volumeMounts = $this->buildVolumeMounts($server, $application, $target, $presentItems);

        $envFlags = '';
        foreach ($envVars as $envVar) {
            $envFlags .= ' -e '.ShellQuote::quote($envVar);
        }

        $mountFlags = '';
        foreach ($volumeMounts as $mount) {
            $mountFlags .= ' -v '.ShellQuote::quote($mount['source']).':'.ShellQuote::quote($mount['target']);
        }

        return "docker run -d --name {$scratchContainer}"
            .$this->scratchIsolationFlags($application)
            .$envFlags
            .$mountFlags
            .' -v '.ShellQuote::quote($target).':'.ShellQuote::quote($target)
            .' '.$application->image;
    }

    /**
     * Get the captured runtime environment from the application record.
     *
     * @return list<string> Array of KEY=VALUE strings
     *
     * @throws \RuntimeException If the application has no captured runtime environment
     */
    private function getCapturedRuntimeEnv(Application $application): array
    {
        /** @var list<string>|null $runtimeEnv */
        $runtimeEnv = $application->runtime_env;

        if (empty($runtimeEnv)) {
            throw new \RuntimeException(
                "Owning app {$application->name} has no captured runtime environment — run discovery, then re-run the restore test"
            );
        }

        return $runtimeEnv;
    }

    /**
     * Build volume mounts from the present-items set computed in verifyApplication().
     *
     * @param  Collection<int, StorageItem>|array<int, StorageItem>  $presentItems
     * @return list<array{source: string, target: string}>
     */
    private function buildVolumeMounts(
        Server $server,
        Application $application,
        string $target,
        Collection|array $presentItems
    ): array {
        $mounts = [];

        foreach ($presentItems as $item) {
            // Query filters whereNotNull('host_path'), and mount_path is non-nullable per model
            $mounts[] = [
                'source' => $target.$item->host_path,
                'target' => $item->mount_path,
            ];
        }

        return $mounts;
    }

    /**
     * Determine if the restore test passed based on the probe result.
     *
     * Passed = probe healthy, OR container still running when window ended
     * (timeout with killOnTimeout false, or no-healthcheck running states),
     * OR exited 0 without a healthcheck.
     *
     * Failed = unhealthy, exited nonzero, launch_failed.
     */
    private function isRestoreTestPassed(ContainerPollResult $pollResult): bool
    {
        $healthStatus = $pollResult->health_status;

        // Explicit healthy
        if ($healthStatus === 'healthy') {
            return true;
        }

        // Still running at window end (timeout with killOnTimeout=false, or no healthcheck running)
        if ($pollResult->timed_out && $pollResult->state['running'] === true) {
            // Check if it's a no-healthcheck running state or a timeout without kill
            $hasHealthCheck = $pollResult->state['health'] !== null;

            if (! $hasHealthCheck || $pollResult->state['health']['status'] === 'starting') {
                return true;
            }
        }

        // Exited 0 without a healthcheck
        if ($pollResult->exit_code === 0 && in_array($healthStatus, ['exited', 'no_healthcheck'], true)) {
            return true;
        }

        return false;
    }

    /**
     * Build the `results.error` string for a FAILED non-exception restore test.
     *
     * Derived entirely from the probe evidence on ContainerPollResult:
     *   - launch_failed → the launch stderr (redacted + capped)
     *   - unhealthy     → the last Docker health-log output (redacted + capped)
     *   - exited        → the exit code, plus the last health-log output when present
     */
    private function buildRestoreTestFailureError(
        ContainerPollResult $pollResult,
        ?Application $application = null,
        ?string $memoryCap = null,
    ): string {
        $lastHealthOutput = $this->lastHealthLogOutput($pollResult);

        $isOom = $pollResult->oom_killed
            || (str_contains($lastHealthOutput, 'OCI runtime exec failed')
                && str_contains($lastHealthOutput, 'setns process: signal: killed'));

        if ($isOom) {
            $name = $application !== null ? $application->name : 'application';
            $cap = $memoryCap ?? $this->resolvedMemoryCap($application);

            return "oom_killed: {$name} scratch container exceeded {$cap} - raise the application's verification memory limit";
        }

        if ($pollResult->health_status === 'launch_failed') {
            return 'launch_failed: '.ResticJsonParser::tailErrorOutput($pollResult->launch_error ?? '');
        }

        if ($pollResult->health_status === 'unhealthy') {
            return 'unhealthy: '.ResticJsonParser::tailErrorOutput($lastHealthOutput);
        }

        $reason = 'exited with code '.$pollResult->exit_code;

        if ($lastHealthOutput !== '') {
            $reason .= ': '.ResticJsonParser::tailErrorOutput($lastHealthOutput);
        }

        return $reason;
    }

    /**
     * Extract the `output` of the last entry in the Docker health-check log.
     *
     * @return string Empty string when no health log is present.
     */
    private function lastHealthLogOutput(ContainerPollResult $pollResult): string
    {
        $health = $pollResult->state['health'];

        if ($health === null) {
            return '';
        }

        $log = $health['log'];

        if ($log === []) {
            return '';
        }

        return $this->extractHealthLogOutput(end($log));
    }

    /**
     * Extract the output text from a single Docker health-log entry.
     *
     * Docker emits the field as `Output` (capital); accept the lowercase
     * variant as well for callers/tests that use it.
     */
    private function extractHealthLogOutput(mixed $entry): string
    {
        if (! is_array($entry)) {
            return '';
        }

        foreach (['Output', 'output'] as $key) {
            if (isset($entry[$key]) && is_string($entry[$key])) {
                return $entry[$key];
            }
        }

        return '';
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
        $result = $this->executor->execute($server, 'df -Pk '.ShellQuote::quote($base).' 2>/dev/null || df -Pk /');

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
        $lines = OutputLines::nonEmpty($stdout);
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
     * Network isolation + resource caps for the scratch container.
     *
     * Each value is validated against the shape docker accepts and falls back
     * to the safe default, so a mistyped config can neither drop the isolation
     * nor smuggle a second flag or a shell metacharacter into the command: the
     * patterns below admit no whitespace, no glob, and no leading dash.
     */
    private function scratchIsolationFlags(?Application $application = null): string
    {
        $pattern = '/^\d+[bkmg]?$/i';

        $memory = '1g';

        $override = $application?->verification_memory_limit;

        if (is_string($override) && preg_match($pattern, $override) === 1) {
            $memory = $override;
        } else {
            $configValue = config('restore.scratch_memory_limit');

            if (is_string($configValue) && preg_match($pattern, $configValue) === 1) {
                $memory = $configValue;
            } else {
                $memory = '1g';
            }
        }

        return ' --network '.$this->scratchFlag('restore.scratch_network', 'none', '/^[a-z][a-z0-9:._-]*$/i')
            .' --memory '.$memory
            .' --cpus '.$this->scratchFlag('restore.scratch_cpu_limit', '1.0', '/^\d+(\.\d+)?$/');
    }

    /**
     * Resolve the memory cap string used for the scratch container, honouring the
     * application override and config fallback (mirrors scratchIsolationFlags).
     */
    private function resolvedMemoryCap(?Application $application = null): string
    {
        $pattern = '/^\\d+[bkmg]?$/i';

        $override = $application?->verification_memory_limit;

        if (is_string($override) && preg_match($pattern, $override) === 1) {
            return $override;
        }

        $configValue = config('restore.scratch_memory_limit');

        if (is_string($configValue) && preg_match($pattern, $configValue) === 1) {
            return $configValue;
        }

        return '1g';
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

        $this->alerts->failure(AlertType::VERIFICATION_FAILED, $run, 'Verification failed', [
            'error' => $message,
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
        $advisory = DiskLayoutAdvisory::active()
            ->whereHas('storageItem', fn ($q) => $q->where('server_id', $server->getKey()))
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

        $advisoryUpdate = ['last_restore_safety_result_id' => $safetyRun->getKey()];

        if ($outcome->result === RestoreSafetyResult::PASS
            && $advisory->status === DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN) {
            $advisoryUpdate['status'] = DiskLayoutAdvisoryStatus::RESTORE_VERIFIED;
        }

        $advisory->update($advisoryUpdate);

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
}
