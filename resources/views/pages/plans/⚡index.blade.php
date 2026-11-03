<?php

use App\Enums\BackupStatus;
use App\Enums\Policy;
use App\Models\Backup;
use App\Models\Classification;
use App\Models\Server;
use App\Services\PlanFinalization;
use App\Support\ByteSize;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Backup Plans')] class extends Component {
    /**
     * Dismiss the sticky in-flight bar.
     *
     * The bar will reappear automatically when a new in-flight backup starts
     * (the flag is reset in inFlightBackups when the collection is empty).
     */
    public function dismissInFlightBar(): void
    {
        $this->inFlightBarDismissed = true;
    }

    /**
     * Cancel the latest in-flight backup run (with confirmation from the UI).
     */
    public function cancelInFlightRun(): void
    {
        $backup = $this->inFlightBackups->first();

        if (!$backup instanceof \App\Models\Backup) {
            return;
        }

        $this->authorize('delete', $backup);

        app(\App\Services\Backup\BackupRunCanceler::class)->cancel($backup);

        $this->inFlightBarDismissed = false;
    }

    /**
     * Whether the sticky in-flight bar has been dismissed by the user.
     * Reset to false when a new in-flight backup appears.
     */
    public bool $inFlightBarDismissed = false;

    /**
     * The authenticated user's servers, each with its LATEST backup plan
     * plus the plan's items and their storage items with applications.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'backupPlans' => fn($q) => $q->latest('id')->limit(1),
                'backupPlans.items',
                'backupPlans.items.classification',
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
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

    /**
     * Latest backup per server in a single query — avoids N+1 per-row queries.
     *
     * @return Collection<int, Backup> keyed by server_id
     */
    #[Computed]
    public function latestBackupsByServer(): Collection
    {
        return Backup::whereIn('server_id', $this->servers->pluck('id'))->orderByRaw('started_at desc nulls last, id desc')->get()->unique('server_id')->keyBy('server_id');
    }

    /**
     * Check if the latest classification for a server is newer than its latest plan.
     *
     * Used to show a staleness banner on the plans page when classifications
     * have changed since the plan was built.
     *
     * @return array<int, bool>
     */
    #[Computed]
    public function hasStalePlan(): array
    {
        $result = [];
        foreach ($this->servers as $server) {
            $plan = $server->backupPlans->first();
            if ($plan === null) {
                $result[$server->id] = false;
                continue;
            }

            $latestClassification = Classification::whereHas('storageItem', function ($q) use ($server) {
                $q->where('server_id', $server->id)->where('is_stale', false);
            })
                ->latest('id')
                ->first();

            if ($latestClassification === null) {
                $result[$server->id] = false;
                continue;
            }

            $result[$server->id] = $latestClassification->created_at->gt($plan->generated_at);
        }

        return $result;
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
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Backup Plans') }}</flux:heading>
            <flux:subheading>{{ __('Per-server latest backup plan manifest with policy breakdown') }}</flux:subheading>
        </div>
    </div>

    {{-- In-flight backup indicator (live polling) --}}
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
            <x-ops.in-flight variant="sticky" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$latest->progress_percent" :bytes-done="$latest->progress_bytes_done" :bytes-total="$latest->progress_total_bytes" :dismiss="'dismissInFlightBar'" :cancel="'cancelInFlightRun'" data-test="in-flight-backup">
                {{ $latest->phase?->label() }} {{ __('refreshing live') }}
            </x-ops.in-flight>
        @endif
    </div>

    @if ($this->servers->isNotEmpty())
        <div class="overflow-x-auto rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20" tabindex="0" role="region" aria-label="{{ __('Plans') }}">
            <flux:table class="min-w-[64rem]">
                <flux:table.columns>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Hostname') }}</flux:table.column>
                    <flux:table.column>{{ __('Plan status') }}</flux:table.column>
                    <flux:table.column>{{ __('Required') }}</flux:table.column>
                    <flux:table.column>{{ __('Review') }}</flux:table.column>
                    <flux:table.column>{{ __('Unknown') }}</flux:table.column>
                    <flux:table.column>{{ __('Schedule') }}</flux:table.column>
                    <flux:table.column>{{ __('Last run') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->servers as $server)
                        @php
                            $plan = $server->backupPlans->first();
                            $latestBackup = $this->latestBackupsByServer[$server->id] ?? null;
                            $hasStale = $this->hasStalePlan[$server->id] ?? false;
                        @endphp

                        <flux:table.row :key="$server->id">
                            <flux:table.cell>
                                <flux:link :href="route('servers.plan', $server)" wire:navigate data-test="plan-link-{{ $server->id }}">
                                    {{ $server->name }}
                                </flux:link>
                            </flux:table.cell>
                            <flux:table.cell>{{ $server->hostname }}</flux:table.cell>

                            <flux:table.cell data-test="plan-status-{{ $server->id }}">
                                @if ($plan === null)
                                    @php
                                        $status = $server->connection_status?->value ?? 'connected';
                                    @endphp
                                    @switch($status)
                                        @case('pending')
                                            <flux:badge color="amber">
                                                {{ __('Not scanned') }}
                                            </flux:badge>
                                        @break

                                        @case('connecting')
                                        @case('discovering')
                                            <flux:badge color="indigo">
                                                {{ __('Scanning…') }}
                                            </flux:badge>
                                        @break

                                        @case('failed')
                                        @case('host_key_mismatch')
                                            <flux:badge color="red">
                                                {{ __('Scan failed') }}
                                            </flux:badge>
                                        @break

                                        @default
                                            <flux:badge color="zinc">
                                                {{ __('No plan') }}
                                            </flux:badge>
                                    @endswitch
                                @else
                                    @php
                                        $blockingItems = app(PlanFinalization::class)->blockingItems($plan);
                                    @endphp
                                    @if ($plan->finalized_at !== null)
                                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent">
                                            {{ __('Finalized') }}
                                        </flux:badge>
                                    @elseif ($blockingItems->isNotEmpty())
                                        <flux:badge color="red">
                                            {{ __('Blocked') }}
                                        </flux:badge>
                                    @else
                                        <flux:badge color="amber">
                                            {{ __('Review pending') }}
                                        </flux:badge>
                                    @endif
                                    @if ($hasStale)
                                        <flux:badge color="amber" class="ml-2" data-test="stale-plan-badge-{{ $server->id }}">
                                            {{ __('Classifications changed') }}
                                        </flux:badge>
                                    @endif
                                @endif
                            </flux:table.cell>

                            <flux:table.cell data-test="plan-required-{{ $server->id }}">
                                @if ($plan !== null)
                                    {{ ByteSize::from($plan->required_size_bytes)->toNullableHuman() }}
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell data-test="plan-review-count-{{ $server->id }}">
                                @if ($plan !== null)
                                    {{ $plan->items->where('policy', Policy::REVIEW)->count() }}
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell data-test="plan-unknown-count-{{ $server->id }}">
                                @if ($plan !== null)
                                    {{ $plan->items->where('policy', Policy::ASK)->count() }}
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell data-test="plan-schedule-{{ $server->id }}">
                                @if ($plan !== null)
                                    @if ($plan->schedule_enabled)
                                        <flux:badge color="teal" class="mr-2">{{ __('On') }}</flux:badge>
                                        <span class="font-mono text-sm">{{ $plan->schedule_cron ?? '0 2 * * *' }}</span>
                                    @else
                                        <flux:badge color="slate">{{ __('Off') }}</flux:badge>
                                    @endif
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell data-test="plan-last-run-{{ $server->id }}">
                                @if ($latestBackup !== null)
                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$latestBackup->status->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                        {{ $latestBackup->status->label() }}
                                    </flux:badge>
                                    @if ($latestBackup->completed_at ?? $latestBackup->started_at)
                                        <span class="ml-2 text-sm text-zinc-600 dark:text-zinc-400">
                                            {{ ($latestBackup->completed_at ?? $latestBackup->started_at)->diffForHumans() }}
                                        </span>
                                    @endif
                                @else
                                    —
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="end" data-test="plan-actions-{{ $server->id }}">
                                <flux:link :href="route('servers.plan', $server)" wire:navigate variant="ghost">
                                    {{ __('View') }}
                                </flux:link>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @else
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

            <flux:heading level="2" class="mt-4">{{ __('No backup plans yet') }}</flux:heading>

            <flux:text class="mt-2 max-w-sm">
                {{ __('Add a server and run a discovery scan to generate backup plans for its storage.') }}
            </flux:text>

            <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                <flux:icon.plus variant="mini" />
                {{ __('Add your first server') }}
            </flux:button>
        </div>
    @endif
</section>
