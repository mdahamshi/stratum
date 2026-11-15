<?php

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\RunDeploymentJob;
use App\Jobs\RunMigrationJob;
use App\Livewire\Concerns\ProvidesRestoreArtifacts;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunCanceler;
use App\Services\Backup\DatabaseContainerDetector;
use App\Services\Backup\StaleInFlightBackupReaper;
use App\Services\Deploy\DeploySourceRequirement;
use App\Services\Deploy\ManifestComposeFile;
use App\Services\Deploy\RetainedDatabaseResetter;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use App\Services\Restore\ComposeBundleBuilder;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Restore\StaleInFlightRestoreReaper;
use App\Services\Shared\RootTree;
use App\Services\StorageDiscovery\DuSizeParser;
use App\Services\StorageDiscoveryService;
use App\Support\ByteSize;
use App\Support\ShellQuote;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Migrate')] class extends Component {
    use ProvidesRestoreArtifacts;

    public Server $server;

    #[Url(as: 'deployment', history: true)]
    public ?int $deploymentId = null;

    public ?int $targetServerId = null;

    public bool $showConfirmModal = false;

    public bool $showFreeSpaceModal = false;

    public bool $showCancelModal = false;

    public bool $showResetRetainedDatabaseModal = false;

    public ?int $resettingRestoreId = null;

    /** @var list<string> */
    public array $resetVolumeNames = [];

    public ?int $cancelingRestoreId = null;

    /** @var array<int, int|null> */
    public array $restoreTreeSizes = [];

    public ?int $deletingRestoreId = null;

    public ?int $forceDeletingRestoreId = null;

    public string $sourceMode = 'fresh';

    public ?int $backupId = null;

    public bool $deployAfterRestore = true;

    /** @var array<int, string> */
    public array $deploySourcePaths = [];

    private ?DeploySourceRequirement $deploySourceRequirementInstance = null;

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);
        $this->server = $server;

        // Resolve a deep-linked deployment only when its restore belongs to this server.
        if ($this->deploymentId !== null) {
            $deployment = Deployment::query()->whereKey($this->deploymentId)->whereHas('restore', fn($query) => $query->where('server_id', $server->id))->first();

            if (!$deployment instanceof Deployment) {
                $this->deploymentId = null;
            }
        }

        // If the source server's stacks are managed by an orchestrator, default to not auto-deploy
        // User can still override by ticking the checkbox
        if ($this->managedBy() !== null) {
            $this->deployAfterRestore = false;
        }

        $this->seedDeploySourcePaths();
    }

    /**
     * Detect if the source server's applications are managed by an orchestrator.
     * Returns 'Coolify' if any application metadata has a label starting with 'coolify.',
     * 'Dokploy' if any has a label starting with 'dokploy.', null otherwise.
     */
    #[Computed]
    public function managedBy(): ?string
    {
        $applications = Application::query()->where('server_id', $this->server->id)->get();

        foreach ($applications as $application) {
            $labels = $application->metadata['labels'] ?? [];

            foreach (array_keys($labels) as $labelKey) {
                if (Str::startsWith($labelKey, 'coolify.')) {
                    return 'Coolify';
                }
                if (Str::startsWith($labelKey, 'dokploy.')) {
                    return 'Dokploy';
                }
            }
        }

        return null;
    }

    /**
     * Eligible target servers: owned by user, CONNECTED, and not the source.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function targetServers(): Collection
    {
        return Server::query()->where('user_id', Auth::id())->where('id', '!=', $this->server->id)->where('connection_status', ServerConnectionStatus::CONNECTED)->orderBy('name')->get();
    }

    /**
     * The selected target server.
     */
    #[Computed]
    public function selectedTarget(): ?Server
    {
        if ($this->targetServerId === null) {
            return null;
        }

        return $this->targetServers->firstWhere('id', $this->targetServerId);
    }

    /**
     * COMPLETED restore trees on the currently selected target server, eligible
     * for user-gated cleanup. Read-only listing; QUEUED/RUNNING restores are
     * never included. A COMPLETED restore with a PENDING or RUNNING deployment is
     * never included either — deployed containers bind from its target tree.
     *
     * This is memoized per request; filtering of confirmed-absent trees (a present
     * null in $restoreTreeSizes) happens at render time via listableRestoreTrees(),
     * which re-reads the (possibly refreshed) sizes.
     *
     * @return Collection<int, Restore>
     */
    #[Computed]
    public function completedRestoresOnTarget(): Collection
    {
        if ($this->selectedTarget === null) {
            return collect();
        }

        return Restore::query()
            ->executingOn($this->selectedTarget)
            ->where('status', RestoreStatus::COMPLETED)
            ->whereDoesntHave('deployments', fn($query) => $query->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]))
            ->with(['backup', 'deployments'])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * COMPLETED restore trees on the selected target that are still listed in the
     * Free up space card: completedRestoresOnTarget with any row whose probe
     * confirmed the tree absent (a present key with null in $restoreTreeSizes)
     * filtered out. Computed (not folded into completedRestoresOnTarget, which is
     * memoized per request) so render-time access reflects a fresh post-delete
     * probe.
     *
     * @return Collection<int, Restore>
     */
    #[Computed]
    public function listableRestoreTrees(): Collection
    {
        return $this->completedRestoresOnTarget
            ->reject(function (Restore $restore): bool {
                return array_key_exists($restore->id, $this->restoreTreeSizes) && $this->restoreTreeSizes[$restore->id] === null;
            })
            ->values();
    }

    /**
     * Probe on-host sizes of every COMPLETED restore tree on the selected
     * target with a single batched `du -sb` exec, writing the result into the
     * $restoreTreeSizes state property. The render path reads that property and
     * issues NO executor calls.
     *
     * Trigger: invoked from updatedTargetServerId() when a target is selected
     * (the Free up space card renders for the selected target, so this is when the
     * data is first needed) and re-run after each successful deleteRestoreTree();
     * renders read the property and issue no executor calls.
     *
     * Keying: restore id => size in bytes. A present key with an int is a
     * measured size; a present key with null means the probe ran and produced no
     * line for that path (the tree is confirmed absent, filtered from the
     * listing via listableRestoreTrees()); an absent key means the size is
     * unknown (the probe never ran, threw, or returned unusable output) and
     * renders as '—'.
     */
    public function probeRestoreTreeSizes(): void
    {
        if ($this->selectedTarget === null) {
            $this->restoreTreeSizes = [];

            return;
        }

        $pathsById = [];

        foreach ($this->completedRestoresOnTarget as $restore) {
            $path = $restore->target_path;

            if (is_string($path) && $path !== '') {
                $pathsById[$restore->id] = $path;
            }
        }

        if ($pathsById === []) {
            $this->restoreTreeSizes = [];

            return;
        }

        $executor = app(ServerExecutor::class);

        try {
            $command = str_replace('{paths}', ShellQuote::paths(array_values($pathsById)), StorageDiscoveryService::BATCHED_DU_COMMAND);

            $result = $executor->execute($this->selectedTarget, $command);

            $rows = DuSizeParser::parseAll($result->stdout);

            if ($rows !== []) {
                $sizeByPath = collect($rows)->mapWithKeys(fn(array $row): array => [$row['path'] => $row['size_bytes']]);

                $sizes = [];

                foreach ($pathsById as $id => $path) {
                    $sizes[$id] = $sizeByPath->has($path) ? $sizeByPath[$path] : null;
                }

                $this->restoreTreeSizes = $sizes;

                return;
            }

            // Zero parseable rows: du's own missing-path exits (1 or 2) mean every
            // probed path is confirmed absent; anything else is a probe failure.
            if ($result->exitCode !== 1 && $result->exitCode !== 2) {
                throw new RuntimeException('du probe failed with exit code ' . $result->exitCode);
            }

            $sizes = [];

            foreach ($pathsById as $id => $path) {
                $sizes[$id] = null;
            }

            $this->restoreTreeSizes = $sizes;
        } catch (Throwable $e) {
            Log::warning('Failed to probe restore tree sizes', [
                'server_id' => $this->selectedTarget->id,
                'error' => $e->getMessage(),
            ]);

            $this->restoreTreeSizes = [];
        }
    }

    /**
     * Source server's latest backup plan (by id), eager-loaded with items and storageItems.
     */
    #[Computed]
    public function latestPlan(): ?BackupPlan
    {
        return BackupPlan::query()
            ->where('server_id', $this->server->id)
            ->with(['items.storageItem', 'items.classification'])
            ->latest('id')
            ->first();
    }

    /**
     * Included plan items (policy REQUIRED or REVIEW).
     *
     * @return Collection<int, BackupPlanItem>
     */
    #[Computed]
    public function includedItems(): Collection
    {
        $plan = $this->latestPlan;

        if ($plan === null) {
            return collect();
        }

        return $plan->items
            ->whereIn('policy', [Policy::REQUIRED, Policy::REVIEW])
            ->where('included', true)
            ->values();
    }

    /**
     * Excluded plan items (policy EXCLUDE or ASK).
     *
     * @return Collection<int, BackupPlanItem>
     */
    #[Computed]
    public function excludedItems(): Collection
    {
        $plan = $this->latestPlan;

        if ($plan === null) {
            return collect();
        }

        return $plan->items->filter(fn(BackupPlanItem $item): bool => (in_array($item->policy, [Policy::EXCLUDE, Policy::ASK], true) || !$item->included) && !$this->deploySourceRequirement()->isStaleForDeploy($item))->values();
    }

    /**
     * Total size of included items.
     */
    #[Computed]
    public function includedTotalSize(): ?int
    {
        return $this->includedItems->sum('size_bytes');
    }

    /**
     * Database applications on the source server (postgres/mysql/mariadb images).
     *
     * @return Collection<int, Application>
     */
    #[Computed]
    public function databaseApplications(): Collection
    {
        return Application::query()->where('server_id', $this->server->id)->where('image', '!=', '')->get()->filter(fn(Application $app): bool => DatabaseContainerDetector::imageBaseMatchesDatabase($app->image))->values();
    }

    /**
     * Available completed backups for the source server from user's destinations.
     *
     * @return Collection<int, Backup>
     */
    #[Computed]
    public function availableBackups(): Collection
    {
        return Backup::query()->where('server_id', $this->server->id)->restorable()->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn($q) => $q->where('user_id', Auth::id()))->with('repository.destination')->orderByDesc('id')->limit(50)->get();
    }

    /**
     * The selected backup in backup mode.
     */
    #[Computed]
    public function selectedBackup(): ?Backup
    {
        return $this->availableBackups->firstWhere('id', (int) $this->backupId);
    }

    /**
     * Requirement callouts.
     */
    #[Computed]
    public function hasNoPlan(): bool
    {
        return $this->latestPlan === null;
    }

    #[Computed]
    public function planNotFinalized(): bool
    {
        $plan = $this->latestPlan;

        return $plan !== null && ($plan->finalized_at === null || $plan->blocked_reason !== null);
    }

    #[Computed]
    public function noPreferredDestination(): bool
    {
        return $this->server->preferred_backup_destination_id === null;
    }

    #[Computed]
    public function noEligibleTarget(): bool
    {
        return $this->targetServers->isEmpty();
    }

    /**
     * Check if a RUNNING backup exists for the source and its preferred destination.
     */
    #[Computed]
    public function hasRunningBackup(): bool
    {
        $destination = $this->server->preferredBackupDestination;
        if ($destination === null) {
            return false;
        }

        $repository = BackupRepository::where('server_id', $this->server->id)->where('backup_destination_id', $destination->id)->first();

        if ($repository === null) {
            return false;
        }

        return Backup::where('server_id', $this->server->id)->where('repository_id', $repository->id)->where('status', BackupStatus::RUNNING)->exists();
    }

    /**
     * Check if a QUEUED/RUNNING restore exists executing on the target.
     */
    #[Computed]
    public function hasActiveRestoreOnTarget(): bool
    {
        if ($this->selectedTarget === null) {
            return false;
        }

        return Restore::executingOn($this->selectedTarget)
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();
    }

    public function confirmDeleteRestoreTree(int $restoreId): void
    {
        $this->deletingRestoreId = $restoreId;
        $this->showFreeSpaceModal = true;
    }

    public function closeFreeSpaceModal(): void
    {
        $this->showFreeSpaceModal = false;
        $this->deletingRestoreId = null;
        $this->forceDeletingRestoreId = null;
    }

    public function confirmForceDeleteRestoreTree(int $restoreId): void
    {
        $this->forceDeletingRestoreId = $restoreId;
        $this->showFreeSpaceModal = true;
    }

    /**
     * Force delete a restore tree that is blocked only by null-flag SUCCEEDED deployments.
     * This is for legacy rows that predate the binds_restore_tree flag.
     */
    public function forceDeleteRestoreTree(int $restoreId, AuditLogger $audit): void
    {
        // Call the same delete logic but with force=true
        $this->deleteRestoreTree($restoreId, $audit, force: true);

        $this->showFreeSpaceModal = false;
        $this->forceDeletingRestoreId = null;
    }

    /**
     * The restore pending cancellation confirmation (may be null).
     */
    #[Computed]
    public function cancelingRestore(): ?Restore
    {
        $id = $this->cancelingRestoreId;

        if ($id === null) {
            return null;
        }

        $restore = Restore::query()->whereKey($id)->first();

        if (!$restore instanceof Restore) {
            return null;
        }

        // Display filter only: a computed returning null for a foreign row keeps it
        // out of the UI; this is NOT an authorization failure (no 403). See
        // docs/ui-foundations.md § Authorization — the 403 contract applies to
        // mutating actions, not to render-path computed properties.
        if (!Auth::user()?->can('view', $restore)) {
            return null;
        }

        return $restore;
    }

    /**
     * Open the cancel-migration confirmation modal for a restore.
     */
    public function confirmCancelMigration(int $restoreId): void
    {
        $this->authorize('update', $this->server);

        $this->cancelingRestoreId = $restoreId;

        $this->showCancelModal = true;
    }

    /**
     * Cancel the migration pending confirmation. Only a QUEUED or RUNNING restore
     * executing on its target can be canceled; anything else is rejected without
     * writing.
     */
    public function cancelMigration(int $restoreId, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        $target = $this->selectedTarget;

        $restore = Restore::query()->whereKey($restoreId)->first();

        if (!$restore instanceof Restore) {
            $this->closeCancelModal();

            return;
        }

        // Mutating action: surface 403 for a foreign restore (never a silent close)
        // per docs/ui-foundations.md § Authorization. RestorePolicy::update covers
        // source + target ownership.
        $this->authorize('update', $restore);

        if ($target === null && $restore->targetServer instanceof Server) {
            $target = $restore->targetServer;
        }

        if ($target === null) {
            $this->closeCancelModal();

            return;
        }

        $cancelable = Restore::query()
            ->executingOn($target)
            ->whereKey($restoreId)
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->first();

        if (!$cancelable instanceof Restore) {
            Flux::toast(text: __('The restore is no longer cancelable'), variant: 'warning');

            $this->closeCancelModal();

            return;
        }

        $restoreWasQueued = $cancelable->status === RestoreStatus::QUEUED;
        $siblingBackupId = $cancelable->backup_id;

        $cancelable->update([
            'status' => RestoreStatus::CANCELED,
            'completed_at' => now(),
        ]);

        $audit->record(AuditAction::RESTORE_RUN, AuditResult::FAILURE, Restore::class, $cancelable->id, "Restore #{$cancelable->id} canceled by operator", [
            'server_id' => $cancelable->server_id,
            'backup_id' => $cancelable->backup_id,
            'target_server_id' => $target->id,
        ]);

        if ($restoreWasQueued && $siblingBackupId !== null) {
            $siblingBackup = Backup::query()->whereKey($siblingBackupId)->first();

            if ($siblingBackup instanceof Backup && $siblingBackup->status === BackupStatus::QUEUED) {
                app(BackupRunCanceler::class)->cancel($siblingBackup);
            }
        }

        Flux::toast(text: __('Migration canceled'), variant: 'success');

        $this->closeCancelModal();
    }

    /**
     * Close the cancel-migration confirmation modal and forget the pending restore.
     */
    public function closeCancelModal(): void
    {
        $this->showCancelModal = false;

        $this->cancelingRestoreId = null;
    }

    public function deleteRestoreTree(int $restoreId, AuditLogger $audit, bool $force = false): void
    {
        $this->authorize('update', $this->server);

        $target = $this->selectedTarget;

        if ($target === null) {
            return;
        }

        $restore = Restore::query()->whereKey($restoreId)->first();

        if (!$restore instanceof Restore) {
            return;
        }

        // Only COMPLETED restore trees are ever deletable.
        if ($restore->status !== RestoreStatus::COMPLETED) {
            return;
        }

        // A completed restore that still has an in-flight deployment is not
        // deletable — deployed containers bind from its target tree.
        $hasInFlightDeployment = $restore
            ->deployments()
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING])
            ->exists();

        if ($hasInFlightDeployment) {
            return;
        }

        // Check for SUCCEEDED deployments that block deletion.
        // - true flag: unconditionally blocks (stack genuinely binds the tree)
        // - null flag: blocks unless force=true (legacy rows, conservative backfill)
        // - false flag: does not block
        $hasTrueFlagBlock = $restore->hasSucceededDeploymentWithTrueFlag();
        $hasNullOnlyBlock = $restore->hasSucceededDeploymentWithOnlyNullFlag();

        if ($hasTrueFlagBlock) {
            // True-flag deployment: unconditionally blocked, even with force
            Flux::toast(variant: 'warning', text: __('a deployed stack may still use this tree'));

            return;
        }

        if ($hasNullOnlyBlock && !$force) {
            // Null-only block: blocked unless force-confirmed
            Flux::toast(variant: 'warning', text: __('a deployed stack may still use this tree'));

            return;
        }

        // The restore must actually execute on the selected target.
        if (!Restore::query()->executingOn($target)->whereKey($restoreId)->exists()) {
            return;
        }

        $path = $restore->target_path;

        $retention = app(RestoreTreeRetention::class);
        $removed = false;

        if (is_string($path) && $path !== '') {
            $removed = $retention->remove($target, $path);
        }

        if ($removed) {
            $audit->record(AuditAction::RESTORE_RUN, AuditResult::SUCCESS, Restore::class, $restore->id, "Restore #{$restore->id}", [
                'target_server_id' => $target->id,
                'target_path' => $path,
                'removed' => $removed,
                'action' => 'free_up_space',
            ]);

            Flux::toast(variant: 'success', text: __('Restore tree removed.'));

            $this->probeRestoreTreeSizes();
        } else {
            $audit->record(AuditAction::RESTORE_RUN, AuditResult::FAILURE, Restore::class, $restore->id, "Restore #{$restore->id}", [
                'target_server_id' => $target->id,
                'target_path' => $path,
                'removed' => $removed,
                'action' => 'free_up_space',
            ]);

            Flux::toast(variant: 'danger', text: __('could not remove the restore tree'));
        }

        $this->showFreeSpaceModal = false;
        $this->deletingRestoreId = null;
        $this->forceDeletingRestoreId = null;
    }

    /**
     * Memoized DeploySourceRequirement instance shared across the component.
     */
    private function deploySourceRequirement(): DeploySourceRequirement
    {
        return $this->deploySourceRequirementInstance ??= new DeploySourceRequirement();
    }

    /**
     * Get the plan being used for deployment (latestPlan in fresh mode, backup's plan in backup mode).
     */
    #[Computed]
    public function deployPlan(): ?BackupPlan
    {
        if ($this->sourceMode === 'backup') {
            return $this->selectedBackup?->plan;
        }

        return $this->latestPlan;
    }

    /**
     * Plan items with SKIP or EXCLUDE policy that require deploy source paths when deployAfterRestore is true.
     * Uses DeploySourceRequirement to determine the exact set of items.
     *
     * @return Collection<int, BackupPlanItem>
     */
    #[Computed]
    public function deploySourceItems(): Collection
    {
        $plan = $this->deployPlan;

        if ($plan === null) {
            return collect();
        }

        $manifestComposeFiles = [];
        if ($this->sourceMode === 'backup') {
            $manifestComposeFiles = $this->selectedBackup?->manifest['compose_files'] ?? [];
        } else {
            $manifestComposeFiles = $this->latestPlan?->backup?->manifest['compose_files'] ?? [];
        }

        // Convert array to ManifestComposeFile objects for type safety
        $manifestComposeFiles = collect($manifestComposeFiles)->map(fn(array $file) => new ManifestComposeFile(project: $file['project'] ?? null, status: $file['status'] ?? null, workingDir: $file['working_dir'] ?? null, files: $file['files'] ?? null))->all();

        $requirement = $this->deploySourceRequirement();

        return $requirement->get($plan, $manifestComposeFiles)->reject(fn(BackupPlanItem $item): bool => $requirement->isStaleForDeploy($item))->values();
    }

    /**
     * Deploy source items that have no effective deploy source path.
     * The effective path merges the component state (what the user typed)
     * with the persisted values so a typed path counts before the server
     * round trip that persists it.
     *
     * REGENERATABLE or DERIVED items auto-resolve to a system-created path and
     * need no user-provided deploy source path — they are excluded from unresolved.
     *
     * @return Collection<int, BackupPlanItem>
     */
    #[Computed]
    public function unresolvedDeploySources(): Collection
    {
        return $this->deploySourceItems->filter(fn(BackupPlanItem $item): bool => $this->deploySourceRequirement()->requiresUserDeploySource($item) && empty($this->effectiveDeploySourcePath($item)))->values();
    }

    /**
     * Whether any requirement blocks the confirm action.
     */
    #[Computed]
    public function confirmBlocked(): bool
    {
        // When deployAfterRestore is true, also block if there are unresolved deploy sources (both modes)
        if ($this->deployAfterRestore && $this->unresolvedDeploySources->isNotEmpty()) {
            return true;
        }

        if ($this->sourceMode === 'backup') {
            return $this->noEligibleTarget || $this->selectedTarget === null || $this->selectedBackup === null;
        }

        $baseBlocked = $this->hasNoPlan || $this->planNotFinalized || $this->noPreferredDestination || $this->noEligibleTarget || $this->selectedTarget === null;

        return $baseBlocked;
    }

    /**
     * Recent migrations (restores with target_server_id) for the source server.
     *
     * @return Collection<int, Restore>
     */
    #[Computed]
    public function recentMigrations(): Collection
    {
        $restores = Restore::where('server_id', $this->server->id)
            ->whereNotNull('target_server_id')
            ->with(['server', 'targetServer', 'backup', 'deployments'])
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($this->deploymentId !== null) {
            $deployment = Deployment::query()->whereKey($this->deploymentId)->whereHas('restore', fn($query) => $query->where('server_id', $this->server->id)->whereNotNull('target_server_id'))->first();

            if ($deployment instanceof Deployment) {
                $deepLinked = Restore::query()
                    ->whereKey($deployment->restore_id)
                    ->where('server_id', $this->server->id)
                    ->whereNotNull('target_server_id')
                    ->with(['server', 'targetServer', 'backup', 'deployments'])
                    ->first();

                if ($deepLinked instanceof Restore && !$restores->contains('id', $deepLinked->id)) {
                    $restores = $restores->push($deepLinked)->sortByDesc('id')->values();
                }
            }
        }

        return $restores;
    }

    /**
     * True when any recent migration is QUEUED or RUNNING.
     */
    #[Computed]
    public function hasRunningMigration(): bool
    {
        return $this->recentMigrations->contains(fn(Restore $restore): bool => $restore->status->isInFlight());
    }

    /**
     * Seed deploySourcePaths with the effective default for every deploy source
     * item that requires a user deploy source (persisted deploy_source_path,
     * else the storage item host_path, else empty string) without overwriting
     * a value the user already typed. Items that do not require a user deploy
     * source (REGENERATABLE or DERIVED) are skipped.
     */
    private function seedDeploySourcePaths(): void
    {
        foreach ($this->deploySourceItems as $item) {
            if (!$this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                continue;
            }
            if (!array_key_exists($item->id, $this->deploySourcePaths)) {
                $this->deploySourcePaths[$item->id] = $this->effectiveDeploySourcePath($item);
            }
        }
    }

    /**
     * Effective deploy source path for a plan item: empty string when no
     * user deploy source is required (REGENERATABLE or DERIVED); otherwise
     * the user-typed/persisted value, falling back to the storage item host
     * path, then empty string.
     */
    private function effectiveDeploySourcePath(BackupPlanItem $item): string
    {
        if (!$this->deploySourceRequirement()->requiresUserDeploySource($item)) {
            return '';
        }

        return $this->deploySourcePaths[$item->id] ?? ($item->deploy_source_path ?? ($item->storageItem?->host_path ?? ''));
    }

    /**
     * Update deploy_source_path for a plan item.
     */
    public function updatedDeploySourcePaths($value, $key): void
    {
        $this->authorize('update', $this->server);

        $item = BackupPlanItem::query()->whereKey($key)->whereHas('plan', fn($q) => $q->where('server_id', $this->server->id))->first();

        if (!$item instanceof BackupPlanItem) {
            Flux::toast(variant: 'danger', text: __('Invalid deploy source path'));

            return;
        }

        if (!is_string($value)) {
            Flux::toast(variant: 'danger', text: __('Invalid deploy source path'));

            return;
        }

        if (strlen($value) > 255 || str_starts_with($value, '/') === false || str_contains($value, ':') || str_contains($value, "\n") || str_contains($value, "\r")) {
            Flux::toast(variant: 'danger', text: __('Invalid deploy source path'));

            return;
        }

        $item->update(['deploy_source_path' => $value]);
    }

    /**
     * Retry a failed deployment for a completed restore.
     */
    public function retryDeployment(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        // Reap stale PENDING/RUNNING deployment rows before the refusal guard,
        // so a stuck row no longer wedges retry.
        app(StaleInFlightDeploymentReaper::class)->reap($restore);

        // Check if any project deployment or sentinel is PENDING or RUNNING
        $inFlightDeployment = $restore
            ->deployments()
            ->whereIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING])
            ->exists();

        if ($inFlightDeployment) {
            Flux::toast(variant: 'danger', text: __('Deployment already running'));

            return;
        }

        // Capture original state of FAILED deployments for potential rollback
        $failedDeployments = $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->get()
            ->mapWithKeys(
                fn($d) => [
                    $d->id => [
                        'status' => $d->status,
                        'phase' => $d->phase,
                        'started_at' => $d->started_at,
                        'error' => $d->error,
                        'log_tail' => $d->log_tail,
                        'completed_at' => $d->completed_at,
                    ],
                ],
            )
            ->toArray();

        // Reset FAILED deployments to PENDING
        // Preserve ownership signal (phase + started_at) for deployments that actually
        // started containers (DUMPS or START phase with started_at set).
        // This allows MigrationDeployer to run down() and cleanupDatabaseVolumes() on retry.
        // Deployments that failed before starting containers (no started_at, or VOLUMES phase)
        // get their phase cleared since no containers were started by this deployment.
        $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->whereNull('started_at')
            ->update([
                'status' => DeploymentStatus::PENDING,
                'phase' => null,
                'error' => null,
                'log_tail' => null,
                'completed_at' => null,
            ]);

        // For deployments with started_at set (reached DUMPS or START phase),
        // preserve phase and started_at; only clear error/log_tail/completed_at
        $restore
            ->deployments()
            ->where('status', DeploymentStatus::FAILED)
            ->whereNotNull('started_at')
            ->update([
                'status' => DeploymentStatus::PENDING,
                'error' => null,
                'log_tail' => null,
                'completed_at' => null,
            ]);

        // Dispatch the job, rolling back on broker rejection
        try {
            RunDeploymentJob::dispatch($restore->id);
        } catch (Throwable $e) {
            // Broker rejected the dispatch (e.g., queue full, connection failed).
            // Restore FAILED deployments to their original state.
            foreach ($failedDeployments as $id => $original) {
                $restore->deployments()->where('id', $id)->update($original);
            }

            Flux::toast(variant: 'danger', text: __('Deployment retry failed: :message', ['message' => $e->getMessage()]));

            return;
        }

        Flux::toast(variant: 'success', text: __('Deployment retry queued'));
    }

    /**
     * Open the confirm modal for resetting a retained database volume.
     */
    public function openResetRetainedDatabaseModal(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $this->resettingRestoreId = $restore->id;
        $failedProjectSlugs = $this->getFailedProjectSlugsWithRetainedDatabase($restore);
        $resetter = app(RetainedDatabaseResetter::class);
        $this->resetVolumeNames = $resetter->volumeNames($restore, $failedProjectSlugs);
        $this->showResetRetainedDatabaseModal = true;
    }

    public function closeResetRetainedDatabaseModal(): void
    {
        $this->showResetRetainedDatabaseModal = false;
        $this->resettingRestoreId = null;
        $this->resetVolumeNames = [];
    }

    /**
     * User-gated reset of a retained database import on a failed deployment.
     */
    public function resetRetainedDatabase(int $restoreId): void
    {
        $restore = $this->authorizeDownload($restoreId);

        $failedProjectSlugs = $this->getFailedProjectSlugsWithRetainedDatabase($restore);
        $resetter = app(RetainedDatabaseResetter::class);

        $result = $resetter->resetRetainedDatabase($restore, $failedProjectSlugs);

        if (($result['refused'] ?? false) === true) {
            Flux::toast(variant: 'danger', text: (string) ($result['message'] ?? __('Cannot reset retained database')));

            return;
        }

        if (($result['removed'] ?? 0) > 0) {
            $restore
                ->deployments()
                ->where('status', DeploymentStatus::FAILED)
                ->where('error', 'like', '%not retryable%')
                ->update(['error' => null]);

            $this->closeResetRetainedDatabaseModal();
            $this->retryDeployment($restoreId);

            return;
        }

        Flux::toast(variant: 'info', text: __('No retained database volumes were removed'));
    }

    /**
     * Get project names of projects that have FAILED deployments with 'already contains tables' error.
     *
     * @return list<string>
     */
    private function getFailedProjectSlugsWithRetainedDatabase(Restore $restore): array
    {
        return $restore->deployments->filter(fn($d) => $d->status === DeploymentStatus::FAILED && str_contains((string) $d->error, 'already contains tables'))->pluck('project')->filter()->values()->all();
    }

    public function updatedTargetServerId(): void
    {
        $this->showConfirmModal = false;
        $this->probeRestoreTreeSizes();
    }

    public function updatedSourceMode(): void
    {
        $this->backupId = null;
        $this->showConfirmModal = false;
        $this->seedDeploySourcePaths();
    }

    public function updatedBackupId(): void
    {
        $this->showConfirmModal = false;
        $this->seedDeploySourcePaths();
    }

    public function confirmMigration(AuditLogger $audit): void
    {
        $target = $this->selectedTarget;

        if ($target === null) {
            Flux::toast(variant: 'danger', text: __('Select a target server'));

            return;
        }

        $this->authorize('update', $this->server);

        if ($this->sourceMode === 'fresh') {
            $latestPlan = BackupPlan::latestFinalizedFor($this->server);
            if ($latestPlan === null) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Source server has no finalized backup plan', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                Flux::toast(variant: 'danger', text: __('Source server has no finalized backup plan'));

                return;
            }

            $destination = $this->server->preferredBackupDestination;
            if ($this->server->preferred_backup_destination_id === null || $destination === null) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Source server has no preferred backup destination', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                Flux::toast(variant: 'danger', text: __('Source server has no preferred backup destination'));

                return;
            }

            // Resolve the repository once here: the in-flight guard below and
            // the row creation further down both key on it.
            $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($this->server, $destination);

            // Reap orphaned QUEUED/RUNNING backups for this (source, repository)
            // BEFORE the in-flight guards below — a stranded row would otherwise
            // refuse the very run that could clear it.
            app(StaleInFlightBackupReaper::class)->reap($this->server, $repository);

            if ($this->hasRunningBackup) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Running backup exists', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                Flux::toast(variant: 'danger', text: __('A RUNNING backup already exists for this source and its destination'));

                return;
            }

            // The RUNNING guard above keeps its existing message; this broadened
            // guard also catches a QUEUED competitor (a scheduled/manual backup
            // sitting QUEUED before dispatch), which would otherwise surface as
            // an uncaught unique-constraint 500 at insert time.
            $inFlightBackupExists = Backup::where('server_id', $this->server->id)
                ->where('repository_id', $repository->id)
                ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
                ->exists();

            if ($inFlightBackupExists) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'In-flight backup exists for source and destination', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                Flux::toast(variant: 'danger', text: __('A QUEUED or RUNNING backup already exists for this source and destination'));

                return;
            }
        } else {
            if ($this->selectedBackup === null) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Select a completed backup', 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Select a completed backup'));

                return;
            }

            // Backup-mode validity guards (moved from the job).
            $backup = $this->selectedBackup;
            if ($backup->server_id !== $this->server->id) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => "Backup {$backup->id} does not belong to source server {$this->server->id}", 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Backup :id does not belong to source server :server', ['id' => $backup->id, 'server' => $this->server->id]));

                return;
            }

            if ($backup->status !== BackupStatus::COMPLETED) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => "Backup {$backup->id} is not COMPLETED", 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Backup :id is not COMPLETED', ['id' => $backup->id]));

                return;
            }

            if ($backup->snapshot_id === null || $backup->snapshot_id === '') {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => "Backup {$backup->id} has no snapshot id", 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Backup :id has no snapshot id', ['id' => $backup->id]));

                return;
            }

            if ($backup->repository === null || $backup->repository->destination->user_id !== $this->server->user_id) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => "Backup {$backup->id} destination is not owned by the source user", 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Backup :id destination is not owned by the source user', ['id' => $backup->id]));

                return;
            }

            if (!Backup::restorable()->whereKey($backup->id)->exists()) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => "Backup {$backup->id} is not restorable", 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('Backup :id is not restorable', ['id' => $backup->id]));

                return;
            }
        }

        // Reap orphaned QUEUED/RUNNING restores on the target BEFORE the guard
        // below — a stranded row would otherwise refuse the very run that could
        // clear it (applies to both fresh and backup modes).
        if ($target !== null) {
            app(StaleInFlightRestoreReaper::class)->reap($target);
        }

        if ($this->hasActiveRestoreOnTarget) {
            $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Active restore on target', 'source_mode' => $this->sourceMode, 'backup_id' => $this->sourceMode === 'backup' ? $this->backupId : null]);
            Flux::toast(variant: 'danger', text: __('A QUEUED or RUNNING restore already exists executing on the target'));

            return;
        }

        // Persist the effective deploy source default (persisted
        // deploy_source_path, else the storage item host_path, else empty
        // string) for every item the user hasn't edited, then re-check: a
        // typed path or a storage host_path resolves the source item.
        foreach ($this->deploySourceItems as $item) {
            // Items that need no user deploy source (REGENERATABLE or DERIVED)
            // auto-resolve to a system-created path — skip them here.
            if (!$this->deploySourceRequirement()->requiresUserDeploySource($item)) {
                continue;
            }

            $effective = $this->effectiveDeploySourcePath($item);

            if ($item->deploy_source_path !== $effective) {
                $item->update(['deploy_source_path' => $effective]);
            }
        }

        // Check for unresolved deploy sources when deployAfterRestore is true
        if ($this->deployAfterRestore && $this->unresolvedDeploySources->isNotEmpty()) {
            $unresolvedNames = $this->unresolvedDeploySources->map(fn($item) => ($item->storageItem?->name ?? ($item->mount_path ?? 'Unknown')) . ' (' . $item->mount_path . ')')->join(', ');
            $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Unresolved deploy sources: ' . $unresolvedNames, 'source_mode' => $this->sourceMode, 'backup_id' => $this->sourceMode === 'backup' ? $this->backupId : null]);
            Flux::toast(variant: 'danger', text: __('Deploy source paths required for: :names', ['names' => $unresolvedNames]));

            return;
        }

        // Pre-create BOTH rows from confirm time so the history card and any
        // future cancel action have something to attach to.
        if ($this->sourceMode === 'fresh') {
            try {
                [$backup, $restore] = DB::transaction(function () use ($latestPlan, $repository, $target): array {
                    $backup = Backup::createQueuedRow($this->server, $latestPlan, $repository, BackupTrigger::MIGRATION, Auth::id());

                    $restore = Restore::create([
                        'server_id' => $this->server->id,
                        'backup_id' => $backup->id,
                        'target_server_id' => $target->id,
                        'restore_databases' => true,
                        'restore_persistent' => true,
                        'deploy_after_restore' => $this->deployAfterRestore,
                        'status' => RestoreStatus::QUEUED,
                    ]);

                    return [$backup, $restore];
                });
            } catch (UniqueConstraintViolationException) {
                // The app-level guards above catch both in-flight competitors;
                // this is the check-then-act race backstop between them and the
                // insert. The transaction rolled back, so this attempt leaves
                // ZERO rows behind.
                $conflictingBackup = Backup::where('server_id', $this->server->id)
                    ->where('repository_id', $repository->id)
                    ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
                    ->exists();

                if ($conflictingBackup) {
                    $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'In-flight backup exists for source and destination', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                    Flux::toast(variant: 'danger', text: __('A QUEUED or RUNNING backup already exists for this source and destination'));
                } else {
                    $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Active restore on target', 'source_mode' => $this->sourceMode, 'backup_id' => null]);
                    Flux::toast(variant: 'danger', text: __('A QUEUED or RUNNING restore already exists executing on target server :id', ['id' => $target->id]));
                }

                return;
            }
        } else {
            $backup = $this->selectedBackup;

            try {
                $restore = DB::transaction(
                    fn() => Restore::create([
                        'server_id' => $this->server->id,
                        'backup_id' => $backup->id,
                        'target_server_id' => $target->id,
                        'restore_databases' => true,
                        'restore_persistent' => true,
                        'deploy_after_restore' => $this->deployAfterRestore,
                        'status' => RestoreStatus::QUEUED,
                    ]),
                );
            } catch (UniqueConstraintViolationException) {
                $audit->record(AuditAction::MIGRATION_RUN, AuditResult::FAILURE, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'error' => 'Active restore on target', 'source_mode' => $this->sourceMode, 'backup_id' => $this->backupId]);
                Flux::toast(variant: 'danger', text: __('A QUEUED or RUNNING restore already exists executing on target server :id', ['id' => $target->id]));

                return;
            }
        }

        RunMigrationJob::dispatch($this->server->id, $target->id, $backup->id, $restore->id);

        $audit->record(AuditAction::MIGRATION_RUN, AuditResult::SUCCESS, Server::class, $this->server->id, "{$this->server->name} → {$target->name}", ['source_server_id' => $this->server->id, 'target_server_id' => $target->id, 'source_mode' => $this->sourceMode, 'backup_id' => $this->sourceMode === 'backup' ? $this->backupId : null, 'deploy_after_restore' => $this->deployAfterRestore]);

        if ($this->sourceMode === 'backup') {
            if ($this->deployAfterRestore) {
                Flux::toast(variant: 'success', text: __('Migration started from backup #:id — data will be restored and deployed to the target', ['id' => $this->backupId]));
            } else {
                Flux::toast(variant: 'success', text: __('Migration started from backup #:id — data lands in a fresh folder on the target, source stays untouched', ['id' => $this->backupId]));
            }
        } else {
            if ($this->deployAfterRestore) {
                Flux::toast(variant: 'success', text: __('Migration started — data will be restored and deployed to the target'));
            } else {
                Flux::toast(variant: 'success', text: __('Migration started — data lands in a fresh folder on the target, source stays untouched'));
            }
        }

        $this->resetWizard();
    }

    public function closeConfirm(): void
    {
        $this->showConfirmModal = false;
    }

    private function resetWizard(): void
    {
        $this->showConfirmModal = false;
        $this->targetServerId = null;
        $this->sourceMode = 'fresh';
        $this->backupId = null;
    }
};
?>

<x-slot name="title">{{ __('Migrate') }}</x-slot>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Migrate') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex flex-col gap-6">
        <div>
            <flux:heading size="xl">{{ __('Migrate server') }}</flux:heading>
            <flux:subheading>
                {{ __('Pick a target host, review what will be copied (persistent volumes + databases, cache excluded), and confirm.') }}
            </flux:subheading>
        </div>

        {{-- Source mode --}}
        <flux:card>
            <flux:heading size="sm">{{ __('Source') }}</flux:heading>
            <div class="mt-4">
                <flux:radio.group wire:model.live="sourceMode" variant="segmented" data-test="source-mode">
                    <flux:radio value="fresh">{{ __('Fresh backup') }}</flux:radio>
                    <flux:radio value="backup">{{ __('Existing backup') }}</flux:radio>
                </flux:radio.group>
            </div>

            @if ($this->sourceMode === 'backup')
                <div class="mt-4">
                    @if ($this->availableBackups->isEmpty())
                        <flux:callout variant="danger" icon="exclamation-triangle" data-test="callout-no-backups">
                            <flux:callout.text>
                                {{ __('No completed backups for this server. Run a backup first, then migrate from it.') }}
                            </flux:callout.text>
                        </flux:callout>
                    @else
                        <flux:field>
                            <flux:label>{{ __('Backup') }}</flux:label>
                            <flux:select wire:model.live="backupId" searchable data-test="migrate-backup-select">
                                <flux:select.option value="">—</flux:select.option>
                                @foreach ($this->availableBackups as $availableBackup)
                                    <flux:select.option :value="$availableBackup->id">
                                        #{{ $availableBackup->id }} · {{ \App\Support\LocalTime::format($availableBackup->completed_at, 'D, M j, Y g:i A') ?? '—' }} · {{ $availableBackup->repository?->destination?->name ?? '—' }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:description>{{ __('Showing the 50 most recent completed backups') }}</flux:description>
                        </flux:field>
                    @endif
                </div>
            @endif
        </flux:card>

        {{-- Target picker --}}
        <flux:card>
            <flux:heading size="sm">{{ __('Target host') }}</flux:heading>

            @if ($this->noEligibleTarget)
                <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4">
                    <flux:callout.heading>{{ __('No eligible target hosts') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Add another server and wait for it to connect before you can migrate.') }}
                    </flux:callout.text>
                    <flux:button :href="route('servers.create')" variant="primary" class="mt-3" wire:navigate data-test="add-target-server">
                        <flux:icon.plus variant="mini" />
                        {{ __('Add target server') }}
                    </flux:button>
                </flux:callout>
            @else
                <div class="mt-4">
                    <flux:field>
                        <flux:label>{{ __('Destination server') }}</flux:label>
                        <flux:select wire:model.live="targetServerId" searchable data-test="migrate-target-select">
                            <flux:select.option value="">—</flux:select.option>
                            @foreach ($this->targetServers as $targetOption)
                                <flux:select.option :value="$targetOption->id" :selected="$targetOption->id === (int) $this->targetServerId">
                                    {{ $targetOption->name }}
                                    ({{ $targetOption->hostname }}:{{ $targetOption->ssh_port }})
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>
                </div>
            @endif
        </flux:card>

        {{-- Requirement callouts --}}
        @if ($this->sourceMode === 'fresh')
            @if ($this->hasNoPlan)
                <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="callout-no-plan">
                    <flux:callout.heading>{{ __('No backup plan yet') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Scan the server first to discover storage, then build a backup plan.') }}
                    </flux:callout.text>
                </flux:callout>
            @elseif ($this->planNotFinalized)
                <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="callout-plan-not-finalized">
                    <flux:callout.heading>{{ __('Backup plan not finalized') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Finalize the backup plan before migrating.') }}
                    </flux:callout.text>
                    <flux:button :href="route('plans.index')" variant="primary" class="mt-3" wire:navigate data-test="go-to-plans">
                        {{ __('Go to plans') }}
                    </flux:button>
                </flux:callout>
            @elseif ($this->noPreferredDestination)
                <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4" data-test="callout-no-destination">
                    <flux:callout.heading>{{ __('No preferred backup destination') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Set a preferred backup destination on the server before migrating.') }}
                    </flux:callout.text>
                    <flux:button :href="route('servers.edit', $server)" variant="primary" class="mt-3" wire:navigate data-test="edit-server-destination">
                        {{ __('Set destination') }}
                    </flux:button>
                </flux:callout>
            @endif
        @endif

        {{-- Review: what gets copied --}}
        @if ($this->sourceMode === 'fresh' && $this->latestPlan !== null)
            <flux:card>
                <div class="flex items-center justify-between">
                    <flux:heading size="sm">{{ __('What will be copied') }}</flux:heading>
                    @if ($this->includedTotalSize !== null && $this->includedTotalSize > 0)
                        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                            {{ __('Total') }}: {{ ByteSize::from($this->includedTotalSize)->toNullableHuman() }}
                        </flux:text>
                    @endif
                </div>

                {{-- Persistent volumes section --}}
                @if ($this->includedItems->isNotEmpty())
                    <div class="mt-4">
                        <flux:heading level="4" class="mb-2">{{ __('Persistent volumes') }}</flux:heading>
                        <x-table-scroll :label="__('Persistent volumes')">
                            <flux:table class="min-w-[40rem] lg:min-w-full">
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                                    <flux:table.column>{{ __('Policy') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                                </flux:table.columns>
                                <flux:table.rows>
                                    @foreach ($this->includedItems as $item)
                                        <flux:table.row :key="$item->id">
                                            <flux:table.cell class="font-mono text-sm">{{ $item->mount_path ?? '—' }}
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <flux:badge :color="$item->policy->badgeColor()" size="sm">
                                                    {{ $item->policy->label() }}
                                                </flux:badge>
                                            </flux:table.cell>
                                            <flux:table.cell align="end">
                                                @if ($item->size_bytes !== null)
                                                    {{ ByteSize::from($item->size_bytes)->toNullableHuman() }}
                                                @else
                                                    <span class="text-zinc-400">—</span>
                                                @endif
                                            </flux:table.cell>
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </x-table-scroll>
                    </div>
                @endif

                {{-- Databases section --}}
                @if ($this->databaseApplications->isNotEmpty())
                    <div class="mt-4">
                        <flux:heading level="4" class="mb-2 flex items-center gap-2">
                            {{ __('Databases') }}
                            <flux:icon.archive-box variant="mini" class="text-zinc-400" />
                        </flux:heading>
                        <flux:callout variant="info" icon="information-circle" class="mb-3">
                            <flux:callout.text class="text-sm">
                                {{ __('Database dumps (pg_dump/mysqldump) run at migration time and are included in the restore.') }}
                            </flux:callout.text>
                        </flux:callout>
                        <x-table-scroll :label="__('Databases')">
                            <flux:table class="min-w-[40rem] lg:min-w-full">
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                                    <flux:table.column>{{ __('Image') }}</flux:table.column>
                                    <flux:table.column>{{ __('Container') }}</flux:table.column>
                                </flux:table.columns>
                                <flux:table.rows>
                                    @foreach ($this->databaseApplications as $app)
                                        <flux:table.row :key="$app->id">
                                            <flux:table.cell>{{ $app->displayName() }}</flux:table.cell>
                                            <flux:table.cell class="font-mono text-sm">{{ $app->image }}
                                            </flux:table.cell>
                                            <flux:table.cell>{{ $app->container_name ?? '—' }}</flux:table.cell>
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </x-table-scroll>
                    </div>
                @endif

                {{-- Excluded items section --}}
                @if ($this->excludedItems->isNotEmpty())
                    <div class="mt-4">
                        <flux:heading level="4" class="mb-2">{{ __('Not copied — excluded') }}</flux:heading>
                        @if ($this->deploySourceItems->contains(fn($item) => $this->deploySourceRequirement()->requiresUserDeploySource($item)))
                            <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                                {{ __('The path points to where the excluded persistent data lives on the target; missing paths are created there.') }}
                            </flux:text>
                        @endif
                        <flux:callout variant="info" icon="information-circle" class="mb-3">
                            <flux:callout.text class="text-sm">
                                {{ __('Never copied — excluded data is not moved') }}
                            </flux:callout.text>
                        </flux:callout>
                        <x-table-scroll :label="__('Excluded items')">
                            <flux:table class="min-w-[40rem] lg:min-w-full">
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                                    <flux:table.column>{{ __('Policy') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                                    <flux:table.column>{{ __('Deploy source') }}</flux:table.column>
                                </flux:table.columns>
                                <flux:table.rows>
                                    @foreach ($this->excludedItems as $item)
                                        <flux:table.row :key="$item->id" class="opacity-50">
                                            <flux:table.cell class="font-mono text-sm">{{ $item->mount_path ?? '—' }}
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <flux:badge :color="$item->policy->badgeColor()" size="sm">
                                                    {{ $item->policy->label() }}
                                                </flux:badge>
                                            </flux:table.cell>
                                            <flux:table.cell align="end">
                                                @if ($item->size_bytes !== null)
                                                    {{ ByteSize::from($item->size_bytes)->toNullableHuman() }}
                                                @else
                                                    <span class="text-zinc-400">—</span>
                                                @endif
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                @if ($this->deploySourceItems->contains('id', $item->id) && $this->deploySourceRequirement()->requiresUserDeploySource($item))
                                                    {{-- Deploy source input for SKIP/EXCLUDE items that require a deploy source --}}
                                                    <flux:field>
                                                        <flux:input wire:model.live.debounce.300ms="deploySourcePaths.{{ $item->id }}" :value="$this->effectiveDeploySourcePath($item)" placeholder="{{ $item->storageItem?->host_path ?? __('Enter deploy source path') }}" data-test="deploy-source-{{ $item->storageItem?->id ?? $item->id }}" class="max-w-xs" />
                                                    </flux:field>
                                                @elseif (in_array($item->policy, [Policy::SKIP, Policy::EXCLUDE]) && !$item->included)
                                                    {{-- SKIP/EXCLUDE items that don't require a deploy source --}}
                                                    <span class="text-zinc-500 dark:text-zinc-400 text-sm italic">{{ __('Deploy source not required') }}</span>
                                                @else
                                                    {{-- Informational only for ASK and other excluded items --}}
                                                    <span class="text-zinc-500 dark:text-zinc-400 text-sm italic">{{ __('Not copied') }}</span>
                                                @endif
                                            </flux:table.cell>
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </x-table-scroll>
                    </div>
                @endif
            </flux:card>
        @elseif ($this->sourceMode === 'backup' && $this->selectedBackup !== null)
            @php
                $backup = $this->selectedBackup;
                $storedBytes = $backup->manifest['snapshot']['stored_bytes'] ?? null;
                $dbDumps = $backup->manifest['db_dumps'] ?? [];
                $counts = ['ok' => 0, 'failed' => 0, 'skipped' => 0];
                $okDumps = [];
                foreach ($dbDumps as $dump) {
                    if (!is_array($dump)) {
                        continue;
                    }
                    $status = $dump['status'] ?? null;
                    if (array_key_exists($status, $counts)) {
                        $counts[$status]++;
                    }
                    if ($status === 'ok') {
                        $okDumps[] = $dump;
                    }
                }
                $composeLabels = [];
                $backupServer = $backup->server;
                if ($backupServer !== null) {
                    $backupServer->loadMissing('applications');
                    $backupApplications = $backupServer->applications;
                    if ($backupApplications instanceof \Illuminate\Support\Collection && !$backupApplications->isEmpty()) {
                        $composeLabels = \App\Services\StorageDiscovery\ApplicationNaming::projectLabels($backupServer->getKey(), \App\Services\StorageDiscovery\ApplicationNaming::factsFor($backupApplications));
                    }
                }
                $composeProjects = array_map(fn(array $entry): string => $composeLabels[$entry['project'] ?? ''] ?? 'unknown-compose-project', app(ComposeBundleBuilder::class)->describe($backup));
            @endphp

            <flux:card data-test="backup-preview">
                <div class="flex items-center justify-between">
                    <flux:heading size="sm">{{ __('What will be copied') }}</flux:heading>
                </div>

                <div class="mt-4 space-y-3 text-sm">
                    <div>
                        {{ __('Backup #') }}{{ $backup->id }} · {{ \App\Support\LocalTime::format($backup->completed_at, 'D, M j, Y g:i A') ?? '—' }} · {{ $backup->repository?->destination?->name ?? '—' }}
                    </div>

                    <div>
                        {{ __('Snapshot ') }}{{ Str::limit((string) ($backup->manifest['snapshot']['snapshot_id'] ?? '—'), 12, '…') }} · {{ __('stored ') }}{{ $storedBytes !== null ? ByteSize::from($storedBytes)->toNullableHuman() : '—' }}
                    </div>

                    <div>
                        {{ __('Databases: ') }}{{ $counts['ok'] }} {{ __('ready') }}, {{ $counts['failed'] }} {{ __('failed') }}, {{ $counts['skipped'] }} {{ __('skipped') }}
                        @foreach ($okDumps as $dump)
                            <flux:badge size="sm" class="ml-2">
                                {{ $dump['engine'] ?? '—' }} · {{ $dump['slug'] ?? '—' }}
                            </flux:badge>
                        @endforeach
                    </div>

                    <div>
                        {{ __('Compose projects: ') }}
                        @if ($composeProjects)
                            {{ implode(', ', $composeProjects) }}
                        @else
                            {{ __('No compose files in this backup.') }}
                        @endif
                    </div>

                    <div class="text-zinc-500 dark:text-zinc-400 italic">
                        @if ($this->deployAfterRestore && $composeProjects)
                            {{ __('Named docker volumes are remapped, database dumps are imported, and data is moved to the deploy root.') }}
                        @else
                            {{ __('Data lands in a fresh folder on the target; named docker volumes and database imports stay manual.') }}
                        @endif
                    </div>
                </div>

                {{-- Deploy source inputs for SKIP/EXCLUDE items from backup's plan --}}
                @if ($this->deploySourceItems->contains(fn($item) => $this->deploySourceRequirement()->requiresUserDeploySource($item)))
                    <div class="mt-6">
                        <flux:heading level="4" class="mb-2">{{ __('Deploy source paths') }}</flux:heading>
                        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                            {{ __('The path points to where the excluded persistent data lives on the target; missing paths are created there.') }}
                        </flux:text>
                        <flux:callout variant="info" icon="information-circle" class="mb-3">
                            <flux:callout.text class="text-sm">
                                {{ __('These excluded volumes need a source path on the target host for deployment.') }}
                            </flux:callout.text>
                        </flux:callout>
                        <x-table-scroll :label="__('Deploy source paths')">
                            <flux:table class="min-w-[40rem] lg:min-w-full">
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                                    <flux:table.column>{{ __('Policy') }}</flux:table.column>
                                    <flux:table.column>{{ __('Deploy source') }}</flux:table.column>
                                </flux:table.columns>
                                <flux:table.rows>
                                    @foreach ($this->deploySourceItems as $item)
                                        @if (!$this->deploySourceRequirement()->requiresUserDeploySource($item))
                                            @continue
                                        @endif
                                        <flux:table.row :key="$item->id">
                                            <flux:table.cell class="font-mono text-sm">{{ $item->mount_path ?? '—' }}
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <flux:badge :color="$item->policy->badgeColor()" size="sm">
                                                    {{ $item->policy->label() }}
                                                </flux:badge>
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <flux:field>
                                                    <flux:input wire:model.live.debounce.300ms="deploySourcePaths.{{ $item->id }}" :value="$this->effectiveDeploySourcePath($item)" placeholder="{{ $item->storageItem?->host_path ?? __('Enter deploy source path') }}" data-test="deploy-source-{{ $item->storageItem?->id ?? $item->id }}" class="max-w-xs" />
                                                </flux:field>
                                            </flux:table.cell>
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </x-table-scroll>
                    </div>
                @endif
            </flux:card>
        @endif

        {{-- Confirm button --}}
        @if (($this->sourceMode === 'fresh' && $this->latestPlan !== null && $this->selectedTarget !== null) || ($this->sourceMode === 'backup' && $this->selectedTarget !== null && $this->selectedBackup !== null))
            <flux:card>
                <div class="flex items-center justify-between">
                    <div>
                        <flux:heading size="sm">{{ __('Ready to migrate') }}</flux:heading>
                        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                            {{ __('From') }} <strong>{{ $server->name }}</strong> {{ __('to') }}
                            <strong>{{ $this->selectedTarget->name }}</strong>
                        </flux:text>
                    </div>
                    <flux:button variant="primary" wire:click="$set('showConfirmModal', true)" :disabled="$this->confirmBlocked || ($this->sourceMode === 'fresh' && $this->hasRunningBackup) || $this->hasActiveRestoreOnTarget" data-test="open-migrate-confirm">
                        {{ __('Review & confirm') }}
                    </flux:button>
                </div>

                @if ($this->sourceMode === 'fresh' && $this->hasRunningBackup)
                    <flux:callout variant="warning" icon="exclamation-triangle" class="mt-3">
                        <flux:callout.text class="text-sm">
                            {{ __('A backup is currently running for this source and destination. Wait for it to complete before migrating.') }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if ($this->hasActiveRestoreOnTarget)
                    <flux:callout variant="warning" icon="exclamation-triangle" class="mt-3">
                        <flux:callout.text class="text-sm">
                            {{ __('A restore is already running on the target server. Wait for it to complete before migrating.') }}
                        </flux:callout.text>
                    </flux:callout>
                @endif

                {{-- Deploy after restore toggle and unresolved sources: reachable while blocked --}}
                @if ($this->selectedTarget !== null)
                    <div class="mt-4 space-y-4">
                        {{-- Unresolved deploy sources callout --}}
                        @if ($this->deployAfterRestore && $this->unresolvedDeploySources->isNotEmpty())
                            <flux:callout variant="danger" icon="exclamation-triangle" data-test="callout-unresolved-deploy-sources">
                                <flux:callout.heading>{{ __('Deploy source paths required') }}</flux:callout.heading>
                                <flux:callout.text class="text-sm">
                                    {{ __('The following excluded volumes need a deploy source path on the target host before migration can proceed:') }}
                                    <ul class="mt-2 list-disc list-inside space-y-1">
                                        @foreach ($this->unresolvedDeploySources as $item)
                                            <li>
                                                <strong>{{ $item->storageItem?->name ?? ($item->mount_path ?? 'Unknown') }}</strong>
                                                ({{ $item->mount_path ?? '—' }})
                                            </li>
                                        @endforeach
                                    </ul>
                                </flux:callout.text>
                            </flux:callout>
                        @endif

                        <flux:field>
                            <flux:checkbox wire:model="deployAfterRestore" data-test="deploy-after-restore" aria-describedby="managed-orchestrator-hint" :label="__('Start stacks after the data lands')" />
                        </flux:field>
                        @if ($this->managedBy() !== null)
                            <p id="managed-orchestrator-hint" class="text-sm text-zinc-500 dark:text-zinc-400" data-test="callout-managed-orchestrator">
                                {{ __('This server\'s stacks are managed by :orchestrator. Storvanta will deliver the data but not start the stack unless you tick the box.', ['orchestrator' => $this->managedBy()]) }}
                            </p>
                        @endif
                    </div>
                @endif
            </flux:card>
        @endif

        {{-- Free up space: user-gated cleanup of completed restore trees on the target --}}
        @if ($this->selectedTarget !== null)
            <flux:card>
                <div class="flex items-center justify-between">
                    <flux:heading size="sm">{{ __('Free up space') }}</flux:heading>
                </div>
                <flux:text size="sm" class="mt-2 text-zinc-500 dark:text-zinc-400">
                    {{ __('Completed restore trees on :target. Removing one frees disk space; the restore record is kept.', ['target' => $this->selectedTarget->name]) }}
                </flux:text>

                @if ($this->listableRestoreTrees->isEmpty())
                    <flux:text size="sm" class="mt-3 text-zinc-500 dark:text-zinc-400">
                        {{ __('No completed restore trees on this target.') }}
                    </flux:text>
                @else
                    <x-table-scroll class="mt-4" :label="__('Restore trees')">
                        <flux:table class="min-w-[40rem] lg:min-w-full">
                            <flux:table.columns>
                                <flux:table.column>{{ __('Restore') }}</flux:table.column>
                                <flux:table.column>{{ __('Backup') }}</flux:table.column>
                                <flux:table.column>{{ __('Target path') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Size on host') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($this->listableRestoreTrees as $restoreTree)
                                    <flux:table.row :key="$restoreTree->id">
                                        <flux:table.cell>#{{ $restoreTree->id }}</flux:table.cell>
                                        <flux:table.cell>#{{ $restoreTree->backup_id }}</flux:table.cell>
                                        <flux:table.cell class="min-w-0">
                                            <span class="block whitespace-pre-wrap break-words font-mono text-sm">
                                                {{ $restoreTree->target_path ?? '—' }}
                                            </span>
                                        </flux:table.cell>
                                        <flux:table.cell align="end">
                                            @if (!array_key_exists($restoreTree->id, $this->restoreTreeSizes))
                                                {{ \App\Support\ByteSize::from(null)->toNullableHuman() }}
                                            @else
                                                {{ \App\Support\ByteSize::from($this->restoreTreeSizes[$restoreTree->id])->toNullableHuman() }}
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell align="end">
                                            @if ($restoreTree->hasSucceededDeploymentWithTrueFlag())
                                                {{-- True-flag deployment: unconditionally blocked, no force affordance --}}
                                                <span class="text-xs text-zinc-500 dark:text-zinc-400" title="{{ __('a deployed stack may still use this tree') }}" data-test="free-space-blocked-{{ $restoreTree->id }}">
                                                    {{ __('a deployed stack may still use this tree') }}
                                                </span>
                                            @elseif ($restoreTree->hasSucceededDeploymentWithOnlyNullFlag())
                                                {{-- Null-only block: legacy rows, show force-delete affordance --}}
                                                <x-row-action danger icon="trash" wire:click="confirmForceDeleteRestoreTree({{ $restoreTree->id }})" data-test="free-space-force-delete-{{ $restoreTree->id }}" class="text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20" title="{{ __('Deployment tracking predates this migration — confirm the stack no longer uses this tree') }}">
                                                    {{ __('Force delete') }}
                                                </x-row-action>
                                            @else
                                                {{-- No block: normal delete --}}
                                                <x-row-action danger icon="trash" wire:click="confirmDeleteRestoreTree({{ $restoreTree->id }})" data-test="free-space-delete-{{ $restoreTree->id }}">
                                                    {{ __('Delete') }}
                                                </x-row-action>
                                            @endif
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </x-table-scroll>
                @endif
            </flux:card>
        @endif

        {{-- Recent migrations --}}
        <flux:card>
            <flux:heading size="sm">{{ __('Recent migrations') }}</flux:heading>
            <div class="mt-3" @if ($this->hasRunningMigration) wire:poll.5s @endif data-test="migration-history">
                @forelse ($this->recentMigrations as $restore)
                    <div wire:key="migration-{{ $restore->id }}" class="flex items-center justify-between gap-4 border-b border-zinc-100 py-2 last:border-0 dark:border-zinc-800">
                        <div class="min-w-0">
                            @if ($restore->status->isInFlight())
                                <div class="min-w-0">
                                    <a href="{{ route('restores.create', ['restore' => $restore->id]) }}" class="block" wire:navigate data-test="migration-row-link">
                                        <span class="font-medium text-sm">#{{ $restore->id }} · backup #{{ $restore->backup_id }}</span>
                                        <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ $restore->server?->name ?? '—' }} -> {{ $restore->targetServer?->name ?? '—' }}</span>
                                    </a>
                                    <x-ops.in-flight variant="row" :badgeLabel="$restore->status->label()" :badgeColor="$restore->status->badgeColor()" :percent="$restore->progress_percent" :bytes-done="$restore->progress_bytes_done" :bytes-total="$restore->progress_total_bytes" class="ml-2">
                                        <x-slot:actions>
                                            <x-row-action danger icon="x-circle" wire:click.stop="confirmCancelMigration({{ $restore->id }})" data-test="cancel-migration-{{ $restore->id }}">
                                                {{ __('Cancel') }}
                                            </x-row-action>
                                        </x-slot:actions>
                                        <div class="block whitespace-pre-wrap break-words font-mono text-sm text-zinc-500">
                                            {{ $restore->target_path ?? '—' }}
                                        </div>
                                    </x-ops.in-flight>
                                </div>
                            @else
                                <a href="{{ route('restores.create', ['restore' => $restore->id]) }}" class="block" wire:navigate data-test="migration-row-link">
                                    <div class="flex items-center gap-2">
                                        <span class="font-medium">#{{ $restore->id }} · backup #{{ $restore->backup_id }}</span>
                                        <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ $restore->server?->name ?? '—' }} -> {{ $restore->targetServer?->name ?? '—' }}</span>
                                        <flux:badge :color="$restore->status->badgeColor()" class="ml-2">
                                            {{ $restore->status->label() }}
                                        </flux:badge>
                                    </div>
                                </a>
                            @endif
                            @if (!$restore->status->isInFlight())
                                @php
                                    // Project deployments = all deployments excluding __deployment__ sentinel
                                    $projectDeployments = $restore->deployments->reject(fn($d) => $d->project === '__deployment__');

                                    // A project deployment has "started" if started_at is not null
                                    $hasStartedProjectDeployment = $projectDeployments->where('started_at', '!=', null)->isNotEmpty();

                                    // Show deploy_path only for project deployments that have started (started_at not null)
                                    $startedProjectDeploymentsWithPath = $projectDeployments->where('started_at', '!=', null)->where('deploy_path', '!=', null);

                                    // Show relaunch command if no project deployment has started
                                    $showRelaunchCommand = $restore->status === RestoreStatus::COMPLETED && !$hasStartedProjectDeployment;
                                @endphp
                                @if ($startedProjectDeploymentsWithPath->isNotEmpty())
                                    @foreach ($startedProjectDeploymentsWithPath as $deployment)
                                        <flux:text size="sm" class="block whitespace-pre-wrap break-words font-mono text-recovery-teal" data-test="deploy-path">
                                            {{ $deployment->deploy_path }}
                                        </flux:text>
                                    @endforeach
                                @else
                                    <flux:text size="sm" class="block whitespace-pre-wrap break-words font-mono text-zinc-500">
                                        {{ $restore->target_path ?? '—' }}
                                    </flux:text>
                                @endif
                                @if ($restore->status === RestoreStatus::COMPLETED)
                                    <x-restore.compose-downloads :restore="$restore" :entries="$this->composeArtifactsFor($restore)" :labels="$this->composeProjectLabelsFor($restore)" :deploy-after-restore="$restore->deploy_after_restore" />
                                    @if ($showRelaunchCommand)
                                        <x-restore.relaunch-commands :restore="$restore" :applications="$this->relaunchApplicationsFor($restore)" :restored-paths="$this->restoredHostPathsFor($restore)" />
                                    @endif

                                    {{-- Deployment block --}}
                                    <div class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800" @if (!$this->hasRunningMigration) wire:poll.5s @endif data-test="deployment-block">
                                        @php
                                            $deployments = $restore->deployments;
                                            $labels = $this->composeProjectLabelsFor($restore);
                                            // Separate __deployment__ sentinel from real project deployments
                                            $deploymentSentinel = $deployments->firstWhere('project', '__deployment__');
                                            $projectDeployments = $deployments->reject(fn($d) => $d->project === '__deployment__');

                                            $hasRunning = $projectDeployments->where('status', DeploymentStatus::RUNNING)->isNotEmpty();
                                            $hasPending = $projectDeployments->where('status', DeploymentStatus::PENDING)->isNotEmpty();
                                            $hasFailed = $projectDeployments->where('status', DeploymentStatus::FAILED)->isNotEmpty();
                                            $hasAnyProject = $projectDeployments->isNotEmpty();

                                            // Check for non-retryable errors on project deployments
                                            $hasNonRetryableError = $projectDeployments->where('status', DeploymentStatus::FAILED)->filter(fn($d) => $d->error && str_contains($d->error, 'not retryable'))->isNotEmpty();

                                            // Sentinel (whole-run failure) handling
                                            $hasSentinelFailure = $deploymentSentinel && $deploymentSentinel->status === DeploymentStatus::FAILED;
                                            $sentinelError = $hasSentinelFailure ? $deploymentSentinel->error : null;

                                            // Show retry button if:
                                            // - There's a sentinel failure (whole-run failure) OR
                                            // - There are failed project deployments (and no in-flight, no non-retryable)
                                            $showRetryButton = $hasSentinelFailure || ($hasFailed && !$hasRunning && !$hasPending && !$hasNonRetryableError);
                                        @endphp

                                        @if (!$hasAnyProject && !$hasSentinelFailure)
                                            @if (!$restore->deploy_after_restore)
                                                <flux:text size="sm" class="text-zinc-500" data-test="deployment-not-requested">
                                                    {{ __('Not deployed') }}
                                                </flux:text>
                                            @else
                                                <div data-test="deployment-empty">
                                                    <flux:text size="sm" class="text-zinc-500">
                                                        {{ __('No compose projects to deploy') }}
                                                    </flux:text>
                                                    @if ($showRetryButton)
                                                        <flux:button variant="outline" size="sm" class="mt-2" wire:click="retryDeployment({{ $restore->id }})" data-test="retry-deployment">
                                                            {{ __('Retry deployment') }}
                                                        </flux:button>
                                                    @endif
                                                </div>
                                            @endif
                                        @else
                                            {{-- Render whole-run failure block if sentinel exists and is FAILED --}}
                                            @if ($hasSentinelFailure)
                                                <div class="mb-3 p-3 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800" data-test="deployment-sentinel-failure">
                                                    <flux:text size="sm" class="font-medium text-red-800 dark:text-red-200">
                                                        {{ __('Deployment failed') }}
                                                    </flux:text>
                                                    @if ($sentinelError)
                                                        <flux:text size="xs" class="text-red-600 dark:text-red-400 mt-1 whitespace-pre-wrap break-all min-w-0 max-h-24 overflow-y-auto">
                                                            {{ $sentinelError }}
                                                        </flux:text>
                                                    @endif
                                                </div>
                                            @endif

                                            {{-- Render project deployment rows (excluding __deployment__) --}}
                                            @foreach ($projectDeployments as $deployment)
                                                @php
                                                    $isInProgress = in_array($deployment->status, [DeploymentStatus::PENDING, DeploymentStatus::RUNNING], true);
                                                    // Only show deploy_path if this deployment has started (started_at not null)
                                                    $showDeployPath = $deployment->started_at !== null;
                                                @endphp
                                                <div class="mt-2 @if ($this->deploymentId === $deployment->id) ring-2 ring-access-blue dark:ring-access-blue @endif" @if ($this->deploymentId === $deployment->id) data-test="deployment-highlight-{{ $deployment->id }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })" @else data-test="deployment-row" @endif>
                                                    <div class="flex items-center gap-2">
                                                        @if ($isInProgress)
                                                            <x-ops.in-flight variant="row" :label="$labels[$deployment->project] ?? 'unknown-compose-project'" :badgeLabel="$deployment->status->label()" :badgeColor="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}" />
                                                        @else
                                                            <span class="font-medium text-sm">{{ $labels[$deployment->project] ?? 'unknown-compose-project' }}</span>
                                                            <flux:badge :color="$deployment->status->badgeColor()" class="ml-2" data-test="deployment-status-{{ $deployment->status->value }}">
                                                                {{ $deployment->status->label() }}
                                                            </flux:badge>
                                                        @endif
                                                    </div>
                                                    @if ($showDeployPath && $deployment->deploy_path)
                                                        <flux:text size="sm" class="block whitespace-pre-wrap break-words font-mono text-recovery-teal" data-test="deploy-path">
                                                            {{ $deployment->deploy_path }}
                                                        </flux:text>
                                                    @endif
                                                    @if ($deployment->phase !== null)
                                                        <flux:text size="xs" class="text-zinc-500">
                                                            {{ $deployment->phase->label() }}
                                                        </flux:text>
                                                    @endif
                                                    @if ($deployment->status === DeploymentStatus::FAILED && $deployment->error && str_contains($deployment->error, 'already contains tables'))
                                                        <flux:button variant="outline" size="sm" class="mt-2" wire:click="openResetRetainedDatabaseModal({{ $restore->id }})" data-test="reset-retained-database">
                                                            {{ __('Reset retained database') }}
                                                        </flux:button>
                                                    @endif
                                                    @if ($deployment->error)
                                                        <flux:text size="xs" class="{{ $deployment->status === DeploymentStatus::SKIPPED ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400' }} whitespace-pre-wrap break-all min-w-0 max-h-24 overflow-y-auto">
                                                            {{ $deployment->error }}
                                                        </flux:text>
                                                    @endif
                                                </div>
                                            @endforeach

                                            @if ($showRetryButton)
                                                <flux:button variant="outline" size="sm" class="mt-2" wire:click="retryDeployment({{ $restore->id }})" data-test="retry-deployment">
                                                    {{ __('Retry deployment') }}
                                                </flux:button>
                                            @endif
                                        @endif
                                    </div>
                                @endif
                            @endif
                            @if ($restore->status === RestoreStatus::FAILED && $restore->error)
                                <flux:text size="sm" class="block text-red-600 dark:text-red-400 whitespace-pre-wrap break-all min-w-0 max-h-24 overflow-y-auto">
                                    {{ $restore->error }}
                                </flux:text>
                            @endif
                            <flux:text size="sm" class="block truncate text-zinc-500">
                                {{ __('Target') }}: {{ $restore->targetServer?->name ?? '—' }}
                            </flux:text>
                        </div>
                        <flux:text size="sm" class="shrink-0 text-zinc-500">
                            {{ $restore->started_at?->diffForHumans() ?? 'queued' }}
                        </flux:text>
                    </div>
                @empty
                    <flux:text size="sm" class="text-zinc-500">{{ __('No migrations for this server yet.') }}
                    </flux:text>
                @endforelse
            </div>
        </flux:card>

        {{-- Confirmation modal --}}
        <flux:modal name="migrate-confirm" wire:model="showConfirmModal" @close="closeConfirm" class="max-w-lg">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Migrate to a new host?') }}</flux:heading>
                    <flux:subheading>
                        @if ($this->sourceMode === 'backup')
                            {{ __('Backup #') }}{{ $this->selectedBackup?->id ?? '—' }} {{ __('will be restored onto ') }}{{ $this->selectedTarget?->name ?? 'the target' }}.
                            {{ __('Data always lands in a fresh folder on the target; the source stays completely untouched.') }}
                        @else
                            {{ __('The source server') }} <strong>{{ $server->name }}</strong>
                            {{ __('will be backed up to its preferred destination and restored onto') }}
                            <strong>{{ $this->selectedTarget?->name ?? 'the target' }}</strong>.
                            {{ __('Data always lands in a fresh folder on the target; the source stays completely untouched.') }}
                        @endif
                    </flux:subheading>
                </div>

                @if ($this->selectedTarget !== null)
                    <div>
                        <flux:label>{{ __('Target server') }}</flux:label>
                        <flux:text class="font-medium">{{ $this->selectedTarget->name }}</flux:text>
                    </div>

                    @if ($this->sourceMode === 'fresh')
                        <div>
                            <flux:label>{{ __('What will be copied') }}</flux:label>
                            <div class="space-y-1 text-sm">
                                @if ($this->includedItems->isNotEmpty())
                                    <div>
                                        <span class="font-medium">{{ __('Persistent volumes') }}</span>
                                        <span class="ml-2 text-zinc-500">({{ $this->includedItems->count() }}
                                            {{ Str::plural('item', $this->includedItems->count()) }},
                                            {{ ByteSize::from($this->includedTotalSize ?? 0)->toNullableHuman() }})</span>
                                    </div>
                                @endif
                                @if ($this->databaseApplications->isNotEmpty())
                                    <div>
                                        <span class="font-medium">{{ __('Databases') }}</span>
                                        <span class="ml-2 text-zinc-500">({{ $this->databaseApplications->count() }}
                                            {{ Str::plural('database', $this->databaseApplications->count()) }})</span>
                                    </div>
                                @endif
                                <div class="text-zinc-500 italic">
                                    {{ __('Cache and excluded paths are never copied') }}
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                        <flux:button variant="filled" wire:click="closeConfirm">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="primary" wire:click="confirmMigration" data-test="confirm-migration" :disabled="$this->deployAfterRestore && $this->unresolvedDeploySources->isNotEmpty()">
                            {{ __('Start migration') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        </flux:modal>

        {{-- Free up space confirmation modal --}}
        <flux:modal name="free-space-confirm" wire:model="showFreeSpaceModal" @close="closeFreeSpaceModal" class="max-w-lg">
            <div class="space-y-6">
                @if ($this->forceDeletingRestoreId !== null)
                    {{-- Force delete confirmation for legacy null-flag blocks --}}
                    <div>
                        <flux:heading size="lg">{{ __('Force remove this restore tree?') }}</flux:heading>
                        <flux:subheading class="text-red-600 dark:text-red-400">
                            {{ __('Deployment tracking predates this migration — confirm the stack no longer uses this tree.') }}
                        </flux:subheading>
                        <flux:text size="sm" class="mt-2 text-zinc-600 dark:text-zinc-400">
                            {{ __('This restore was created before the deployment tracking system could determine whether the deployed stack binds the restore tree. Only force-delete if you have verified the stack no longer uses this data.') }}
                        </flux:text>
                    </div>
                @else
                    {{-- Normal delete confirmation --}}
                    <div>
                        <flux:heading size="lg">{{ __('Remove this restore tree?') }}</flux:heading>
                        <flux:subheading>
                            {{ __('This permanently deletes the restored data on the target host. The restore record is kept for history.') }}
                        </flux:subheading>
                    </div>
                @endif

                @if ($this->deletingRestoreId !== null || $this->forceDeletingRestoreId !== null)
                    <flux:text size="sm" class="font-mono break-all">
                        {{ $this->completedRestoresOnTarget->firstWhere('id', $this->deletingRestoreId ?? $this->forceDeletingRestoreId)?->target_path ?? '—' }}
                    </flux:text>
                @endif

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:button variant="filled" wire:click="closeFreeSpaceModal">{{ __('Cancel') }}</flux:button>
                    @if ($this->deletingRestoreId !== null)
                        <flux:button variant="danger" wire:click="deleteRestoreTree({{ $this->deletingRestoreId }})" data-test="confirm-free-space-delete">
                            {{ __('Delete') }}
                        </flux:button>
                    @endif
                    @if ($this->forceDeletingRestoreId !== null)
                        <flux:button variant="danger" wire:click="forceDeleteRestoreTree({{ $this->forceDeletingRestoreId }})" data-test="confirm-free-space-force-delete">
                            {{ __('Force delete') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        </flux:modal>

        {{-- Cancel migration confirmation modal --}}
        <flux:modal name="cancel-migration" wire:model="showCancelModal" @close="closeCancelModal" class="max-w-md">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Cancel migration?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Canceling stops the migration, keeps the record, and removes any partial copied data. A canceled migration can be re-run.') }}
                    </flux:subheading>
                </div>

                @if ($this->cancelingRestore)
                    <div class="space-y-3 text-sm">
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Migration') }}: </span>
                            <span>#{{ $this->cancelingRestore->id }}</span>
                        </div>
                    </div>
                @endif

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    @if ($this->cancelingRestore)
                        <flux:button variant="danger" wire:click="cancelMigration({{ $this->cancelingRestore->id }})" loading="cancelMigration" data-test="confirm-cancel-migration">
                            {{ __('Cancel migration') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        </flux:modal>

        {{-- Reset retained database confirmation modal --}}
        <flux:modal name="reset-retained-database" wire:model="showResetRetainedDatabaseModal" @close="closeResetRetainedDatabaseModal" class="max-w-lg">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Reset retained database?') }}</flux:heading>
                    <flux:subheading class="text-red-600 dark:text-red-400">
                        {{ __('This removes the retained database volume(s). Removal destroys whatever the volume holds.') }}
                    </flux:subheading>
                </div>

                @if (!empty($this->resetVolumeNames))
                    <div class="space-y-2">
                        <flux:text size="sm" class="font-medium">{{ __('Database volumes to be removed:') }}</flux:text>
                        <ul class="list-disc pl-5 text-sm">
                            @foreach ($this->resetVolumeNames as $volumeName)
                                <li class="font-mono break-all">{{ $volumeName }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <flux:text size="sm" class="text-zinc-600 dark:text-zinc-400">
                    {{ __('Warning: removal destroys whatever the volume holds.') }}
                </flux:text>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:button variant="filled" wire:click="closeResetRetainedDatabaseModal">{{ __('Cancel') }}</flux:button>
                    @if ($this->resettingRestoreId !== null)
                        <flux:button variant="danger" wire:click="resetRetainedDatabase({{ $this->resettingRestoreId }})" data-test="confirm-reset-retained-database">
                            {{ __('Reset retained database') }}
                        </flux:button>
                    @endif
                </div>
            </div>
        </flux:modal>
    </div>
</section>
