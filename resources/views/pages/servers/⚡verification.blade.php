<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\ProxmoxGuestType;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationNowJob;
use App\Models\BackupPlan;
use App\Models\DiskLayoutAdvisory;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\AuditLogger;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Verification')] class extends Component {
    public Server $server;

    #[Url(as: 'run', history: true)]
    public ?int $runId = null;

    public bool $verificationPending = false;

    public bool $integrityPending = false;

    public bool $opsBarDismissed = false;

    public ?int $expandedRunId = null;

    public array $openScoreDetails = [];

    public bool $showCancelVerificationModal = false;

    public ?int $cancelingVerificationRunId = null;

    public function toggleRunDetails(int $runId): void
    {
        $this->expandedRunId = $this->expandedRunId === $runId ? null : $runId;
    }

    public function toggleScoreDetail(string $column): void
    {
        if (in_array($column, $this->openScoreDetails, true)) {
            $this->openScoreDetails = array_values(array_diff($this->openScoreDetails, [$column]));
        } else {
            $this->openScoreDetails[] = $column;
        }
    }

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;

        if ($this->runId === null) {
            return;
        }

        $run = VerificationRun::query()->whereKey($this->runId)->where('server_id', $server->id)->first();

        if (!$run instanceof VerificationRun) {
            $this->runId = null;
        }
    }

    /**
     * Get the in-flight RESTORE_TEST run for this server, if any.
     */
    #[Computed]
    public function inFlightVerificationRun(): ?VerificationRun
    {
        return $this->server
            ->verificationRuns()
            ->where('kind', VerificationRunKind::RESTORE_TEST)
            ->whereIn('status', [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING])
            ->first();
    }

    /**
     * Check if there's an in-flight RESTORE_TEST run for this server.
     */
    #[Computed]
    public function hasInFlightVerificationRun(): bool
    {
        return $this->inFlightVerificationRun !== null;
    }

    /**
     * Get the in-flight INTEGRITY run for this server, if any.
     */
    #[Computed]
    public function inFlightIntegrityRun(): ?VerificationRun
    {
        return $this->server
            ->verificationRuns()
            ->where('kind', VerificationRunKind::INTEGRITY)
            ->whereIn('status', [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING])
            ->first();
    }

    /**
     * Check if there's an in-flight INTEGRITY run for this server.
     */
    #[Computed]
    public function hasInFlightIntegrityRun(): bool
    {
        return $this->inFlightIntegrityRun !== null;
    }

    /**
     * Check if the sticky in-flight operations bar should be shown.
     */
    #[Computed]
    public function shouldShowOpsBar(): bool
    {
        return ($this->hasInFlightVerificationRun || $this->hasInFlightIntegrityRun) && !$this->opsBarDismissed;
    }

    /**
     * Get the label for the sticky in-flight operations bar.
     */
    #[Computed]
    public function opsBarLabel(): string
    {
        if ($this->hasInFlightVerificationRun && $this->hasInFlightIntegrityRun) {
            return __('2 checks running — latest: Verification run in progress');
        }

        if ($this->hasInFlightVerificationRun) {
            return __('Verification run in progress');
        }

        if ($this->hasInFlightIntegrityRun) {
            return __('Integrity check in progress');
        }

        return '';
    }

    /**
     * Get the badge label for the sticky in-flight operations bar.
     */
    #[Computed]
    public function opsBarBadgeLabel(): ?string
    {
        if ($this->hasInFlightVerificationRun) {
            return $this->inFlightVerificationRun->status->label();
        }

        if ($this->hasInFlightIntegrityRun) {
            return $this->inFlightIntegrityRun->status->label();
        }

        return null;
    }

    /**
     * Get the badge color for the sticky in-flight operations bar.
     */
    #[Computed]
    public function opsBarBadgeColor(): ?string
    {
        if ($this->hasInFlightVerificationRun) {
            return $this->inFlightVerificationRun->status->badgeColor();
        }

        if ($this->hasInFlightIntegrityRun) {
            return $this->inFlightIntegrityRun->status->badgeColor();
        }

        return null;
    }

    /**
     * Trigger an on-demand RESTORE_TEST verification run.
     */
    public function runVerificationNow(AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        if ($this->hasInFlightVerificationRun) {
            Flux::toast(variant: 'info', text: __('A verification run is already in progress.'));

            return;
        }

        RunVerificationNowJob::dispatch($this->server->id);

        $audit->record(AuditAction::VERIFICATION_RUN_NOW, AuditResult::SUCCESS, Server::class, $this->server->id, $this->server->name, ['server_id' => $this->server->id]);

        $this->verificationPending = true;
        Flux::toast(variant: 'success', text: __('Verification run started. This page updates automatically.'));
    }

    /**
     * Trigger an on-demand INTEGRITY verification run.
     */
    public function runIntegrityCheckNow(AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        if ($this->hasInFlightIntegrityRun) {
            Flux::toast(variant: 'info', text: __('An integrity check is already in progress.'));

            return;
        }

        RunVerificationNowJob::dispatch($this->server->id, VerificationRunKind::INTEGRITY);

        $audit->record(AuditAction::VERIFICATION_RUN_NOW, AuditResult::SUCCESS, Server::class, $this->server->id, $this->server->name, ['server_id' => $this->server->id, 'kind' => 'integrity']);

        $this->integrityPending = true;
        Flux::toast(variant: 'success', text: __('Integrity check started. This page updates automatically.'));
    }

    /**
     * The run pending cancellation confirmation, scoped to this server (may be null).
     */
    #[Computed]
    public function cancelingVerificationRun(): ?VerificationRun
    {
        if ($this->cancelingVerificationRunId === null) {
            return null;
        }

        return $this->server->verificationRuns()->whereKey($this->cancelingVerificationRunId)->first();
    }

    /**
     * Open the cancel-run confirmation modal for a verification run.
     */
    public function confirmCancelVerificationRun(int $runId): void
    {
        $this->cancelingVerificationRunId = $runId;
        $this->showCancelVerificationModal = true;
    }

    /**
     * Cancel the run pending confirmation. Only a QUEUED or RUNNING run for this
     * server can be canceled; anything else is rejected without writing.
     */
    public function cancelVerificationRun(AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        // Re-resolve scoped to this server and re-validate the status at submit
        // time — the row may have finished, failed, or never been ours.
        $run = $this->server->verificationRuns()->whereKey($this->cancelingVerificationRunId)->first();

        if (!$run instanceof VerificationRun || !in_array($run->status, [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING], true)) {
            Flux::toast(variant: 'danger', text: __('The run is no longer queued or running'));
            $this->closeCancelVerificationModal();

            return;
        }

        $results = $run->results ?? [];
        $results['canceled_note'] = 'Canceled by operator';

        $run->update([
            'status' => VerificationRunStatus::CANCELED,
            'completed_at' => now(),
            'results' => $results,
        ]);

        $audit->record(AuditAction::VERIFICATION_RUN, AuditResult::FAILURE, VerificationRun::class, $run->id, "Verification run #{$run->id} canceled by operator", ['server_id' => $this->server->id, 'verification_run_id' => $run->id]);

        $this->closeCancelVerificationModal();

        Flux::toast(variant: 'success', text: __('Verification run canceled'));
    }

    /**
     * Close the cancel-run confirmation modal and forget the pending run id.
     */
    public function closeCancelVerificationModal(): void
    {
        $this->showCancelVerificationModal = false;
        $this->cancelingVerificationRunId = null;
    }

    /**
     * Dismiss the in-flight operations sticky bar.
     */
    public function dismissOpsBar(): void
    {
        $this->opsBarDismissed = true;
    }

    /**
     * Clear the pending flag if no run materializes within a bounded window
     * (same stale-window thinking as isScanActive()).
     * Clears each pending flag independently when its own kind shows in-flight.
     */
    public function clearPendingIfStale(): void
    {
        if ($this->verificationPending) {
            if ($this->hasInFlightVerificationRun) {
                // Run has appeared — let the in-flight card take over
                $this->verificationPending = false;

                return;
            }

            // No run has materialized yet — the job creates the run row synchronously
            // in handle(), so by the first poll (5s) it has either started (handled
            // above) or the queue is slow or down. Show the button again so the user
            // can retry; the job-level concurrency guard keeps a re-click safe.
            $this->verificationPending = false;
        }

        if ($this->integrityPending) {
            if ($this->hasInFlightIntegrityRun) {
                $this->integrityPending = false;

                return;
            }

            $this->integrityPending = false;
        }

        // Reset the ops bar dismissal when both in-flight runs have cleared,
        // so the next in-flight run re-shows the bar.
        if (!$this->hasInFlightVerificationRun && !$this->hasInFlightIntegrityRun) {
            $this->opsBarDismissed = false;
        }
    }

    /**
     * Latest RecoveryScore for the server (may be null).
     */
    #[Computed]
    public function score(): ?RecoveryScore
    {
        return $this->server->recoveryScores()->latest('calculated_at')->first();
    }

    /**
     * Failure details for the current score, keyed by component column.
     *
     * @return array<string, list<string>>
     */
    #[Computed]
    public function scoreFailureDetails(): array
    {
        if ($this->score === null) {
            return [];
        }

        return app(RecoveryScoreCalculator::class)->failureDetails($this->server);
    }

    /**
     * Verification runs for the server, newest first.
     *
     * @return Collection<int, VerificationRun>
     */
    #[Computed]
    public function runs(): Collection
    {
        return $this->server
            ->verificationRuns()
            ->with([
                'applications' => fn($query) => $query->orderBy('id'),
                'stacks.applications' => fn($query) => $query->orderBy('id'),
            ])
            ->latest('created_at')
            ->get();
    }

    /**
     * DiskLayoutAdvisories for the server's storage items that have a restore-safety result.
     *
     * @return Collection<int, DiskLayoutAdvisory>
     */
    #[Computed]
    public function advisories(): Collection
    {
        $storageItemIds = $this->server->storageItems()->pluck('id')->toArray();

        if ($storageItemIds === []) {
            return collect();
        }

        return DiskLayoutAdvisory::query()
            ->whereIn('storage_item_id', $storageItemIds)
            ->whereNotNull('last_restore_safety_result_id')
            ->with(['storageItem', 'lastRestoreSafetyResult'])
            ->get();
    }

    /**
     * Latest finalized backup plan for the server (for unknown data line on score card).
     */
    #[Computed]
    public function latestPlan(): ?BackupPlan
    {
        return $this->server->backupPlans()->whereNotNull('finalized_at')->latest('finalized_at')->first();
    }

    /**
     * The server's latest backup plan by id, regardless of state (any state).
     */
    #[Computed]
    public function latestPlanAnyState(): ?BackupPlan
    {
        return $this->server->backupPlans()->latest('id')->first();
    }

    /**
     * Whether the verification score is stale relative to the current plan.
     */
    #[Computed]
    public function planNeedsAttention(): bool
    {
        $plan = $this->latestPlanAnyState;

        if (!$plan instanceof BackupPlan) {
            return false;
        }

        $latestFinalized = $this->latestPlan;

        // Unfinalized or blocked plan.
        if ($plan->finalized_at === null || $plan->blocked_reason !== null) {
            return true;
        }

        // A different (newer) plan than the latest finalized one.
        if (!$latestFinalized instanceof BackupPlan || $plan->id !== $latestFinalized->id) {
            return true;
        }

        // Score predates the latest finalized plan.
        $score = $this->score;

        if ($score instanceof RecoveryScore && $score->calculated_at !== null && $latestFinalized->finalized_at !== null) {
            if ($score->calculated_at->lt($latestFinalized->finalized_at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Latest report for the server.
     */
    #[Computed]
    public function latestReport(): ?Report
    {
        return $this->server->reports()->latest('created_at')->first();
    }

    /**
     * Generate a new report snapshot.
     */
    public function generateReport(AuditLogger $audit, ReportSnapshotBuilder $builder): void
    {
        $this->authorize('update', $this->server);

        $report = $builder->build($this->server);

        $audit->record(AuditAction::REPORT_GENERATED, AuditResult::SUCCESS, Report::class, $report->id, "Report generated at {$report->created_at->toIso8601String()}", ['server_id' => $this->server->id]);

        Flux::toast(variant: 'success', text: __('Report generated.'));

        $this->redirectRoute('servers.report', [$this->server, $report], navigate: true);
    }
};
?>

<section class="w-full">
    <flux:heading level="1" class="mb-2">{{ $server->name }}</flux:heading>
    <flux:subheading>{{ __('Verification') }}</flux:subheading>

    {{-- In-Flight Operations Sticky Bar --}}
    <div wire:poll.5s="clearPendingIfStale" class="contents" @if ($this->shouldShowOpsBar) data-test="in-flight-bar" @endif>
        @if ($this->shouldShowOpsBar)
            <x-ops.in-flight variant="sticky" :label="$this->opsBarLabel" :badgeLabel="$this->opsBarBadgeLabel" :badgeColor="$this->opsBarBadgeColor" :dismiss="'dismissOpsBar'">
                <x-slot:actions>
                    @if ($this->inFlightVerificationRun)
                        <flux:button wire:click="confirmCancelVerificationRun({{ $this->inFlightVerificationRun->id }})" icon="x-circle" size="sm" data-test="cancel-verification-run-bar">
                            {{ __('Cancel') }}
                        </flux:button>
                    @endif
                    @if ($this->inFlightIntegrityRun)
                        <flux:button wire:click="confirmCancelVerificationRun({{ $this->inFlightIntegrityRun->id }})" icon="x-circle" size="sm" data-test="cancel-integrity-run-bar">
                            {{ __('Cancel') }}
                        </flux:button>
                    @endif
                </x-slot:actions>
            </x-ops.in-flight>
        @endif
    </div>

    {{-- Stale plan callout (above score card) --}}
    @if ($this->planNeedsAttention())
        <div class="mt-8">
            <flux:callout variant="warning" icon="exclamation-triangle" data-test="verification-plan-stale">
                <flux:callout.text>
                    {{ __('A newer backup plan exists — this score uses the plan finalized on :date.', ['date' => \App\Support\LocalTime::format($this->latestPlan?->finalized_at ?? $this->latestPlanAnyState?->finalized_at)]) }}
                    @if ($this->latestPlanAnyState?->finalized_at !== null && $this->latestPlanAnyState?->id === $this->latestPlan?->id && $this->score?->calculated_at !== null && $this->latestPlan?->finalized_at !== null && $this->score->calculated_at->lt($this->latestPlan->finalized_at))
                        {{ __('Run verification to refresh the score.') }}
                    @else
                        {{ __('Review and finalize the plan, then run verification to refresh the score.') }}
                    @endif
                </flux:callout.text>
                <flux:link :href="route('plans.index')" wire:navigate data-test="verification-plan-stale-link">
                    {{ __('Go to plans') }}
                </flux:link>
            </flux:callout>
        </div>
    @endif

    {{-- Recovery Score Card --}}
    <div class="mt-8">
        @if ($this->score)
            <x-recovery-score-card :score="$this->score" :plan="$this->latestPlan" :latestReport="$this->latestReport" :server="$this->server" :details="$this->scoreFailureDetails" :open-details="$this->openScoreDetails" />
        @else
            <flux:card class="p-6 text-center" data-test="empty-score">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No Recovery Score available') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('Run a verification to generate a score.') }}</flux:text>
            </flux:card>

            {{-- Report Actions (only when no score) --}}
            <div class="mt-6">
                @if ($this->latestReport)
                    <div class="mb-3">
                        <flux:link :href="route('servers.report', [$server, $this->latestReport])" data-test="latest-report-link">
                            <flux:icon.document-text variant="mini" class="me-1" />
                            {{ __('Latest report: :time', ['time' => $this->latestReport->created_at->diffForHumans()]) }}
                        </flux:link>
                    </div>
                @endif
                <flux:button wire:click="generateReport" loading="generateReport" variant="primary" data-test="generate-report" icon="document-arrow-down">
                    {{ __('Generate report') }}
                </flux:button>
            </div>
        @endif
    </div>

    @php
        $droppedEnvFilesRun = $this->runs->first(fn ($r) => is_array($r->results ?? null) && !empty($r->results['dropped_env_files'] ?? []));
        $droppedEnvFilesEntries = $droppedEnvFilesRun ? ($droppedEnvFilesRun->results['dropped_env_files'] ?? []) : [];
        $skippedVolumesRun = $this->runs->first(fn ($r) => is_array($r->results ?? null) && !empty($r->results['skipped_volumes'] ?? []));
        $skippedVolumesEntries = $skippedVolumesRun ? ($skippedVolumesRun->results['skipped_volumes'] ?? []) : [];
    @endphp
    @if (!empty($droppedEnvFilesEntries))
        <div class="mt-8" data-test="dropped-env-files">
            <flux:heading level="3" class="mb-2">{{ __('Config files not staged') }}</flux:heading>
            <ul class="space-y-1">
                @foreach ($droppedEnvFilesEntries as $entry)
                    <li class="text-sm">
                        {{ $entry['project'] ?? '' }} / {{ $entry['service'] ?? '' }} / {{ $entry['path'] ?? '' }}
                    </li>
                @endforeach
            </ul>
            <flux:text class="mt-2 text-sm text-zinc-500">{{ __('the verification helper container sees only the staged tree; the stack ran without it') }}</flux:text>
        </div>
    @endif

    @if (!empty($skippedVolumesEntries))
        <div class="mt-8" data-test="skipped-orphaned-volumes">
            <flux:heading level="3" class="mb-2">{{ __('Skipped orphaned volumes') }}</flux:heading>
            <ul class="space-y-1">
                @foreach ($skippedVolumesEntries as $entry)
                    <li class="text-sm">
                        {{ $entry['message'] ?? '' }}
                    </li>
                @endforeach
            </ul>
            <flux:text class="mt-2 text-sm text-zinc-500">{{ __('these volumes are not declared in the compose files; the stack ran without them') }}</flux:text>
        </div>
    @endif

    {{-- Run Verification Now Trigger --}}
    <div class="mt-6">
        @if ($this->verificationPending)
            <div wire:poll.5s="clearPendingIfStale" data-test="verification-run-pending">
                <x-ops.in-flight variant="card" label="{{ __('Starting verification…') }}" badgeLabel="{{ __('Queued') }}" badgeColor="zinc" data-test="verification-run-pending-card">
                    {{ __('The verification run has been queued. Waiting for it to start…') }}
                </x-ops.in-flight>
            </div>
        @else
            <flux:button wire:click="runVerificationNow" loading="runVerificationNow" variant="primary" data-test="run-verification-now" icon="play">
                {{ __('Run restore test now') }}
            </flux:button>
        @endif
    </div>

    {{-- Run Integrity Check Now Trigger --}}
    <div class="mt-6">
        @if ($this->integrityPending)
            <div wire:poll.5s="clearPendingIfStale" data-test="integrity-run-pending">
                <x-ops.in-flight variant="card" label="{{ __('Starting integrity check…') }}" badgeLabel="{{ __('Queued') }}" badgeColor="zinc" data-test="integrity-run-pending-card">
                    {{ __('The integrity check has been queued. Waiting for it to start…') }}
                </x-ops.in-flight>
            </div>
        @else
            <flux:button wire:click="runIntegrityCheckNow" loading="runIntegrityCheckNow" variant="primary" data-test="run-integrity-now" icon="play">
                {{ __('Run integrity check now') }}
            </flux:button>
        @endif
    </div>

    {{-- Verification Run History --}}
    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Verification History') }}</flux:heading>

        @if ($this->runs->isNotEmpty())
            <x-table-scroll :label="__('Verification history')">
                <flux:table class="min-w-[48rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Run') }}</flux:table.column>
                        <flux:table.column>{{ __('Kind') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('RTO') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Started') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Completed') }}</flux:table.column>
                        <flux:table.column align="end" sticky class="bg-white dark:bg-midnight-navy">{{ __('Details') }}</flux:table.column>
                    </flux:table.columns>

                    @foreach ($this->runs as $run)
                        <flux:table.rows wire:key="run-{{ $run->id }}">
                            <flux:table.row :key="$run->id" wire:click="toggleRunDetails({{ $run->id }})" :data-test="$this->runId === $run->id ? 'run-highlight-'.$run->id : null" x-init="{{ $this->runId === $run->id ? '$el.scrollIntoView({ behavior: \'smooth\', block: \'nearest\' })' : '' }}" :class="$this->runId === $run->id ? 'ring-2 ring-access-blue dark:ring-access-blue' : ''">
                                <flux:table.cell>
                                    <span class="font-mono text-sm text-zinc-400" data-test="run-id-{{ $run->id }}">#{{ $run->id }}</span>
                                </flux:table.cell>
                                <flux:table.cell>{{ $run->kind->label() }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge :color="$run->status->badgeColor()">{{ $run->status->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @if ($run->rto_seconds !== null)
                                        @php
                                            $minutes = (int) floor($run->rto_seconds / 60);
                                            $seconds = $run->rto_seconds % 60;
                                            $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                        @endphp
                                        {{ $rtoFormatted }}
                                    @else
                                        <span class="text-zinc-400">—</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $run->started_at?->diffForHumans() ?? '—' }}
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $run->completed_at?->diffForHumans() ?? '—' }}
                                </flux:table.cell>
                                <flux:table.cell align="end" sticky class="bg-white dark:bg-midnight-navy">
                                    <div class="flex flex-col items-end gap-1 sm:flex-row sm:items-center sm:justify-end sm:gap-2">
                                        @if (in_array($run->status, [\App\Enums\VerificationRunStatus::QUEUED, \App\Enums\VerificationRunStatus::RUNNING], true))
                                            {{-- `.stop` so the cancel click is the only handler that fires: without it
                                                  the click would also bubble to the row-level wire:click above and
                                                  toggle the row's details open as well. --}}
                                            <x-row-action icon="x-circle" wire:click.stop="confirmCancelVerificationRun({{ $run->id }})" data-test="cancel-verification-run-{{ $run->id }}">
                                                {{ __('Cancel') }}
                                            </x-row-action>
                                        @endif
                                        <x-row-action icon="chevron-down" wire:click.stop="toggleRunDetails({{ $run->id }})" data-test="toggle-run-details-{{ $run->id }}">
                                            {{ __('Details') }}
                                        </x-row-action>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>

                            {{-- Expandable Details Row --}}
                            <tr wire:key="run-details-{{ $run->id }}" wire:show="$wire.expandedRunId === {{ $run->id }}" class="bg-zinc-50 dark:bg-zinc-800/50" {!! $expandedRunId === $run->id ? 'data-test="run-details-' . $run->id . '"' : '' !!}>
                                <td colspan="7" class="px-4 py-4">
                                    <div class="space-y-4 dark:text-zinc-300">
                                        @php
                                            $runResults = is_array($run->results) ? $run->results : [];
                                            $isFailed = $run->status === \App\Enums\VerificationRunStatus::FAILED;
                                            $error = $isFailed && isset($runResults['error']) ? $runResults['error'] : null;
                                            $hasError = is_string($error) && trim($error) !== '';
                                            $failure = $isFailed && isset($runResults['failure']) && is_array($runResults['failure']) ? $runResults['failure'] : null;

                                            $resultLines = [];
                                            if (isset($runResults['health_check'])) {
                                                $resultLines[] = 'health_check: ' . $runResults['health_check'];
                                            }
                                            if (isset($runResults['disk_space'])) {
                                                $diskSpaceValue = is_array($runResults['disk_space']) ? json_encode($runResults['disk_space']) : $runResults['disk_space'];
                                                $resultLines[] = 'disk_space: ' . $diskSpaceValue;
                                            }
                                            if (isset($runResults['restore_safety'])) {
                                                $restoreSafetyValue = is_array($runResults['restore_safety']) ? json_encode($runResults['restore_safety']) : $runResults['restore_safety'];
                                                $resultLines[] = 'restore_safety: ' . $restoreSafetyValue;
                                            }
                                            $resultLines = implode("\n", $resultLines);
                                        @endphp

                                        @if ($isFailed)
                                            @if (is_array($failure) && isset($failure['label']) && is_string($failure['label']) && trim($failure['label']) !== '')
                                                <div data-test="failure-class">
                                                    <flux:badge color="red">{{ $failure['label'] }}</flux:badge>
                                                    <flux:text class="text-sm" data-test="failure-class-hint">{{ $failure['hint'] }}</flux:text>
                                                    @if (!empty($failure['retryable']))
                                                        <flux:badge color="zinc" data-test="failure-retryable">{{ __('Retryable') }}</flux:badge>
                                                    @endif
                                                </div>
                                            @endif
                                            <x-failure-note :text="$hasError ? $error : null" />
                                        @endif

                                        @php
                                            // Split applications into those belonging to stacks and standalone
                                            $stackedApps = $run->applications->whereNotNull('verification_run_stack_id')->groupBy('verification_run_stack_id');
                                            $standaloneApps = $run->applications->whereNull('verification_run_stack_id')->sortBy('id');
                                            $stacks = $run->stacks->keyBy('id')->sortBy('id');
                                        @endphp

                                        @if ($stacks->isNotEmpty() || $standaloneApps->isNotEmpty())
                                            <div class="p-4 rounded-lg bg-white dark:bg-zinc-900 ring-1 ring-zinc-200 dark:ring-zinc-700">
                                                <flux:text class="text-xs uppercase tracking-wide text-zinc-400 mb-2">
                                                    {{ __('Applications') }}</flux:text>
                                                <div class="overflow-x-auto">
                                                    <flux:table class="min-w-full">
                                                        <flux:table.columns>
                                                            <flux:table.column>{{ __('Application') }}</flux:table.column>
                                                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                                                            <flux:table.column>{{ __('Health') }}</flux:table.column>
                                                            <flux:table.column>{{ __('Class') }}</flux:table.column>
                                                            <flux:table.column align="end">{{ __('RTO') }}</flux:table.column>
                                                            <flux:table.column>{{ __('Error') }}</flux:table.column>
                                                        </flux:table.columns>

                                                        @foreach ($stacks as $stack)
                                                            @php
                                                                $stackApps = $stackedApps->get($stack->id, collect());
                                                                $stackMinutes = $stack->rto_seconds !== null ? (int) floor($stack->rto_seconds / 60) : null;
                                                                $stackSeconds = $stack->rto_seconds !== null ? $stack->rto_seconds % 60 : null;
                                                                $stackRtoFormatted = $stackMinutes !== null ? $stackMinutes . 'm' . str_pad($stackSeconds, 2, '0', STR_PAD_LEFT) . 's' : '—';
                                                                $stackFailureClass = $stack->failure_class;
                                                            @endphp
                                                            <flux:table.rows wire:key="stack-tbody-{{ $stack->id }}">
                                                                {{-- Stack summary row --}}
                                                                <flux:table.row wire:key="stack-{{ $stack->id }}" data-test="run-stack-{{ $stack->id }}" class="bg-zinc-50 dark:bg-zinc-800/50 font-medium">
                                                                    <flux:table.cell>{{ $stack->display_name }}</flux:table.cell>
                                                                    <flux:table.cell>
                                                                        <flux:badge :color="$stack->status->badgeColor()">{{ $stack->status->label() }}</flux:badge>
                                                                    </flux:table.cell>
                                                                    <flux:table.cell>{{ $stack->health_check ?? '—' }}</flux:table.cell>
                                                                    <flux:table.cell>
                                                                        @if ($stackFailureClass)
                                                                            <span data-test="stack-failure-class">{{ $stackFailureClass->label() }}</span>
                                                                            <flux:text class="text-sm text-zinc-500 dark:text-zinc-400" data-test="stack-failure-hint">{{ $stackFailureClass->hint() }}</flux:text>
                                                                        @else
                                                                            —
                                                                        @endif
                                                                    </flux:table.cell>
                                                                    <flux:table.cell align="end">{{ $stackRtoFormatted }}</flux:table.cell>
                                                                    <flux:table.cell><x-copyable-text :text="$stack->error" /></flux:table.cell>
                                                                </flux:table.row>
                                                                {{-- Stack's service rows --}}
                                                                @foreach ($stackApps as $child)
                                                                    @php
                                                                        $childMinutes = $child->rto_seconds !== null ? (int) floor($child->rto_seconds / 60) : null;
                                                                        $childSeconds = $child->rto_seconds !== null ? $child->rto_seconds % 60 : null;
                                                                        $childRtoFormatted = $childMinutes !== null ? $childMinutes . 'm' . str_pad($childSeconds, 2, '0', STR_PAD_LEFT) . 's' : '—';
                                                                    @endphp
                                                                    <flux:table.row wire:key="stack-{{ $stack->id }}-child-{{ $child->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                                                        <flux:table.cell>{{ $child->application_name }}
                                                                            @if ($child->application_id !== null)
                                                                                <span class="block font-mono text-xs text-zinc-400" data-test="child-application-id-{{ $child->application_id }}">app #{{ $child->application_id }}</span>
                                                                            @else
                                                                                <span class="block font-mono text-xs text-zinc-400" data-test="child-application-id-missing">—</span>
                                                                            @endif
                                                                        </flux:table.cell>
                                                                        <flux:table.cell>
                                                                            <flux:badge :color="$child->status->badgeColor()">{{ $child->status->label() }}</flux:badge>
                                                                        </flux:table.cell>
                                                                        <flux:table.cell>{{ $child->health_check ?? '—' }}</flux:table.cell>
                                                                        <flux:table.cell><span data-test="child-failure-class">{{ $child->failure_class?->label() ?? '—' }}</span></flux:table.cell>
                                                                        <flux:table.cell align="end">{{ $childRtoFormatted }}</flux:table.cell>
                                                                        <flux:table.cell><x-copyable-text :text="$child->error" /></flux:table.cell>
                                                                    </flux:table.row>
                                                                @endforeach
                                                            </flux:table.rows>
                                                        @endforeach

                                                        {{-- Standalone children --}}
                                                        @if ($standaloneApps->isNotEmpty())
                                                            <flux:table.rows wire:key="standalone-tbody">
                                                                @foreach ($standaloneApps as $child)
                                                                    @php
                                                                        $childMinutes = $child->rto_seconds !== null ? (int) floor($child->rto_seconds / 60) : null;
                                                                        $childSeconds = $child->rto_seconds !== null ? $child->rto_seconds % 60 : null;
                                                                        $childRtoFormatted = $childMinutes !== null ? $childMinutes . 'm' . str_pad($childSeconds, 2, '0', STR_PAD_LEFT) . 's' : '—';
                                                                    @endphp
                                                                    <flux:table.row wire:key="standalone-child-{{ $child->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                                                                        <flux:table.cell>{{ $child->application_name }}
                                                                            @if ($child->application_id !== null)
                                                                                <span class="block font-mono text-xs text-zinc-400" data-test="child-application-id-{{ $child->application_id }}">app #{{ $child->application_id }}</span>
                                                                            @else
                                                                                <span class="block font-mono text-xs text-zinc-400" data-test="child-application-id-missing">—</span>
                                                                            @endif
                                                                        </flux:table.cell>
                                                                        <flux:table.cell>
                                                                            <flux:badge :color="$child->status->badgeColor()">{{ $child->status->label() }}</flux:badge>
                                                                        </flux:table.cell>
                                                                        <flux:table.cell>{{ $child->health_check ?? '—' }}</flux:table.cell>
                                                                        <flux:table.cell><span data-test="child-failure-class">{{ $child->failure_class?->label() ?? '—' }}</span></flux:table.cell>
                                                                        <flux:table.cell align="end">{{ $childRtoFormatted }}</flux:table.cell>
                                                                        <flux:table.cell><x-copyable-text :text="$child->error" /></flux:table.cell>
                                                                    </flux:table.row>
                                                                @endforeach
                                                            </flux:table.rows>
                                                        @endif
                                                    </flux:table>
                                                </div>
                                            </div>
                                        @endif

                                        @if (isset($runResults['health_check']) || isset($runResults['disk_space']) || isset($runResults['restore_safety']))
                                            <div class="p-4 rounded-lg bg-white dark:bg-zinc-900 ring-1 ring-zinc-200 dark:ring-zinc-700">
                                                <flux:text class="text-xs uppercase tracking-wide text-zinc-400 mb-2">
                                                    {{ __('Results') }}</flux:text>
                                                <x-copyable-text :copy-text="$resultLines" max-height="max-h-32">
                                                    @if (isset($runResults['health_check']))
                                                        <div><span class="text-zinc-500">health_check:</span> {{ $runResults['health_check'] }}</div>
                                                    @endif
                                                    @if (isset($runResults['disk_space']))
                                                        <div><span class="text-zinc-500">disk_space:</span> {{ is_array($runResults['disk_space']) ? json_encode($runResults['disk_space']) : $runResults['disk_space'] }}</div>
                                                    @endif
                                                    @if (isset($runResults['restore_safety']))
                                                        <div><span class="text-zinc-500">restore_safety:</span> {{ is_array($runResults['restore_safety']) ? json_encode($runResults['restore_safety']) : $runResults['restore_safety'] }}</div>
                                                    @endif
                                                </x-copyable-text>
                                            </div>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        </flux:table.rows>
                    @endforeach
                </flux:table>
            </x-table-scroll>
        @else
            <flux:card class="p-6 text-center" data-test="empty-runs">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No verification runs recorded') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('Run a verification to see history here.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Restore-Safety Check --}}
    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Restore-Safety Check') }}</flux:heading>

        @if ($this->advisories->isNotEmpty())
            @foreach ($this->advisories as $advisory)
                @php
                    $result = $advisory->lastRestoreSafetyResult;
                    $guestType = $advisory->proxmox_guest_type;
                    $statusColor = $result?->status?->badgeColor() ?? 'zinc';
                    $statusLabel = $result?->status?->label() ?? '—';
                @endphp

                <flux:card class="mb-4 overflow-hidden">
                    <div class="p-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0">
                                <flux:heading level="3">{{ $advisory->storageItem->name }}</flux:heading>
                                <flux:text class="break-all">{{ $advisory->storageItem->mount_path }}</flux:text>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:badge :color="$guestType === ProxmoxGuestType::VM ? 'indigo' : 'violet'">
                                    {{ $guestType === ProxmoxGuestType::VM ? 'VM' : 'LXC' }}
                                </flux:badge>
                                <flux:badge :color="$statusColor">{{ $statusLabel }}</flux:badge>
                            </div>
                        </div>

                        @if ($result)
                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">
                                        {{ __('Run kind') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">{{ $result->kind->label() }}
                                    </flux:heading>
                                </div>
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">
                                        {{ __('Started') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">
                                        {{ $result->started_at?->diffForHumans() ?? '—' }}</flux:heading>
                                </div>
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">
                                        {{ __('Completed') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">
                                        {{ $result->completed_at?->diffForHumans() ?? '—' }}</flux:heading>
                                </div>
                                @if ($result->rto_seconds !== null)
                                    <div>
                                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">
                                            {{ __('RTO') }}</flux:text>
                                        @php
                                            $minutes = (int) floor($result->rto_seconds / 60);
                                            $seconds = $result->rto_seconds % 60;
                                            $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                        @endphp
                                        <flux:heading level="4" class="mt-1">{{ $rtoFormatted }}</flux:heading>
                                    </div>
                                @endif
                            </div>

                            @if ($result->results && is_array($result->results))
                                <div class="mt-4">
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">
                                        {{ __('Details') }}</flux:text>
                                    <pre class="mt-2 max-h-48 overflow-auto rounded-lg bg-zinc-900/10 p-3 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ json_encode($result->results, JSON_PRETTY_PRINT) }}</pre>
                                </div>
                            @endif
                        @endif
                    </div>
                </flux:card>
            @endforeach
        @else
            <flux:card class="p-6 text-center" data-test="empty-advisories">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No restore-safety checks available') }}
                </flux:heading>
                <flux:text class="text-zinc-500">
                    {{ __('Restore-safety checks appear here after running a verified restore on a Proxmox guest with escalated paths.') }}
                </flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Cancel Verification Run Modal --}}
    <flux:modal name="cancel-verification-run" wire:model="showCancelVerificationModal" @close="closeCancelVerificationModal" class="max-w-md">
        <form wire:submit="cancelVerificationRun" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Cancel verification run?') }}</flux:heading>
                <flux:subheading>
                    {{ __('Canceling frees this server for a new verification run immediately. If the run\'s job is still pending on the queue, it will be discarded.') }}
                </flux:subheading>
            </div>

            @if ($this->cancelingVerificationRun)
                <div class="space-y-3 text-sm">
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Run') }}: </span>
                        <span>#{{ $this->cancelingVerificationRun->id }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Kind') }}: </span>
                        <span>{{ $this->cancelingVerificationRun->kind->label() }}</span>
                    </div>
                </div>
            @endif

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" loading="cancelVerificationRun" data-test="confirm-cancel-verification-run">
                    {{ __('Cancel run') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
