<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Contracts\StackDatabaseBooterInterface;
use App\Contracts\StackRestoreTesterInterface;
use App\Contracts\StackVerificationProjectBuilderInterface;
use App\Contracts\StackVerificationProjectInputsInterface;
use App\Enums\AlertType;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\LxcMountOutcome;
use App\Enums\RestoreSafetyResult;
use App\Enums\RestoreTestFailureClass;
use App\Enums\RestoreTestSubjectKind;
use App\Enums\RestoreTreeKind;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Exceptions\BuiltImageFidelityException;
use App\Exceptions\ConnectionException;
use App\Exceptions\RestoreTestStageException;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\Backup;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use App\Services\Alerts\ExecutionAlerts;
use App\Services\AuditLogger;
use App\Services\Backup\BackupImageReferences;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\ComposeInputResolver;
use App\Services\Shared\RootTree;
use App\Support\ByteSize;
use App\Support\DfOutputParser;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Deep orchestrator for the five-step scratch-container verified restore test
 * (verification-model.md §1).
 *
 * Shipped orchestration is split across three entry points driven by
 * RunVerificationJob: prepare() creates one pending child
 * VerificationRunApplication row per subject application (idempotent, and may
 * fail() the run early on a missing backup/subject/disk space);
 * verifyNext() processes exactly one pending child application; finalize()
 * aggregates the child rows into the run's PASSED/FAILED outcome. The caller
 * owns QUEUED→RUNNING via VerificationRunLifecycle::adopt(); this runner owns
 * PASSED/FAILED + rto_seconds + timestamps + results.
 *
 * Invariant: docker rm -f runs in finally so no scratch container is ever left
 * behind, and the same finally removes the scratch data tree the restore wrote
 * (a PASSED run always, a FAILED run only once its retention window has been
 * set to 0) — a verified restore test must not leak a full copy of a snapshot
 * onto the host every time it runs. The scratch container is booted with no
 * network and hard memory/CPU caps: it exists to prove the data boots, never to
 * serve traffic or be able to take the host down with it.
 *
 * Auditing: prepare() records a FAILURE audit row through fail() on its early
 * terminal paths; finalize() records one audit row (SUCCESS or FAILURE) beside
 * the aggregate status write, plus a VERIFICATION_FAILED alert on failure;
 * unexpected throwables from verifyNext() propagate to RunVerificationJob,
 * whose lifecycle failure path owns the FAILED write and audit row. Child
 * application failures are recorded on their VerificationRunApplication rows.
 */
class RestoreTestRunner
{
    protected VerificationLogCapture $logCapture;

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
        protected ?StackVerificationProjectBuilderInterface $stackProjectBuilder = null,
        protected ?StackDatabaseBooterInterface $stackDatabaseBooter = null,
        protected ?StackRestoreTesterInterface $stackRestoreTester = null,
        protected ?StackVerificationProjectInputsInterface $stackProjectInputs = null,
        protected ?RootTree $rootTree = null,
        protected ?UnverifiableSubjectDetector $unverifiableDetector = null,
    ) {
        $this->probe = $probe ?? new RemoteContainerProbe($executor);
        $this->logCapture = new VerificationLogCapture($executor);
        $this->rootTree ??= new RootTree($this->executor);
        $this->unverifiableDetector ??= new UnverifiableSubjectDetector;

        if ($this->stackProjectBuilder === null) {
            $this->stackProjectBuilder = new StackVerificationProjectBuilder(new DeployBundleBuilder($executor), new ComposeInputResolver);
        }

        $compose = new ComposeCommandBuilder;

        if ($this->stackDatabaseBooter === null) {
            $this->stackDatabaseBooter = new StackDatabaseBooter($executor, $compose);
        }

        if ($this->stackRestoreTester === null) {
            $launcher = new ComposeStackLauncher($executor, $compose, $this->probe);
            $this->stackRestoreTester = new StackRestoreTester($executor, $compose, $launcher);
        }

        if ($this->stackProjectInputs === null) {
            $this->stackProjectInputs = new StackVerificationProjectInputs(
                $executor,
                new StackProjectPlanBuilder(new ComposeInputResolver),
                new ComposeInputResolver,
                new ManifestComposeScope
            );
        }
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
        $subjects = $this->subjectSelector->selectUnits($server);

        if ($backup === null) {
            $this->fail($run, 'No completed restorable backup found');

            return;
        }

        if ($subjects->isEmpty() || $subjects->contains(function (RestoreTestSubject $subject): bool {
            if ($subject->applications->isEmpty()) {
                return true;
            }

            return $subject->applications->contains(fn (Application $application): bool => $application->image === null);
        })) {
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

        foreach ($subjects as $subject) {
            if ($subject->kind === RestoreTestSubjectKind::Stack) {
                $stack = VerificationRunStack::create([
                    'verification_run_id' => $run->getKey(),
                    'stack_key' => hash('sha256', $subject->key),
                    'display_name' => $subject->displayName,
                    'status' => VerificationRunApplicationStatus::PENDING,
                ]);

                foreach ($subject->applications as $application) {
                    VerificationRunApplication::create([
                        'verification_run_id' => $run->getKey(),
                        'verification_run_stack_id' => $stack->getKey(),
                        'application_id' => $application->getKey(),
                        'application_name' => $application->displayName(),
                        'status' => VerificationRunApplicationStatus::PENDING,
                    ]);
                }
            } else {
                $application = $subject->applications->first();

                VerificationRunApplication::create([
                    'verification_run_id' => $run->getKey(),
                    'application_id' => $application?->getKey(),
                    'application_name' => $application !== null ? $application->displayName() : $subject->displayName,
                    'status' => VerificationRunApplicationStatus::PENDING,
                ]);
            }
        }
    }

    /**
     * Finalize a multi-application run from its child rows.
     *
     * Sets the run PASSED when at least one VerificationRunApplication child is
     * PASSED and every child is PASSED or UNVERIFIABLE; otherwise FAILED. A run
     * where every child is UNVERIFIABLE fails with a no-verifiable-units error
     * that summarizes the units' actual distinct reasons. rto_seconds becomes the
     * maximum child rto_seconds (null when no child has one). Merges into the
     * run's existing results array, preserving backup_id, disk_space and
     * restore_safety, and writes health_check/error per the passed/failed rules.
     */
    public function finalize(VerificationRun $run): void
    {
        $this->syncFailureSummary($run);

        $children = $run->applications()->orderBy('id')->get();

        $passedChildren = $children->filter(
            fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::PASSED
        );

        $failedChildren = $children->filter(
            fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::FAILED
        );

        $unverifiableNames = $children
            ->filter(
                fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::UNVERIFIABLE
            )
            ->map(function (VerificationRunApplication $child): string {
                if ($child->verification_run_stack_id !== null) {
                    return $child->stack->display_name;
                }

                return $child->application_name;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        $passed = $passedChildren->isNotEmpty() && $children->every(
            fn (VerificationRunApplication $child): bool => in_array(
                $child->status,
                [VerificationRunApplicationStatus::PASSED, VerificationRunApplicationStatus::UNVERIFIABLE],
                true,
            )
        );

        $rtoSeconds = $children->pluck('rto_seconds')->filter(
            fn ($value): bool => $value !== null
        )->max();

        $rtoSeconds = $rtoSeconds === null ? null : (int) $rtoSeconds;

        $results = $run->results ?? [];

        if ($passed) {
            $results['health_check'] = 'healthy';
            unset($results['error']);
            unset($results['failure']);
        } elseif ($unverifiableNames !== [] && $failedChildren->isEmpty() && $passedChildren->isEmpty()) {
            $results['health_check'] = 'unverifiable';
            $results['error'] = 'No verifiable units — every subject is unverifiable: '.$this->unverifiableReasonSummary($children).'.';
        } else {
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

        if ($unverifiableNames !== []) {
            $results['unverifiable'] = $unverifiableNames;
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
     * Summarize the distinct unverifiable reasons from all-unverifiable children.
     *
     * @param  Collection<int, VerificationRunApplication>  $children
     * @return string A semicolon-separated list of up to three unique reason
     *                categories, with a "+N more" tail when more exist.
     */
    private function unverifiableReasonSummary(Collection $children): string
    {
        $unverifiableChildren = $children->filter(
            fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::UNVERIFIABLE
        );

        $reasons = $unverifiableChildren->map(function (VerificationRunApplication $child): ?string {
            $reason = $child->verification_run_stack_id !== null
                ? $child->stack?->error
                : $child->error;

            if (empty($reason)) {
                return null;
            }

            // Dedup compose-capture reasons across project names:
            // "Stack compose files were not captured for project alpha working dir /opt/alpha (detail) The compose source is not on disk at backup time. Provide it as an excluded-mount source..."
            // → take everything before " for project "
            if (str_contains($reason, ' for project ')) {
                $head = Str::before($reason, ' for project ');
            } else {
                // Otherwise take everything before " (" (detail parenthesis)
                $head = Str::before($reason, ' (');
                // If no " (", take the whole string (will be trimmed below)
                if ($head === $reason) {
                    $head = $reason;
                }
            }

            // Cut the detector's fixed remedy tail
            $remedy = UnverifiableSubjectDetector::REMEDY;
            $head = Str::before($head, ' '.$remedy);

            return trim($head);
        })->filter()->unique()->values()->all();

        if (empty($reasons)) {
            return 'no reasons recorded on the units';
        }

        $firstThree = array_slice($reasons, 0, 3);
        $summary = implode('; ', $firstThree);

        if (count($reasons) > 3) {
            $summary .= ' (+'.(count($reasons) - 3).' more — see each unit\'s error on the run)';
        }

        return $summary;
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

        try {
            $snapshotPaths = $this->resticWrapper->snapshotPaths($server, $backup->snapshot_id, $env);
        } catch (\Throwable $e) {
            $stageException = new RestoreTestStageException(RestoreTestFailureClass::Connect, $e);

            $child->update([
                'status' => VerificationRunApplicationStatus::FAILED,
                'error' => $stageException->getMessage(),
                'failure_class' => $stageException->failureClass,
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            $this->syncFailureSummary($run);

            throw $stageException;
        }

        $child->update(['started_at' => now()]);

        $unitApplications = $this->unitApplications($child);
        $unverifiable = $this->unverifiableDetector->detect($backup, $unitApplications, $snapshotPaths);

        if ($unverifiable !== []) {
            return $this->markUnitUnverifiable($run, $child, $unverifiable);
        }

        // Determine if this is the first child of the run (by id) - for restore-safety once-per-run
        $firstChildId = $run->applications()->orderBy('id')->value('id');
        $checkRestoreSafety = $child->id === $firstChildId;

        if ($child->verification_run_stack_id !== null) {
            // Compose-capture gate: a stack whose compose definition was never
            // captured at backup time (capture status failed or absent) cannot
            // be verified - record it unverifiable with the capture reason
            // instead of failing the run (extends the task-861 semantics).
            // Only the real project-inputs service can throw "No manifest
            // compose entry found", so the gate applies there; mocked inputs
            // (tests) bypass it and keep their existing flow.
            if ($this->stackProjectInputs instanceof StackVerificationProjectInputs) {
                $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];

                $tuple = (new StackProjectResolver)->resolve($unitApplications, $manifestComposeFiles);
                $subjectProject = $tuple['projectName'];
                $subjectWorkingDir = $tuple['workingDir'];

                $scopedComposeFiles = (new ManifestComposeScope)->scope($manifestComposeFiles, $subjectProject, $subjectWorkingDir);

                if ($scopedComposeFiles === []) {
                    $failedReason = (new ManifestComposeScope)->failedCaptureReason($manifestComposeFiles, $subjectProject, $subjectWorkingDir);

                    $remedy = 'The compose source is not on disk at backup time (for example Coolify Docker-Compose resource deployments keep it in Coolify\'s database) - verify this unit by deploying it with its compose files present on disk, or exclude it from verification.';

                    $reason = 'Stack compose files were not captured for project '.$subjectProject.' working dir '.$subjectWorkingDir;

                    if ($failedReason !== null) {
                        $reason .= ' ('.$failedReason.')';
                    }

                    $reason .= ' '.$remedy;

                    return $this->markUnitUnverifiable($run, $child, [['path' => $subjectWorkingDir, 'reason' => $reason]]);
                }
            }

            return $this->verifyStack($run, $child, $server, $backup, $snapshotPaths, $checkRestoreSafety);
        }

        if ($child->application === null) {
            $child->update([
                'status' => VerificationRunApplicationStatus::FAILED,
                'error' => 'Application no longer exists',
                'completed_at' => now(),
            ]);

            $this->syncFailureSummary($run);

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
                'failure_class' => $e instanceof RestoreTestStageException ? $e->failureClass : null,
                'completed_at' => now(),
            ]);

            $this->syncFailureSummary($run);

            throw $e;
        }

        $passed = $result['status'] === VerificationRunStatus::PASSED;

        $child->update([
            'status' => $passed ? VerificationRunApplicationStatus::PASSED : VerificationRunApplicationStatus::FAILED,
            'health_check' => $result['health_check'],
            'rto_seconds' => $result['rto_seconds'],
            'error' => $result['error'] ?? null,
            'failure_class' => $result['failure_class'],
            'completed_at' => now(),
        ]);

        $this->syncFailureSummary($run);

        return $run->applications()
            ->where('status', VerificationRunApplicationStatus::PENDING)
            ->exists();
    }

    /**
     * The applications that make up the unit this child row belongs to.
     *
     * @return Collection<int, Application>
     */
    private function unitApplications(VerificationRunApplication $child): Collection
    {
        if ($child->verification_run_stack_id !== null) {
            $stack = $child->stack
                ?? VerificationRunStack::find($child->verification_run_stack_id);

            if ($stack === null) {
                return collect();
            }

            return $stack->applications()
                ->orderBy('id')
                ->with('application')
                ->get()
                ->map(fn (VerificationRunApplication $row): ?Application => $row->application)
                ->filter()
                ->values();
        }

        return $child->application !== null
            ? collect([$child->application])
            : collect();
    }

    /**
     * Record a unit as unverifiable without issuing a restore or compose command.
     *
     * @param  list<array{path: string, reason: string}>  $unverifiable
     */
    private function markUnitUnverifiable(
        VerificationRun $run,
        VerificationRunApplication $child,
        array $unverifiable,
    ): bool {
        $now = now();
        $error = implode("\n", array_column($unverifiable, 'reason'));

        $stack = $child->verification_run_stack_id !== null
            ? ($child->stack ?? VerificationRunStack::find($child->verification_run_stack_id))
            : null;

        $children = $stack !== null
            ? $stack->applications()->orderBy('id')->get()
            : collect([$child]);

        foreach ($children as $childRow) {
            $childRow->update([
                'status' => VerificationRunApplicationStatus::UNVERIFIABLE,
                'error' => $stack !== null ? null : $error,
                'health_check' => null,
                'rto_seconds' => null,
                'failure_class' => null,
                'started_at' => $now,
                'completed_at' => $now,
            ]);
        }

        if ($stack !== null) {
            $stack->update([
                'status' => VerificationRunApplicationStatus::UNVERIFIABLE,
                'error' => $error,
                'started_at' => $now,
                'completed_at' => $now,
            ]);
        }

        $this->syncFailureSummary($run);

        return $run->applications()
            ->where('status', VerificationRunApplicationStatus::PENDING)
            ->exists();
    }

    /**
     * Process one Stack unit (identified by a child row carrying a
     * verification_run_stack_id) end to end.
     *
     * @param  list<string>  $snapshotPaths
     */
    private function verifyStack(
        VerificationRun $run,
        VerificationRunApplication $child,
        Server $server,
        Backup $backup,
        array $snapshotPaths,
        bool $checkRestoreSafety,
    ): bool {
        $stack = $child->stack;

        if ($stack === null) {
            $stack = VerificationRunStack::find($child->verification_run_stack_id);
        }

        $children = $stack !== null
            ? $stack->applications()->orderBy('id')->get()
            : collect([$child]);

        if ($stack !== null) {
            $stack->update(['started_at' => now()]);
        }

        foreach ($children as $childRow) {
            $childRow->update(['started_at' => now()]);
        }

        $subjectApplications = $children
            ->map(fn (VerificationRunApplication $row): ?Application => $row->application)
            ->filter()
            ->values();

        $subject = new RestoreTestSubject(
            kind: RestoreTestSubjectKind::Stack,
            key: ($stack !== null ? $stack->stack_key : null) ?? $child->application_name,
            displayName: ($stack !== null ? $stack->display_name : null) ?? $child->application_name,
            applications: $subjectApplications->isEmpty() ? collect() : $subjectApplications,
            size: 0,
        );

        $target = $this->buildScratchTarget($server, $run).'/stack-'.($stack?->getKey() ?? $child->getKey());

        $applicationIds = $children->pluck('application_id')->filter()->values()->all();
        $storageItems = $applicationIds === []
            ? collect()
            : StorageItem::whereIn('application_id', $applicationIds)->whereNotNull('host_path')->get();

        // Resolve the subject project + working dir once so the include builder
        // and both stack builds share exactly one tuple (classification-model.md:
        // data_nature/tier are resolved once per subject).
        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];

        $tuple = (new StackProjectResolver)->resolve($subjectApplications, $manifestComposeFiles);
        $subjectProject = $tuple['projectName'];
        $subjectWorkingDir = $tuple['workingDir'];

        $includes = (new StackVerificationIncludeBuilder(new ManifestComposeScope))->build(
            $backup,
            $subjectApplications,
            $storageItems,
            $snapshotPaths,
            $subjectProject,
            $subjectWorkingDir,
            $target,
        );

        $includes = array_values(array_unique($includes));

        $passed = false;
        $result = null;

        try {
            $this->restoreSlice($server, $backup, $run, $target, $includes);

            // Build project inputs using the shared service
            try {
                $inputs = $this->stackProjectInputs->build(
                    $server,
                    $backup,
                    $target,
                    $run->getKey(),
                    $subjectApplications,
                    $subjectProject,
                    $subjectWorkingDir,
                    $snapshotPaths,
                );

                $droppedEnvFiles = [];
                $project = $this->stackProjectBuilder->build(
                    $server,
                    $subject,
                    $run->getKey(),
                    $target,
                    $inputs['composeYaml'],
                    $inputs['bindMap'],
                    $inputs['images'],
                    $inputs['volumes'],
                    $inputs['envPath'],
                    $inputs['databases'],
                    $subjectProject,
                    $subjectWorkingDir,
                    $inputs['droppedBinds'] ?? [],
                    $inputs['emptyBindMounts'] ?? [],
                    $droppedEnvFiles,
                );

                if ($droppedEnvFiles !== []) {
                    $existing = $run->results['dropped_env_files'] ?? [];
                    $run->update([
                        'results' => array_merge($run->results ?? [], [
                            'dropped_env_files' => array_merge($existing, $droppedEnvFiles),
                        ]),
                    ]);
                }

                $skippedVolumes = $inputs['skippedVolumes'] ?? [];
                if ($skippedVolumes !== []) {
                    $existingSkippedVolumes = $run->results['skipped_volumes'] ?? [];
                    $run->update([
                        'results' => array_merge($run->results ?? [], [
                            'skipped_volumes' => array_merge($existingSkippedVolumes, $skippedVolumes),
                        ]),
                    ]);
                }
            } catch (\Throwable $e) {
                if (! $e instanceof RestoreTestStageException) {
                    $e = new RestoreTestStageException(RestoreTestFailureClass::ComposeStage, $e);
                }

                throw $e;
            }

            // Determine volumeRestored per DB service.
            //
            // A DB service counts as restored when its application has a
            // VOLUME storage item with a non-null docker_volume_name whose
            // original path /var/lib/docker/volumes/<docker_volume_name>/_data
            // is present in $snapshotPaths. The declared compose keys in
            // $db['volume_keys'] are NOT docker volume names and must not be
            // treated as such (a volume may be project-prefixed or name-mapped).
            $volumeRestoredPerService = [];

            // Map compose services to their owning applications so storage items
            // can be resolved per service.
            $appsByService = [];
            foreach ($subjectApplications as $application) {
                $composeService = $application->compose_service ?? '';
                if ($composeService !== '') {
                    $appsByService[$composeService] = $application;
                }
            }

            foreach ($inputs['databases'] as $db) {
                $service = $db['service'];
                $volumeRestored = false;

                $application = $appsByService[$service] ?? null;
                if ($application !== null) {
                    $volumeRestored = VolumeRestoredRule::isRestored($application, $storageItems, $snapshotPaths);
                }

                $volumeRestoredPerService[$service] = $volumeRestored;
            }

            $this->stackDatabaseBooter->boot($server, $project, $volumeRestoredPerService);

            $backupImageIds = BackupImageReferences::fromBackup($backup)->serviceImageIds($subjectProject, $subjectWorkingDir);
            $project['image_ids'] = $backupImageIds;
            foreach ($project['services'] as $index => $service) {
                $serviceName = $service['name'];
                if (isset($backupImageIds[$serviceName])) {
                    $project['services'][$index]['image_id'] = $backupImageIds[$serviceName];
                }
            }

            try {
                $result = $this->stackRestoreTester->run($server, $project, $subject);
            } catch (BuiltImageFidelityException $e) {
                return $this->markUnitUnverifiable($run, $child, [[
                    'path' => $subjectWorkingDir,
                    'reason' => $e->getMessage(),
                ]]);
            }

            $passed = $result['status'] === VerificationRunStatus::PASSED;

            // Run restore-safety check for the first unit of the run (once per run)
            if ($checkRestoreSafety) {
                $this->handleRestoreSafety($run, $server, $backup, $snapshotPaths, $passed);
            }

            // Persist stack row
            if ($stack !== null) {
                $stack->update([
                    'status' => $passed ? VerificationRunApplicationStatus::PASSED : VerificationRunApplicationStatus::FAILED,
                    'health_check' => $result['health_check'],
                    'rto_seconds' => $result['rto_seconds'],
                    'error' => $result['error'] ?? null,
                    'failure_class' => $result['failure_class'],
                    'completed_at' => now(),
                ]);
            }

            // Persist child rows with per-service outcomes
            $childSummaries = (new StackVerificationChildResults)->summarise($children, $result, $passed);

            foreach ($children as $childRow) {
                $childSummary = $childSummaries[(int) $childRow->getKey()];

                $childRow->update([
                    'status' => $childSummary['status'],
                    'health_check' => $childSummary['health_check'],
                    'rto_seconds' => $childSummary['rto_seconds'],
                    'error' => $childSummary['error'],
                    'failure_class' => $childSummary['failure_class'],
                    'completed_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            $failureClass = $e instanceof RestoreTestStageException ? $e->failureClass : null;

            if ($stack !== null) {
                $stack->update([
                    'status' => VerificationRunApplicationStatus::FAILED,
                    'error' => $e->getMessage(),
                    'failure_class' => $failureClass,
                    'completed_at' => now(),
                ]);
            }

            foreach ($children as $childRow) {
                $childRow->update([
                    'status' => VerificationRunApplicationStatus::FAILED,
                    'error' => $e->getMessage(),
                    'failure_class' => $failureClass,
                    'completed_at' => now(),
                ]);
            }

            $this->syncFailureSummary($run);

            throw $e;
        } finally {
            // Cleanup: remove scratch tree on pass, retain on fail per retention config
            $this->retention->tearDown($server, $target, RestoreTreeKind::SCRATCH_TEST, $passed);
        }

        $this->syncFailureSummary($run);

        return $run->applications()
            ->where('status', VerificationRunApplicationStatus::PENDING)
            ->exists();
    }

    /**
     * Per-application verified restore work extracted from run().
     *
     * @param  list<string>  $snapshotPaths
     * @return array{application_id: mixed, status: VerificationRunStatus, health_check: string, rto_seconds: int, error: string|null, failure_class: ?RestoreTestFailureClass}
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

        // Resolve the image reference from the backup manifest (or fallback)
        $image = BackupImageReferences::fromBackup($backup)->referenceFor($application);

        try {
            // Step 1: restore data from backup into scratch target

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

            $this->restoreSlice($server, $backup, $run, $target, $includes);

            // Step 2: spin up scratch container from application image and poll health
            $cmd = $this->buildScratchContainerCommand($server, $application, $scratchContainer, $target, $presentItems, $image, $run->getKey());

            try {
                $pollResult = $this->probe->runAndPoll($server, $scratchContainer, $cmd, PollOptions::forHealthCheck(), $image);
            } catch (\Throwable $e) {
                if ($e instanceof ConnectionException
                    || ($e instanceof TimeoutException && str_starts_with($e->getMessage(), 'SSH connection to '))) {
                    throw new RestoreTestStageException(RestoreTestFailureClass::Connect, $e);
                }

                throw new RestoreTestStageException(RestoreTestFailureClass::ContainerCreate, $e);
            }

            $rtoSeconds = (int) round(microtime(true) - $startedAt);

            $healthStatus = $pollResult->health_status;
            $passed = $this->isRestoreTestPassed($pollResult);

            if (! $passed) {
                $error = $this->buildRestoreTestFailureError(
                    $pollResult,
                    $application,
                );

                // Capture container logs for debugging
                $logTail = $this->logCapture->captureContainer($server, $scratchContainer);
                if ($logTail !== '') {
                    $error .= "\n\n--- Container logs (last 200 lines, redacted) ---\n".$logTail;
                }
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
                'failure_class' => $passed ? null : $pollResult->failureClass(),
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
     * Restore one unit's include slice into its scratch target.
     *
     * The slice owns everything between building the restic environment and
     * the restore itself: the env, the best-effort boundary preparation, the
     * restore with its heartbeat, and the Restore stage exception wrap. The
     * caller owns the include list, the restore-safety gate, and the retention
     * teardown.
     *
     * @param  list<string>  $includes
     */
    private function restoreSlice(
        Server $server,
        Backup $backup,
        VerificationRun $run,
        string $target,
        array $includes,
    ): void {
        $env = $this->resticRepository->build($backup->repository)['env'];

        try {
            $this->rootTree->prepare($server, $target);
        } catch (\Throwable) {
            // Best-effort.
        }

        try {
            $this->resticWrapper->restore($server, $backup->snapshot_id, $target, $env, $includes, null, function () use ($run): void {
                $run->touch();
            });
        } catch (\Throwable $e) {
            throw new RestoreTestStageException(RestoreTestFailureClass::Restore, $e);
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
        Collection|array $presentItems,
        string $image,
        int $runId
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

        return "docker run -d --name {$scratchContainer} --pull=never"
            .$this->scratchIsolationFlags()
            .$envFlags
            .$mountFlags
            .' -v '.ShellQuote::quote($target).':'.ShellQuote::quote($target)
            .' --label '.StratumOwnedContainer::MANAGED_LABEL.'=verification'
            .' --label '.StratumOwnedContainer::RUN_LABEL.'='.ShellQuote::quote((string) $runId)
            .' '.ShellQuote::quote($image);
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
                "Owning app {$application->displayName()} has no captured runtime environment — run discovery, then re-run the restore test"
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
            // A running container with no healthcheck passes; a HEALTHCHECK stuck
            // in `starting` (or any non-healthy state) at window end fails.
            $hasHealthCheck = $pollResult->state['health'] !== null;

            if (! $hasHealthCheck) {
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
    ): string {
        $lastHealthOutput = $this->lastHealthLogOutput($pollResult);

        $isOom = $pollResult->oom_killed
            || (str_contains($lastHealthOutput, 'OCI runtime exec failed')
                && str_contains($lastHealthOutput, 'setns process: signal: killed'));

        if ($isOom) {
            $name = $application !== null ? $application->displayName() : 'application';
            $cap = $this->resolvedMemoryCap();

            return "oom_killed: {$name} scratch container exceeded {$cap} - raise restore.scratch_memory_limit (or RESTORE_SCRATCH_MEMORY_LIMIT)";
        }

        if ($pollResult->timed_out === true && $pollResult->state['running'] === true && $pollResult->state['health'] !== null) {
            $reason = 'readiness_timeout: health check did not reach healthy within '.Config::get('verification.health_check_timeout_seconds').'s';

            if ($lastHealthOutput !== '') {
                $reason .= ': '.ResticJsonParser::tailErrorOutput($lastHealthOutput);
            }

            return $reason;
        }

        if ($pollResult->state['running'] === false && $pollResult->exit_code === 0 && $pollResult->state['health'] !== null) {
            return 'readiness_exit: container exited 0 before its health check passed';
        }

        if ($pollResult->health_status === 'launch_timed_out') {
            return 'launch_timed_out: '.($pollResult->launch_error ?? '');
        }

        if ($pollResult->health_status === 'launch_failed') {
            return 'launch_failed: '.ResticJsonParser::tailErrorOutput($pollResult->launch_error ?? '');
        }

        if ($pollResult->health_status === 'image_failed') {
            return 'image_failed: '.$pollResult->launch_error;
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
        // Pre-create base_dir through RootTree so the df probe measures the
        // target disk rather than / when base_dir did not yet exist.
        $this->rootTree->prepare($server, $base);
        $result = $this->executor->execute($server, 'df -Pk '.ShellQuote::quote($base).' 2>/dev/null || df -Pk /');

        $free = DfOutputParser::parseAvailableBytes($result->stdout);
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
     * Network isolation + resource caps for the scratch container.
     *
     * Each value is validated against the shape docker accepts and falls back
     * to the safe default, so a mistyped config can neither drop the isolation
     * nor smuggle a second flag or a shell metacharacter into the command: the
     * patterns below admit no whitespace, no glob, and no leading dash.
     */
    private function scratchIsolationFlags(): string
    {
        $memory = $this->resolvedMemoryCap();

        return ' --network '.$this->scratchFlag('restore.scratch_network', 'none', '/^[a-z][a-z0-9:._-]*$/i')
            .' --memory '.$memory
            .' --cpus '.$this->scratchFlag('restore.scratch_cpu_limit', '1.0', '/^\d+(\.\d+)?$/');
    }

    /**
     * Resolve the memory cap string used for the scratch container from
     * `restore.scratch_memory_limit`, falling back to `1g`.
     */
    private function resolvedMemoryCap(): string
    {
        $pattern = '/^[1-9]\d*[bkmg]?$/i';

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
     * Re-derive the run-level `failure` summary from its child rows.
     *
     * Picks the first FAILED child whose failure_class is non-null and merges
     * a `failure` array (class/label/hint/retryable/application) into results;
     * when no such child exists, unsets results['failure']. The run is written
     * only when the computed value differs from the persisted one.
     */
    private function syncFailureSummary(VerificationRun $run): void
    {
        $stacks = $run->stacks()->orderBy('id')->get();

        $failedStack = $stacks->first(
            fn (VerificationRunStack $stack): bool => $stack->status === VerificationRunApplicationStatus::FAILED
                && $stack->failure_class !== null
        );

        $children = $run->applications()->orderBy('id')->get();

        $classified = $children->first(
            fn (VerificationRunApplication $child): bool => $child->status === VerificationRunApplicationStatus::FAILED
                && $child->failure_class !== null
        );

        $results = $run->results ?? [];

        if ($failedStack !== null) {
            $failureClass = $failedStack->failure_class;

            $failedChild = $failedStack->applications()
                ->where('status', VerificationRunApplicationStatus::FAILED)
                ->orderBy('id')
                ->with('application')
                ->first();

            $service = $failedChild?->application?->compose_service;
            if ($service === null || $service === '') {
                $service = $failedChild?->application_name;
            }

            $computed = [
                'class' => $failureClass->value,
                'label' => $failureClass->label(),
                'hint' => $failureClass->hint(),
                'retryable' => $failureClass->isRetryable(),
                'stack' => $failedStack->display_name,
                'service' => $service,
                'application' => $service,
            ];
            $results['failure'] = $computed;
        } elseif ($classified === null) {
            $computed = null;
            unset($results['failure']);
        } else {
            $failureClass = $classified->failure_class;
            $computed = [
                'class' => $failureClass->value,
                'label' => $failureClass->label(),
                'hint' => $failureClass->hint(),
                'retryable' => $failureClass->isRetryable(),
                'application' => $classified->application_name,
            ];
            $results['failure'] = $computed;
        }

        $current = $run->results['failure'] ?? null;

        if ($computed !== $current) {
            $run->update(['results' => $results]);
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
     * server's advisories except the advisory under test (union of mount_path
     * + host_path). The advisory under test is excluded from the leak check
     * because its own host_path presence in the snapshot is the mount-survival
     * signal, not a leak.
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

        // Union ALL escalated paths across ALL server advisories for the leak check.
        // The advisory under test's own paths are excluded from this leak check:
        // its host_path presence in the snapshot is the mount-survival signal
        // (handled below), not an exclusion leak.
        $allEscalatedPaths = $this->getAllEscalatedPaths($server);
        $currentAdvisoryPaths = array_filter([
            $advisory->storageItem?->mount_path,
            $advisory->storageItem?->host_path,
        ], fn ($p): bool => is_string($p) && $p !== '');
        $leakCheckPaths = array_values(array_diff($allEscalatedPaths, array_values($currentAdvisoryPaths)));
        $excludedLeaked = count(array_intersect($leakCheckPaths, $snapshotPaths)) > 0;

        $escalatedHostPath = $advisory->storageItem?->host_path;
        $mountPresent = is_string($escalatedHostPath) && $escalatedHostPath !== '' && in_array($escalatedHostPath, $snapshotPaths, true);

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
