<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\Policy;
use App\Exceptions\PlanBlockedException;
use App\Jobs\RunBackupPlanJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\AuditLogger;
use App\Services\Backup\BackupExclusionResolver;
use App\Services\Backup\BackupExclusionSet;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\StaleInFlightBackupReaper;
use App\Services\BackupPlanBuilder;
use App\Services\PathSignatureBuilder;
use App\Services\PlanDiffService;
use App\Services\PlanFinalization;
use App\Services\PlanItemChange;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Support\BackupQueueHealth;
use App\Support\ByteSize;
use App\Support\CronSchedule;
use Flux\Flux;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Backup plan')] class extends Component {
    public Server $server;

    public $expandedPlanDiffs = [];

    public $showRunBackupModal = false;

    public ?BackupPlan $runningBackupPlan = null;

    public ?int $selectedDestinationId = null;

    public bool $inFlightBarDismissed = false;

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;
    }

    /**
     * The resolved backup exclusion set for this server.
     *
     * Loads all stack exclusions and application-level exclusions once per render
     * for fast O(1) lookups in the template.
     */
    #[Computed]
    public function exclusionSet(): BackupExclusionSet
    {
        return app(BackupExclusionResolver::class)->forServer($this->server);
    }

    /**
     * Stale storage items for this server (mounts that no longer exist).
     *
     * Display-only: these are excluded from the built plan by BackupPlanBuilder.
     * Items belonging to archived applications or excluded from backups are filtered out.
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function staleItems(): Collection
    {
        $exclusionSet = $this->exclusionSet;

        return $this->server
            ->storageItems()
            ->with('application')
            ->staleForDisplay()
            ->orderBy('mount_path')
            ->get()
            ->filter(function (StorageItem $item) use ($exclusionSet): bool {
                if ($item->application !== null && $exclusionSet->excludes($item->application)) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    /**
     * Toggle a plan's "What changed since the last run" list between the
     * capped inline view and the full list.
     */
    public function togglePlanDiff(int $planId): void
    {
        $this->expandedPlanDiffs = in_array($planId, $this->expandedPlanDiffs, true) ? array_values(array_diff($this->expandedPlanDiffs, [$planId])) : [...$this->expandedPlanDiffs, $planId];
    }

    /**
     * Dismiss the sticky in-flight bar.
     */
    public function dismissInFlightBar(): void
    {
        $this->inFlightBarDismissed = true;
    }

    /**
     * The server's latest backup plan with all necessary relationships loaded.
     */
    #[Computed]
    public function plan(): ?BackupPlan
    {
        return $this->server
            ->backupPlans()
            ->with(['items.classification', 'items.storageItem.application', 'previousPlan.items.storageItem.application', 'server.preferredBackupDestination'])
            ->latest('id')
            ->first();
    }

    #[Computed]
    public function userDestinations(): Collection
    {
        return BackupDestination::query()->where('user_id', Auth::id())->orderBy('name')->get();
    }

    /**
     * All in-flight backups (QUEUED or RUNNING) for the authenticated user's servers.
     *
     * Mirrors the tenancy scoping from recentRestores in resources/views/pages/restores/⚡create.blade.php
     * (user-visible data rides plan.server.user_id).
     *
     * Resets the dismiss flag when no in-flight backups exist, so the bar
     * reappears automatically when a new backup starts.
     *
     * @return Collection<int, Backup>
     */
    #[Computed]
    public function inFlightBackups(): Collection
    {
        $backups = Backup::whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
            ->whereHas('plan.server', fn($q) => $q->where('user_id', Auth::id()))
            ->with('plan.server', 'repository.destination')
            ->orderByRaw("case when status = 'running' then 0 else 1 end")
            ->orderByRaw('started_at desc nulls last')
            ->orderByDesc('id')
            ->get();

        // Reset dismiss flag when no in-flight backups exist, so the bar
        // reappears automatically when a new backup starts.
        if ($backups->isEmpty()) {
            $this->inFlightBarDismissed = false;
        }

        return $backups;
    }

    #[Computed]
    public function hostFact(): ?HostFact
    {
        return $this->server->hostFacts()->latest('probed_at')->first();
    }

    /**
     * Get the plan diff for the current plan.
     *
     * @return Collection<int, PlanItemChange>
     */
    #[Computed]
    public function planDiff(): Collection
    {
        $plan = $this->plan;
        if ($plan === null || $plan->previousPlan === null) {
            return new Collection();
        }

        return app(PlanDiffService::class)->diff($plan, $plan->previousPlan);
    }

    /**
     * Get the UNKNOWN pile trend for the current plan.
     *
     * @return Collection<int, array{plan_id: int, generated_at: ?Carbon, unknown_item_count: int, unknown_size_bytes: int}>
     */
    #[Computed]
    public function unknownTrend(): Collection
    {
        $plan = $this->plan;
        if ($plan === null) {
            return new Collection();
        }

        return app(PlanDiffService::class)->unknownPileOverTime($plan);
    }

    #[Computed]
    public function latestBackup(): ?Backup
    {
        $plan = $this->plan;
        if ($plan === null) {
            return null;
        }

        return $plan->backups()->orderByRaw('started_at desc nulls last, id desc')->first();
    }

    #[Computed]
    public function skippedDbDumps(): Collection
    {
        $latestBackup = $this->latestBackup;

        if (!$latestBackup || !$latestBackup->manifest) {
            return collect();
        }

        $dbDumps = $latestBackup->manifest['db_dumps'] ?? [];

        if (!is_array($dbDumps)) {
            return collect();
        }

        return collect(array_filter($dbDumps, fn($dump) => is_array($dump) && isset($dump['status']) && $dump['status'] === 'skipped'));
    }

    /**
     * The latest run's failure summary, or null when the latest run is not FAILED.
     *
     * @return array{error: string, failed_at: ?Carbon}|null
     */
    #[Computed]
    public function lastRunFailure(): ?array
    {
        $latestBackup = $this->latestBackup;

        if (!$latestBackup || $latestBackup->status !== BackupStatus::FAILED) {
            return null;
        }

        $error = $latestBackup->manifest['error'] ?? null;

        return [
            'error' => is_string($error) && trim($error) !== '' ? $error : 'No error details were recorded for this run.',
            'failed_at' => $latestBackup->completed_at,
        ];
    }

    /**
     * Spec-verbatim reason fragment for a shared mount (GF-17c):
     * 'shared mount … host-managed; skipped from this consumer — back up at
     * the host' as emitted by the builder. Matched case-sensitively as
     * emitted by the builder.
     */
    private function isSharedMount(string $reason): bool
    {
        return str_contains($reason, 'shared mount');
    }

    /**
     * Spec-verbatim reason fragment for a path nested under an included
     * ancestor (BackupPlanBuilder nesting dedupe): ' covered by parent <path>'.
     */
    private function isCoveredByParent(string $reason): bool
    {
        return str_contains($reason, 'covered by parent');
    }

    /**
     * Spec-verbatim reason fragment for a manually skipped item:
     * 'skipped by you' as emitted by the builder.
     */
    private function isManualSkip(string $reason): bool
    {
        return str_contains($reason, 'skipped by you');
    }

    /**
     * Spec-verbatim reason fragment for a stack backup exclusion:
     * 'excluded from backups (stack <project>)' as emitted by the builder.
     */
    private function isStackExclusion(string $reason): bool
    {
        return str_contains($reason, 'excluded from backups (stack ');
    }

    /**
     * Spec-verbatim reason fragment for a standalone application backup exclusion:
     * 'excluded from backups (application <display name>)' as emitted by the builder.
     */
    private function isApplicationExclusion(string $reason): bool
    {
        return str_contains($reason, 'excluded from backups (application ');
    }

    /**
     * Check if an item is excluded by stack or application backup exclusion.
     * These items have Policy::SKIP but should render as "Excluded" (slate badge)
     * instead of "Skip" (zinc badge).
     */
    private function isExclusionSkip(string $reason): bool
    {
        return $this->isStackExclusion($reason) || $this->isApplicationExclusion($reason);
    }

    public function finalize(int $planId, AuditLogger $audit, RecoveryScoreCalculator $calculator): void
    {
        $plan = BackupPlan::findOrFail($planId);
        $this->authorize('update', $plan);

        try {
            app(PlanFinalization::class)->finalize($plan);

            $calculator->calculate($this->server);

            $audit->record(AuditAction::PLAN_FINALIZE, AuditResult::SUCCESS, BackupPlan::class, $plan->id, $plan->server->name, ['server_id' => $plan->server_id]);

            $this->dispatch('toast', text: 'Plan finalized', variant: 'success');
            Flux::modal('finalize-plan')->close();
        } catch (PlanBlockedException $e) {
            $audit->record(AuditAction::PLAN_FINALIZE, AuditResult::FAILURE, BackupPlan::class, $plan->id, $plan->server->name, ['server_id' => $plan->server_id, 'error' => $e->getMessage()]);
            $this->dispatch('toast', text: $e->getMessage(), variant: 'error');
        } catch (LogicException) {
            $audit->record(AuditAction::PLAN_FINALIZE, AuditResult::FAILURE, BackupPlan::class, $plan->id, $plan->server->name, ['server_id' => $plan->server_id, 'error' => 'Plan was already finalized']);
            $this->dispatch('toast', text: 'Plan was already finalized', variant: 'warning');
        }

        unset($this->plan);
    }

    public function openRunBackupModal(BackupPlan $plan): void
    {
        $this->authorize('update', $plan);

        // Check if plan is finalized
        if ($plan->finalized_at === null || $plan->blocked_reason !== null) {
            $blockingItems = app(PlanFinalization::class)->blockingItems($plan);
            $this->dispatch('toast', text: 'Cannot run backup: plan is not finalized. ' . ($plan->blocked_reason ?? 'Blocked by UNKNOWN items.'), variant: 'error');

            return;
        }

        // Check if user has any destinations
        if ($this->userDestinations->isEmpty()) {
            $this->dispatch('toast', text: 'No backup destinations configured. Please add a destination first.', variant: 'error');

            return;
        }

        $this->runningBackupPlan = $plan;
        $this->selectedDestinationId = null;
        $this->showRunBackupModal = true;
    }

    public function runBackupNow(BackupQueueHealth $queueHealth, StaleInFlightBackupReaper $reaper, BackupRepositoryProvisioner $provisioner): void
    {
        $this->authorize('update', $this->runningBackupPlan);

        if (!$this->selectedDestinationId) {
            $this->dispatch('toast', text: 'Please select a destination', variant: 'error');

            return;
        }

        $plan = $this->runningBackupPlan;
        $destination = BackupDestination::findOrFail($this->selectedDestinationId);

        // Verify destination belongs to user
        if ($destination->user_id !== Auth::id()) {
            $this->dispatch('toast', text: 'Invalid destination', variant: 'error');

            return;
        }

        // D6: reap stale in-flight rows BEFORE the guard below. A stranded
        // QUEUED row (lost job) or a dead RUNNING row would otherwise refuse
        // this very dispatch, and the runner's own reaper never gets the chance
        // to clear it — the refusal happens out here, before BackupRunner::run().
        $repository = $provisioner->forServerAndDestination($plan->server, $destination);

        $reaped = $reaper->reap($plan->server, $repository);

        if ($reaped > 0) {
            $this->dispatch('toast', text: $reaped === 1 ? '1 stale queued or running backup was marked failed' : "{$reaped} stale queued or running backups were marked failed", variant: 'warning');
        }

        // Refuse BEFORE the row is created. A dispatch against an unreachable
        // redis dies after the QUEUED row exists, and the one-in-flight guard
        // above then counts that stranded row forever (GF-25f).
        if (!$queueHealth->online()) {
            $this->dispatch('toast', text: 'backup queue is not running — start Horizon', variant: 'error');

            return;
        }

        // DB::transaction opens a real transaction at level 0 (production) and
        // issues its own savepoints when nested inside an outer or harness
        // transaction, so the unique-violation catch is safe at any transaction
        // level.
        try {
            $backup = DB::transaction(function () use ($plan, $repository): Backup {
                return Backup::createQueuedRow($plan->server, $plan, $repository, BackupTrigger::MANUAL, Auth::id());
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->dispatch('toast', text: __('A backup is already queued or running for this server and destination'), variant: 'error');

            return;
        }

        // Dispatch the backup job, handing off the QUEUED row's identity
        RunBackupPlanJob::dispatch($plan->id, $destination->id, $backup->id);

        $this->dispatch('toast', text: __('Backup queued'), variant: 'success');
        $this->showRunBackupModal = false;
        $this->runningBackupPlan = null;
        $this->selectedDestinationId = null;
    }

    public function closeRunBackupModal(): void
    {
        $this->showRunBackupModal = false;
        $this->runningBackupPlan = null;
        $this->selectedDestinationId = null;
    }

    /**
     * Check if a backup is queued or running for the given plan and destination.
     */
    public function isBackupRunning(BackupPlan $plan, BackupDestination $destination): bool
    {
        $repository = BackupRepository::where('server_id', $plan->server_id)->where('backup_destination_id', $destination->id)->first();

        if ($repository === null) {
            return false;
        }

        return Backup::where('server_id', $plan->server_id)
            ->where('repository_id', $repository->id)
            ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
            ->exists();
    }

    /**
     * Check if the latest classification for this server is newer than its latest plan.
     */
    #[Computed]
    public function hasStalePlan(): bool
    {
        $plan = $this->plan;
        if ($plan === null) {
            return false;
        }

        $latestClassification = Classification::whereHas('storageItem', function ($q) {
            $q->where('server_id', $this->server->id)->where('is_stale', false);
        })
            ->latest('id')
            ->first();

        if ($latestClassification === null) {
            return false;
        }

        return $latestClassification->created_at->gt($plan->generated_at);
    }

    /**
     * Rebuild the backup plan for this server.
     */
    public function rebuildPlan(): void
    {
        $this->authorize('update', $this->server);

        app(BackupPlanBuilder::class)->build($this->server);

        unset($this->plan);

        $this->dispatch('toast', text: 'Backup plan rebuilt', variant: 'success');
    }

    /**
     * Toggle the persisted per-item skip override for a plan item.
     */
    public function togglePlanItemSkip(int $planItemId): void
    {
        $this->authorize('update', $this->server);

        $planItem = BackupPlanItem::whereKey($planItemId)->whereHas('plan', fn($q) => $q->where('server_id', $this->server->id))->firstOrFail();

        $storageItem = $planItem->storageItem;
        $wasSkipped = (bool) $storageItem->plan_skip;

        $storageItem->update(['plan_skip' => !$wasSkipped]);

        app(BackupPlanBuilder::class)->build($this->server);

        unset($this->plan);

        if (!$wasSkipped) {
            $this->dispatch('toast', text: 'Skipped this path — it will not be backed up. Unskip to restore.', variant: 'success');
        } else {
            $this->dispatch('toast', text: 'Unskipped — the plan policy is restored.', variant: 'success');
        }
    }

    /**
     * Update a schedule field on the backup plan.
     */
    public function updatePlanSchedule(int $planId, string $field, mixed $value): void
    {
        // $field is client-controlled (Livewire action parameter) — whitelist it so a
        // crafted call cannot mass-assign finalized_at/blocked_reason/server_id and
        // bypass plan-finalization blocking (backup-model §1).
        if (!in_array($field, ['schedule_enabled', 'schedule_cron', 'schedule_timezone'], true)) {
            return;
        }

        $plan = BackupPlan::findOrFail($planId);
        $this->authorize('update', $plan);

        // Schedule-enable gate: refuse enabling schedule when server has no resolvable preferred destination
        if ($field === 'schedule_enabled' && $value === true) {
            $user = Auth::user();
            if (!$plan->server->resolvablePreferredDestination($user)) {
                $this->dispatch('toast', text: __('Cannot enable schedule: no preferred destination configured for this server.'), variant: 'error');

                return;
            }
        }

        // Validate cron expression if updating schedule_cron
        if ($field === 'schedule_cron' && $value !== '' && !CronSchedule::isValid($value)) {
            $this->addError('plan.schedule_cron', __('Invalid cron expression'));

            return;
        }

        // Validate timezone if updating schedule_timezone (empty string = inherit app timezone)
        if ($field === 'schedule_timezone' && $value !== '' && !(\is_string($value) && CronSchedule::isValidTimezone($value))) {
            $this->addError('plan.schedule_timezone', __('Use an IANA timezone, e.g. Asia/Jerusalem or UTC'));

            return;
        }

        // An empty schedule_timezone means "inherit config('app.timezone')" — persist null,
        // not an empty string, so the three consumers agree on the sentinel.
        if ($field === 'schedule_timezone' && $value === '') {
            $value = null;
        }

        $plan->update([$field => $value]);

        // Clear error if validation passed
        $this->resetErrorBag('plan.schedule_cron');

        unset($this->plan);
    }
};
?>

@php
    // Badge color map — maps enum badgeColor() returns to brand token classes
    // recovery-teal (verified/settled), access-blue (interactive) — Storvanta brand tokens
    $badgeColorMap = [
        'teal' => 'text-recovery-teal',
        'blue' => 'text-access-blue',
        'red' => 'text-red-600 dark:text-red-400',
        'amber' => 'text-amber-600 dark:text-amber-400',
        'zinc' => 'text-zinc-600 dark:text-zinc-400',
        'slate' => 'text-slate-600 dark:text-slate-400',
        'gray' => 'text-gray-600 dark:text-gray-400',
        'indigo' => 'text-indigo-600 dark:text-indigo-400',
    ];
@endphp

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Backup plan') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex items-center gap-3 mb-6">
        <flux:heading level="1">{{ __('Backup plan') }}</flux:heading>
        @if ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === \App\Enums\ProxmoxGuestType::VM)
            <flux:badge color="indigo">{{ __('Proxmox VM') }}</flux:badge>
        @elseif ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === \App\Enums\ProxmoxGuestType::LXC)
            <flux:badge color="indigo">{{ __('Proxmox LXC') }}</flux:badge>
        @endif
    </div>

    {{-- In-flight backup indicator (live polling) --}}
    @if ($this->inFlightBackups->isNotEmpty())
        <div wire:poll.3s class="contents">
            @if ($this->inFlightBackups->isNotEmpty() && !$this->inFlightBarDismissed)
                @php
                    $latest = $this->inFlightBackups->first();
                    $count = $this->inFlightBackups->count();
                    $label =
                        $count === 1
                            ? __('1 backup running for :server → :destination', [
                                'server' => $latest->plan->server->name,
                                'destination' => $latest->repository?->destination?->name ?? '—',
                            ])
                            : __(':count backups running — latest: :server → :destination', [
                                'count' => $count,
                                'server' => $latest->plan->server->name,
                                'destination' => $latest->repository?->destination?->name ?? '—',
                            ]);
                    $badgeLabel = $latest->status->label();
                    $badgeColor = $latest->status->badgeColor();
                @endphp
                <x-ops.in-flight variant="sticky" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$latest->progress_percent" :bytes-done="$latest->progress_bytes_done" :bytes-total="$latest->progress_total_bytes" :dismiss="'dismissInFlightBar'" data-test="in-flight-backup">
                    {{ $latest->phase?->label() }} {{ __('refreshing live') }}
                </x-ops.in-flight>
            @endif
        </div>
    @endif

    @php
        $plan = $this->plan;
    @endphp

    @if ($plan === null)
        @php
            $status = $server->connection_status?->value ?? 'connected';
        @endphp

        @switch($status)
            @case('pending')
                <flux:callout variant="info" icon="information-circle" data-test="no-plan-pending">
                    {{ __('Not scanned yet.') }}
                    <div class="mt-2">
                        <flux:link :href="route('servers.show', $server)" wire:navigate>
                            {{ __('Run a discovery scan') }}
                        </flux:link>
                    </div>
                </flux:callout>
            @break

            @case('connecting')
            @case('discovering')
                <flux:callout variant="info" icon="information-circle" data-test="no-plan-scanning">
                    {{ __('Scan in progress — a backup plan appears when it completes.') }}
                </flux:callout>
            @break

            @case('failed')
            @case('host_key_mismatch')
                <flux:callout variant="danger" icon="exclamation-triangle" data-test="no-plan-failed">
                    <flux:callout.heading>{{ __('Scan failed') }}</flux:callout.heading>
                    <flux:callout.text class="mb-3">
                        {{ $server->last_scan_error ?? __('The scan could not complete.') }}
                    </flux:callout.text>
                    <flux:link :href="route('servers.show', $server)" wire:navigate>
                        {{ __('Re-scan this server') }}
                    </flux:link>
                </flux:callout>
            @break

            @default
                <flux:callout variant="info" icon="information-circle" data-test="no-plan-connected">
                    {{ __('No classified storage to plan for — nothing to back up yet.') }}
                </flux:callout>
        @endswitch
    @else
        @php
            $blockingItems = app(PlanFinalization::class)->blockingItems($plan);
            $reviewItems = $plan->items->where('policy', Policy::REVIEW);
            $diff = $this->planDiff();
            $unknownTrend = $this->unknownTrend();
            $skippedDbDumps = $this->skippedDbDumps();
            $lastRunFailure = $this->lastRunFailure();
        @endphp

        {{-- Staleness banner: classifications changed since plan was built --}}
        @if ($this->hasStalePlan)
            <flux:callout variant="warning" class="w-full mb-4" data-test="stale-plan-banner">
                <div class="flex items-center justify-between gap-4 flex-wrap">
                    <div class="flex items-center gap-2">
                        <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 text-amber-500" />
                        <div>
                            <p class="font-medium">
                                {{ __('Classifications changed since this plan was built') }}
                            </p>
                        </div>
                    </div>
                    <flux:button size="sm" variant="primary" wire:click="rebuildPlan" data-test="rebuild-plan">
                        {{ __('Rebuild plan') }}
                    </flux:button>
                </div>
            </flux:callout>
        @endif

        @php
            $hasResolvableDestination = $plan->server->resolvablePreferredDestination(Auth::user());
        @endphp
        @if ($plan->finalized_at && $plan->schedule_enabled && !$hasResolvableDestination)
            <flux:callout variant="warning" class="w-full mb-4" data-test="blocked-schedule-banner">
                <div class="flex items-start gap-2">
                    <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-amber-500" />
                    <div>
                        <p class="font-medium">
                            {{ __('schedule armed but runs will skip — no preferred destination') }}
                        </p>
                        <div class="mt-1">
                            <flux:link :href="route('servers.show', $plan->server)" wire:navigate>
                                {{ __('Edit server settings') }}
                            </flux:link>
                        </div>
                    </div>
                </div>
            </flux:callout>
        @endif

        @if ($plan->previousPlan !== null)
            <div class="mt-4" data-test="plan-diff">
                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400 mb-2">
                    {{ __('What changed since the last run') }}
                </flux:heading>

                @if ($diff->isNotEmpty())
                    @php
                        // Cap the inline list: a rescan that adds/removes dozens of
                        // paths used to expand into a wall of cards per plan. The
                        // first 5 always show; the rest live behind a per-plan toggle.
                        $planDiffExpanded = in_array($plan->id, $this->expandedPlanDiffs, true);
                        $visibleChanges = $planDiffExpanded ? $diff : $diff->take(5);
                        $hasDiffOverflow = $diff->count() > 5;
                    @endphp
                    <div class="space-y-2">
                        @foreach ($visibleChanges as $change)
                            @php
                                // Get the storage item from either current or previous plan
                                $storageItem = $plan->items->firstWhere('storage_item_id', $change->storageItemId)?->storageItem ?? $plan->previousPlan?->items->firstWhere('storage_item_id', $change->storageItemId)?->storageItem;
                                $appName = $storageItem?->application?->displayName() ?? '—';
                                $mountPath = $storageItem?->mount_path ?? '—';
                                // Get size from the appropriate plan item
                                $sizeBytes = $plan->items->firstWhere('storage_item_id', $change->storageItemId)?->size_bytes ?? ($plan->previousPlan?->items->firstWhere('storage_item_id', $change->storageItemId)?->size_bytes ?? 0);
                                $previousExcludes = $change->previous?->excludes ?? [];
                                $currentExcludes = $change->current?->excludes ?? [];
                                $excludesChanged = $previousExcludes != $currentExcludes;
                                // When the list shrank, keep the dropped entries visible so
                                // the diff explains what is no longer auto-excluded.
                                $removedExcludes = count($previousExcludes) > count($currentExcludes) ? array_values(array_filter($previousExcludes, fn($exclude) => !in_array($exclude, $currentExcludes, true))) : [];
                            @endphp
                            <div class="flex items-center gap-3 p-3 rounded-lg bg-zinc-50 dark:bg-zinc-800/50" data-test="diff-change-{{ $change->storageItemId }}">
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span class="font-mono text-sm text-zinc-700 dark:text-zinc-300">{{ $appName }}</span>
                                        <span class="text-zinc-400">/</span>
                                        <span class="font-mono text-sm text-zinc-700 dark:text-zinc-300 break-all">{{ $mountPath }}</span>
                                    </div>
                                    <div class="flex items-center gap-2 mt-1">
                                        @if ($change->change === 'added')
                                            <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent">
                                                {{ __('Added') }}</flux:badge>
                                            <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$change->current->policy->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                                {{ $change->current->policy->label() }}
                                            </flux:badge>
                                        @elseif ($change->change === 'removed')
                                            <flux:badge color="red" class="text-xs">
                                                {{ __('Removed') }}</flux:badge>
                                            <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$change->previous->policy->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                                {{ $change->previous->policy->label() }}
                                            </flux:badge>
                                        @elseif ($change->change === 'changed')
                                            <flux:badge color="amber" class="text-xs">
                                                {{ __('Changed') }}</flux:badge>
                                            <div class="flex items-center gap-1">
                                                <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$change->previous->policy->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                                    {{ $change->previous->policy->label() }}
                                                </flux:badge>
                                                <flux:icon.arrow-right class="size-4 text-zinc-400" />
                                                <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$change->current->policy->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                                    {{ $change->current->policy->label() }}
                                                </flux:badge>
                                            </div>
                                            @if ($change->previous->reason !== $change->current->reason)
                                                <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 font-mono break-words">
                                                    {{ __('Reason changed:') }}
                                                    {{ $change->previous->reason }} →
                                                    {{ $change->current->reason }}
                                                </div>
                                            @endif
                                            @if ($excludesChanged)
                                                <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 font-mono" data-test="diff-excludes-{{ $change->storageItemId }}">
                                                    {{ __('Excludes changed:') }}
                                                    @foreach ($currentExcludes as $exclude)
                                                        <div class="break-all">{{ $exclude['path'] }}@if (filled($exclude['reason'] ?? null))
                                                                — {{ $exclude['reason'] }}
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                    @foreach ($removedExcludes as $exclude)
                                                        <div class="break-all">{{ __('Removed:') }} {{ $exclude['path'] }}@if (filled($exclude['reason'] ?? null))
                                                                — {{ $exclude['reason'] }}
                                                            @endif
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        @endif
                                    </div>
                                </div>
                                <div class="font-mono text-sm text-zinc-600 dark:text-zinc-400 whitespace-nowrap">
                                    {{ \App\Support\ByteSize::from($sizeBytes)->toNullableHuman() }}
                                </div>
                            </div>
                        @endforeach

                        @if ($hasDiffOverflow)
                            <x-row-action wire:click="togglePlanDiff({{ $plan->id }})" data-test="plan-diff-toggle-{{ $plan->id }}">
                                @if ($planDiffExpanded)
                                    {{ __('Show fewer changes') }}
                                @else
                                    {{ __('Show all :count changes', ['count' => $diff->count()]) }}
                                @endif
                            </x-row-action>
                        @endif
                    </div>
                @else
                    <div class="p-3 rounded-lg bg-zinc-50 dark:bg-zinc-800/50 text-zinc-500 dark:text-zinc-400 text-sm" data-test="plan-diff-no-changes">
                        {{ __('No changes since the last run') }}
                    </div>
                @endif

                {{-- UNKNOWN-pile trend --}}
                @if ($unknownTrend->isNotEmpty())
                    <div class="mt-4" data-test="unknown-trend">
                        <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400 mb-2">
                            {{ __('UNKNOWN paths over recent runs') }}
                        </flux:heading>
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            @foreach ($unknownTrend as $index => $entry)
                                <span class="font-mono text-zinc-700 dark:text-zinc-300">
                                    {{-- blade-formatter-disable --}}
                                    {{ $entry['unknown_item_count'] }} {{ __('paths') }} · {{ \App\Support\ByteSize::from($entry['unknown_size_bytes'])->toNullableHuman() }}
                                    {{-- blade-formatter-enable --}}
                                </span>
                                @if ($index < $unknownTrend->count() - 1)
                                    <flux:icon.arrow-right class="size-4 text-zinc-400" />
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @endif

        <div class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-4">
            <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                    {{ __('Required') }}
                </flux:heading>
                <div class="mt-1 flex items-baseline gap-2">
                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-sm font-medium {{ $badgeColorMap[Policy::REQUIRED->badgeColor()] }} bg-transparent">
                        {{ \App\Support\ByteSize::from($plan->required_size_bytes)->toNullableHuman() }}
                    </flux:badge>
                </div>
                @php
                    $unmeasuredCount = $plan->items->filter(fn($item) => $item->included && $item->storageItem?->size_unresolved_reason !== null)->count();
                @endphp
                @if ($unmeasuredCount > 0)
                    <div class="mt-1 text-zinc-500 dark:text-zinc-400 text-xs" data-test="required-unmeasured">
                        @if ($unmeasuredCount === 1)
                            {{ __('+ 1 unmeasured path') }}
                        @else
                            {{ __('+ :count unmeasured paths', ['count' => $unmeasuredCount]) }}
                        @endif
                    </div>
                @endif
                @php
                    $autoExcludes = $plan->autoExcludes();
                @endphp
                @if ($autoExcludes->isNotEmpty())
                    <div class="mt-1 text-zinc-500 dark:text-zinc-400 text-xs" data-test="auto-excludes">
                        @foreach ($autoExcludes as $autoExclude)
                            <div>{{ $autoExclude['path'] }}@if (filled($autoExclude['reason'] ?? null))
                                    — {{ $autoExclude['reason'] }}
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                    {{ __('Excluded') }}
                </flux:heading>
                <div class="mt-1 flex items-baseline gap-2">
                    @php
                        $excludedShared = 0;
                        $excludedCovered = 0;
                        $excludedRule = 0;
                        $excludedSkipped = 0;
                        $excludedBackups = 0;
                    @endphp
                    @foreach ($plan->items as $item)
                        {{-- Counted into excluded_size_bytes by the builder: a
                         covered-by-parent path is bucketed EXCLUDE whatever its
                         own policy, and only EXCLUDE-policy items can be shared-
                         mount (after a personal correction) or rule-excluded. --}}
                        @if ($this->isCoveredByParent($item->reason) || $item->policy === Policy::EXCLUDE || $item->policy === Policy::SKIP)
                            @if ($this->isCoveredByParent($item->reason))
                                @php $excludedCovered += $item->size_bytes; @endphp
                            @elseif ($this->isSharedMount($item->reason))
                                @php $excludedShared += $item->size_bytes; @endphp
                            @elseif ($this->isExclusionSkip($item->reason))
                                @php $excludedBackups += $item->size_bytes; @endphp
                            @elseif ($this->isManualSkip($item->reason))
                                @php $excludedSkipped += $item->size_bytes; @endphp
                            @else
                                @php $excludedRule += $item->size_bytes; @endphp
                            @endif
                        @endif
                    @endforeach
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-sm font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent">
                            {{ \App\Support\ByteSize::from($plan->excluded_size_bytes)->toNullableHuman() }}
                        </flux:badge>
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent" data-test="excluded-shared" title="{{ __('Shared mounts — host-managed; skipped from this consumer') }}">
                            {{ \App\Support\ByteSize::from($excludedShared)->toNullableHuman() }}
                            {{ __('shared') }}
                        </flux:badge>
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent" data-test="excluded-covered" title="{{ __('Covered by an included parent path') }}">
                            {{ \App\Support\ByteSize::from($excludedCovered)->toNullableHuman() }}
                            {{ __('covered') }}
                        </flux:badge>
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent" data-test="excluded-rule" title="{{ __('Excluded by a classification rule') }}">
                            {{ \App\Support\ByteSize::from($excludedRule)->toNullableHuman() }}
                            {{ __('rule') }}
                        </flux:badge>
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent" data-test="excluded-skipped" title="{{ __('Skipped by you') }}">
                            {{ \App\Support\ByteSize::from($excludedSkipped)->toNullableHuman() }}
                            {{ __('skipped') }}
                        </flux:badge>
                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[Policy::EXCLUDE->badgeColor()] }} bg-transparent" data-test="excluded-backups" title="{{ __('Excluded by backups') }}">
                            {{ \App\Support\ByteSize::from($excludedBackups)->toNullableHuman() }}
                            {{ __('backups') }}
                        </flux:badge>
                    </div>
                </div>
            </div>

            <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                    {{ __('Review') }}
                </flux:heading>
                <div class="mt-1 flex items-baseline gap-2">
                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-sm font-medium {{ $badgeColorMap[Policy::REVIEW->badgeColor()] }} bg-transparent">
                        {{ \App\Support\ByteSize::from($plan->review_size_bytes)->toNullableHuman() }}
                    </flux:badge>
                </div>
            </div>

            <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                    {{ __('Unknown') }}
                </flux:heading>
                <div class="mt-1 flex items-baseline gap-2">
                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-sm font-medium {{ $badgeColorMap[Policy::ASK->badgeColor()] }} bg-transparent" data-test="unknown-total">
                        {{ \App\Support\ByteSize::from($plan->unknown_size_bytes)->toNullableHuman() }}
                    </flux:badge>
                </div>
            </div>
        </div>

        {{-- Schedule Card --}}
        <div class="mt-4 rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50 ring-1 ring-zinc-200 dark:ring-zinc-700">
            <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400 mb-3 flex items-center gap-2">
                <flux:icon.clock variant="mini" class="size-5" />
                {{ __('Schedule') }}
            </flux:heading>

            <div class="space-y-3">
                <flux:field>
                    <flux:label>{{ __('Enabled') }}</flux:label>
                    <div class="flex items-center gap-3">
                        <flux:checkbox :checked="$plan->schedule_enabled" wire:change="$wire.updatePlanSchedule({{ $plan->id }}, 'schedule_enabled', $event.target.checked)" data-test="schedule-enabled-{{ $plan->id }}" />
                        <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                            {{ $plan->schedule_enabled ? __('Scheduled backups are active') : __('Scheduled backups are disabled') }}
                        </flux:text>
                    </div>
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Cron expression') }}</flux:label>
                    <flux:input :value="$plan->schedule_cron" wire:change="$wire.updatePlanSchedule({{ $plan->id }}, 'schedule_cron', $event.target.value)" placeholder="0 2 * * *" class="font-mono text-sm max-w-xs" data-test="schedule-cron-{{ $plan->id }}" />
                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                        {{ __('Standard cron format. Default: daily at 02:00 (0 2 * * *)') }}
                    </flux:text>
                    <flux:error name="plan.schedule_cron" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Timezone') }}</flux:label>
                    <x-timezone-input :value="$plan->schedule_timezone" wire:change="$wire.updatePlanSchedule({{ $plan->id }}, 'schedule_timezone', $event.target.value)" placeholder="{{ config('app.timezone') }}" class="max-w-xs" data-test="schedule-timezone-{{ $plan->id }}" />
                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                        {{ __('Optional. Uses server/app timezone when empty.') }}</flux:text>
                    <flux:error name="plan.schedule_timezone" />
                </flux:field>

                @if ($plan->schedule_timezone !== null && $plan->schedule_timezone !== '' && !\App\Support\CronSchedule::isValidTimezone($plan->schedule_timezone))
                    <flux:callout variant="warning" data-test="schedule-timezone-invalid-{{ $plan->id }}">
                        <div class="flex items-start gap-2">
                            <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-amber-500" />
                            <div>
                                <p class="font-medium">
                                    {{ __('Schedule timezone ":tz" is not recognized — next run can\'t be computed.', ['tz' => $plan->schedule_timezone]) }}
                                </p>
                                <flux:button size="xs" variant="outline" class="mt-2" wire:click="$wire.updatePlanSchedule({{ $plan->id }}, 'schedule_timezone', '')" data-test="schedule-timezone-reset-{{ $plan->id }}">
                                    {{ __('Use app timezone (:tz)', ['tz' => config('app.timezone', 'UTC')]) }}
                                </flux:button>
                            </div>
                        </div>
                    </flux:callout>
                @endif

                <div class="flex items-center gap-3 pt-2 border-t border-zinc-200 dark:border-zinc-700">
                    @php
                        $nextRun = null;
                        if ($plan->schedule_enabled && $plan->schedule_cron) {
                            $nextRun = \App\Support\CronSchedule::nextRun($plan->schedule_cron, $plan->schedule_timezone);
                        }
                    @endphp
                    <flux:text class="text-sm text-zinc-500 dark:text-zinc-400 shrink-0">
                        {{ __('Next run:') }}
                    </flux:text>
                    <span class="font-mono text-sm text-zinc-700 dark:text-zinc-300" data-test="schedule-next-run-{{ $plan->id }}">
                        {{ $nextRun ? $nextRun->diffForHumans() : '—' }}
                    </span>
                    @if (!$plan->schedule_enabled || !$plan->schedule_cron)
                        <flux:badge color="slate" class="text-xs">
                            {{ $plan->schedule_enabled ? __('Invalid or empty cron') : __('Disabled') }}
                        </flux:badge>
                    @endif
                </div>
            </div>
        </div>

        @if ($reviewItems->isNotEmpty())
            <flux:callout variant="warning" class="w-full mt-2" data-test="review-items">
                <div class="flex items-start gap-2">
                    <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-amber-500" />
                    <div>
                        <p class="font-medium">
                            {{ __('This plan includes :count regenerable path(s) flagged for review — they don\'t block finalization because rebuild cost is real:', ['count' => $reviewItems->count()]) }}
                        </p>
                        <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400 break-all">
                            {{ $reviewItems->take(5)->map(fn($item) => $item->mount_path)->join(', ') }}
                            @if ($reviewItems->count() > 5)
                                {{ '… +' . ($reviewItems->count() - 5) . ' more' }}
                            @endif
                        </div>
                    </div>
                </div>
            </flux:callout>
        @endif

        @if ($lastRunFailure !== null)
            <flux:callout variant="danger" class="w-full mt-2" data-test="last-run-failed">
                <div class="flex items-start gap-2">
                    <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-red-500" />
                    <div>
                        <p class="font-medium">
                            {{ __('This plan\'s latest backup run FAILED') }}
                            @if ($lastRunFailure['failed_at'])
                                <span class="font-normal text-xs text-zinc-500 dark:text-zinc-400" data-test="last-run-failed-at">
                                    {{ $lastRunFailure['failed_at']->diffForHumans() }}
                                </span>
                            @endif
                        </p>
                        <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400 whitespace-pre-wrap break-words" data-test="last-run-failed-error">
                            {{ $lastRunFailure['error'] }}
                        </div>
                        <div class="mt-2">
                            <flux:link :href="route('backups.destinations', ['tab' => 'history'])" wire:navigate data-test="last-run-failed-history-link">
                                {{ __('View run history') }}
                            </flux:link>
                        </div>
                    </div>
                </div>
            </flux:callout>
        @endif

        @if ($skippedDbDumps->isNotEmpty())
            <flux:callout variant="danger" class="w-full mt-2" data-test="skipped-db-dumps">
                <div class="flex items-start gap-2">
                    <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-red-500" />
                    <div>
                        <p class="font-medium">
                            {{ __('This plan\'s latest backup skipped :count database dump(s):', ['count' => $skippedDbDumps->count()]) }}
                        </p>
                        <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                            {{ $skippedDbDumps->take(5)->map(fn($dump) => $dump['slug'] ?? 'unknown')->join(', ') }}
                            @if ($skippedDbDumps->count() > 5)
                                {{ '… +' . (count($skippedDbDumps) - 5) . ' more' }}
                            @endif
                        </div>
                        @if ($skippedDbDumps->isNotEmpty())
                            <div class="mt-2 space-y-1">
                                @foreach ($skippedDbDumps->take(3) as $dump)
                                    <div class="flex items-start gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                        <flux:icon.circle class="size-2.5 shrink-0 mt-0.5" />
                                        <div>
                                            <strong>{{ $dump['slug'] ?? 'unknown' }}</strong>:
                                            {{ $dump['reason'] ?? 'No reason provided' }}
                                        </div>
                                    </div>
                                @endforeach
                                @if ($skippedDbDumps->count() > 3)
                                    <div class="text-xs text-zinc-500 dark:text-zinc-400 italic">
                                        {{ __('And ' . (count($skippedDbDumps) - 3) . ' more...') }}
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
            </flux:callout>
        @endif

        <div class="mt-4 flex items-center gap-3 flex-wrap">
            @if ($plan->finalized_at !== null)
                <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent" data-test="finalization-status">
                    {{ __('Finalized') }}
                </flux:badge>

                {{-- Manual Run Backup Button --}}
                @if ($this->userDestinations->isNotEmpty())
                    <flux:button variant="primary" wire:click="openRunBackupModal({{ $plan->id }})" data-test="run-backup-now-{{ $plan->id }}" class="ml-2" icon="play">
                        {{ __('Run backup now') }}
                    </flux:button>
                @endif
            @else
                @if ($blockingItems->isNotEmpty())
                    <flux:badge color="red" data-test="finalization-status">
                        {{ __('Blocked') }}
                    </flux:badge>

                    <flux:callout variant="danger" class="w-full mt-2" data-test="blocking-items">
                        <div class="flex items-start gap-2">
                            <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-red-500" />
                            <div>
                                <p class="font-medium">
                                    {{ __('This plan can\'t be finalized yet — :count UNKNOWN item(s) need classification:', ['count' => $blockingItems->count()]) }}
                                </p>
                                <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400 break-all">
                                    {{ $blockingItems->take(5)->map(fn($item) => $item->mount_path)->join(', ') }}
                                    @if ($blockingItems->count() > 5)
                                        {{ '… +' . ($blockingItems->count() - 5) . ' more' }}
                                    @endif
                                </div>
                            </div>
                        </div>
                    </flux:callout>
                @else
                    <flux:badge color="amber" data-test="finalization-status">
                        {{ __('Review pending') }}
                    </flux:badge>

                    <flux:modal.trigger name="finalize-plan">
                        <flux:button variant="primary" data-test="finalize-plan-{{ $plan->id }}">
                            {{ __('Finalize plan') }}
                        </flux:button>
                    </flux:modal.trigger>
                @endif
            @endif
        </div>

        <x-table-scroll class="mt-6" data-test="items-table" :label="__('Plan items')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                    <flux:table.column>{{ __('Policy') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                    <flux:table.column>{{ __('Reason') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($plan->items as $item)
                        <flux:table.row :key="$item->id">
                            <flux:table.cell>{{ $item->storageItem->application?->displayName() ?? '—' }}
                            </flux:table.cell>
                            <flux:table.cell>
                                <div>{{ $item->mount_path }}</div>
                                @if ($item->classification !== null)
                                    {{-- Provenance: which classification produced this item's policy. --}}
                                    <div class="mt-0.5 font-mono text-xs text-zinc-500 dark:text-zinc-400" data-test="item-classification-{{ $item->id }}">
                                        {{ PathSignatureBuilder::forItem($item->storageItem) }}
                                        <span class="text-zinc-400">·</span>
                                        {{ $item->classification->data_nature->label() }}
                                        <span class="text-zinc-400">/</span>
                                        {{ $item->classification->tier->label() }}
                                    </div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="flex items-center gap-2">
                                    @php
                                        $isExclusionSkip = $this->isExclusionSkip($item->reason);
                                        $badgeLabel = $isExclusionSkip ? Policy::EXCLUDE->label() : $item->policy->label();
                                        $badgeColor = $isExclusionSkip ? $badgeColorMap[Policy::EXCLUDE->badgeColor()] : $badgeColorMap[$item->policy->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400';
                                    @endphp
                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColor }} bg-transparent" data-test="policy-badge-{{ $item->id }}">
                                        {{ $badgeLabel }}
                                    </flux:badge>
                                    @if ($item->policy === Policy::REVIEW)
                                        <flux:icon.arrow-path variant="mini" class="size-4 text-amber-500" data-test="review-row-{{ $item->id }}" />
                                    @endif
                                    @if (in_array($item->policy, [Policy::REQUIRED, Policy::REVIEW, Policy::ASK], true) && !$isExclusionSkip)
                                        <x-row-action wire:click="togglePlanItemSkip({{ $item->id }})" data-test="skip-item-{{ $item->id }}">
                                            {{ __('Skip') }}
                                        </x-row-action>
                                    @endif
                                    @if ($item->storageItem?->plan_skip)
                                        <x-row-action wire:click="togglePlanItemSkip({{ $item->id }})" data-test="unskip-item-{{ $item->id }}">
                                            {{ __('Unskip') }}
                                        </x-row-action>
                                    @endif
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($item->storageItem?->size_unresolved_reason !== null)
                                    —
                                @else
                                    <span class="font-mono text-sm">
                                        {{ \App\Support\ByteSize::from($item->size_bytes)->toNullableHuman() }}
                                    </span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $item->reason }}
                                </span>
                                @if ($this->isSharedMount($item->reason))
                                    <flux:badge color="slate" class="ml-2 align-middle text-xs" data-test="shared-row-{{ $item->id }}">
                                        {{ __('Shared mount') }}
                                    </flux:badge>
                                @elseif ($this->isCoveredByParent($item->reason))
                                    <flux:badge color="zinc" class="ml-2 align-middle text-xs" data-test="covered-row-{{ $item->id }}">
                                        {{ __('Covered by parent') }}
                                    </flux:badge>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach

                    @if ($this->staleItems->isNotEmpty())
                        <flux:table.row data-test="stale-heading" class="bg-zinc-50 dark:bg-zinc-800/50">
                            <flux:table.cell colspan="5" class="px-3 py-2 font-medium">
                                <div class="flex items-center gap-2">
                                    <flux:icon.archive-box-x-mark variant="mini" class="text-zinc-500 dark:text-zinc-400 shrink-0" />
                                    {{ __('Stale') }}
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                        @foreach ($this->staleItems as $staleItem)
                            <flux:table.row data-test="stale-item">
                                <flux:table.cell>{{ $staleItem->application?->displayName() ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    <div>{{ $staleItem->mount_path }}</div>
                                    <div class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">{{ __('mount no longer exists — not part of the plan') }}</div>
                                </flux:table.cell>
                                <flux:table.cell colspan="3"></flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    @endif
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>

        <flux:modal name="finalize-plan" class="max-w-lg">
            <form wire:submit="finalize({{ $plan->id }})" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Finalize this plan?') }}</flux:heading>

                    <flux:subheading>
                        {{ __('This will lock the manifest in for the server') }}
                        <strong>{{ $server->name }}</strong>.
                        {{ __('The plan will be marked as finalized and scheduled backups will use this exact policy set. UNKNOWN items (ASK policy) would block this action — there are currently none.') }}
                    </flux:subheading>

                    @php
                        $hasResolvableDestination = $plan->server->resolvablePreferredDestination(Auth::user());
                    @endphp
                    @if (!$hasResolvableDestination)
                        <flux:callout variant="warning" class="mb-4" data-test="finalize-warning-{{ $plan->id }}">
                            <div class="flex items-start gap-2">
                                <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-amber-500" />
                                <div>
                                    <p class="font-medium">
                                        {{ __('Cannot guarantee backup destination — finalize anyway?') }}
                                    </p>
                                    <div class="mt-1">
                                        <flux:link :href="route('servers.show', $plan->server)" wire:navigate>
                                            {{ __('Edit server settings') }}
                                        </flux:link>
                                    </div>
                                </div>
                            </div>
                        </flux:callout>
                    @endif
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" loading="finalize" data-test="confirm-finalize-plan-{{ $plan->id }}">
                        {{ __('Finalize plan') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    {{-- Run Backup Now Modal --}}
    <flux:modal name="run-backup-now" wire:model="showRunBackupModal" @close="closeRunBackupModal" class="max-w-md">
        <form wire:submit="runBackupNow" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Run backup now?') }}</flux:heading>

                <flux:subheading>
                    {{ __('This will start a manual backup for') }}
                    <strong>{{ $runningBackupPlan?->server?->name ?? '' }}</strong>
                    {{ __('using the selected destination.') }}
                </flux:subheading>
            </div>

            <flux:field>
                <flux:label>{{ __('Destination') }}</flux:label>
                <flux:select wire:model="selectedDestinationId" searchable required>
                    <flux:select.option value="">{{ __('Select a destination') }}</flux:select.option>
                    @foreach ($this->userDestinations as $destination)
                        <flux:select.option :value="$destination->id">
                            {{ $destination->name }} ({{ $destination->driver }})
                        </flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="selectedDestinationId" />
            </flux:field>

            @php
                $running = $runningBackupPlan && $selectedDestinationId ? $this->isBackupRunning($runningBackupPlan, \App\Models\BackupDestination::find($selectedDestinationId)) : false;
            @endphp

            @if ($running)
                <flux:callout variant="danger" class="w-full">
                    <div class="flex items-start gap-2">
                        <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-red-500" />
                        <div>
                            <p class="font-medium">
                                {{ __('A backup is already queued or running for this server and destination') }}</p>
                            <p class="text-sm text-zinc-600 dark:text-zinc-400 mt-1">
                                {{ __('Please wait for the current backup to complete before starting a new one.') }}
                            </p>
                        </div>
                    </div>
                </flux:callout>
            @endif

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" :loading="$this->showRunBackupModal" :disabled="$running" data-test="confirm-run-backup-now">
                    {{ __('Run backup now') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

</section>
