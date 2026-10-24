<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\VerificationRun;
use App\Services\Backup\BackupSavings;
use App\Support\ByteSize;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    /**
     * Total number of servers owned by the authenticated user.
     *
     * @return int
     */
    #[Computed]
    public function serverCount(): int
    {
        return Server::where('user_id', Auth::id())->count();
    }

    /**
     * The most recent backup run for the authenticated user's servers, scoped to the tenant.
     *
     * @return Backup|null
     */
    #[Computed]
    public function lastBackup(): ?Backup
    {
        return Backup::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->latest('started_at')
            ->first();
    }

    /**
     * Status and relative time of the most recent backup run.
     *
     * @return string
     */
    public function lastBackupStatus(): string
    {
        if (!$this->lastBackup) {
            return __('never');
        }

        $status = $this->lastBackup->status?->label() ?? 'unknown';

        if ($this->lastBackup->started_at) {
            return $status . ' ' . $this->lastBackup->started_at->diffForHumans();
        }

        return $status;
    }

    /**
     * The most recent restore verification run for the authenticated user's servers, scoped to the tenant.
     *
     * @return VerificationRun|null
     */
    #[Computed]
    public function lastVerification(): ?VerificationRun
    {
        return VerificationRun::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->latest('started_at')
            ->first();
    }

    /**
     * Count of storage items whose tier is UNKNOWN, scoped to the viewing user's tenant.
     *
     * @return int
     */
    #[Computed]
    public function unknownTierCount(): int
    {
        return StorageItem::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->whereHas('classifications', function ($query): void {
                $query->where('tier', Tier::UNKNOWN->value);
            })
            ->distinct()
            ->count();
    }

    /**
     * Count of backup plans currently blocked from finalization, scoped to the viewing user's tenant.
     *
     * @return int
     */
    #[Computed]
    public function blockedPlanCount(): int
    {
        return BackupPlan::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->whereNotNull('blocked_reason')
            ->count();
    }

    /**
     * Aggregated estimated backup size saved across the user's servers.
     *
     * For each server, takes the newest finalized, unblocked BackupPlan and sums
     * size_bytes from its items. saved = sum of size_bytes where included == false.
     * total = sum of all non-null size_bytes.
     *
     * @return array{saved_bytes: int, total_bytes: int, saved_human: string, total_human: string, percent: int|null}
     */
    #[Computed]
    public function estimatedBackupSizeSaved(): array
    {
        $servers = Server::where('user_id', Auth::id())->get();

        $totalSavedBytes = 0;
        $totalPlanBytes = 0;

        foreach ($servers as $server) {
            $plan = BackupPlan::latestFinalizedFor($server);

            if ($plan === null) {
                continue;
            }

            $items = $plan->items()->get();

            foreach ($items as $item) {
                if ($item->size_bytes === null) {
                    continue;
                }

                $totalPlanBytes += $item->size_bytes;

                if (!$item->included) {
                    $totalSavedBytes += $item->size_bytes;
                }
            }
        }

        $percent = $totalPlanBytes > 0 ? (int) round(($totalSavedBytes / $totalPlanBytes) * 100) : null;

        // When no plan data exists (total_bytes == 0), show '—' instead of '0 B'
        $savedHuman = $totalPlanBytes > 0 ? ByteSize::from($totalSavedBytes)->toNullableHuman() : '—';

        return [
            'saved_bytes' => $totalSavedBytes,
            'total_bytes' => $totalPlanBytes,
            'saved_human' => $savedHuman,
            'total_human' => ByteSize::from($totalPlanBytes)->toNullableHuman(),
            'percent' => $percent,
        ];
    }

    /**
     * Aggregated observed saving vs full disk across the user's servers.
     *
     * @return array{observed_line: string|null}
     */
    #[Computed]
    public function observedBackupSaving(): array
    {
        $servers = Server::where('user_id', Auth::id())->get();

        $sumBaseline = 0;
        $sumStored = 0;
        $contributes = false;

        foreach ($servers as $server) {
            $result = app(BackupSavings::class)->forServer($server);
            $baselineBytes = $result['baseline_bytes'] ?? null;
            $storedBytes = $result['stored_bytes'] ?? null;

            if (is_int($baselineBytes) && is_int($storedBytes)) {
                $sumBaseline += $baselineBytes;
                $sumStored += $storedBytes;
                $contributes = true;
            }
        }

        if (!$contributes || $sumBaseline <= 0) {
            return [
                'observed_line' => null,
            ];
        }

        $pct = (int) round((($sumBaseline - $sumStored) / $sumBaseline) * 100);
        $storedHuman = ByteSize::from($sumStored)->toHuman();
        $baselineHuman = ByteSize::from($sumBaseline)->toHuman();

        return [
            'observed_line' => "Observed saving vs full disk: {$pct}% ({$storedHuman} of {$baselineHuman})",
        ];
    }

    /**
     * Classification health summary: counts by Tier and DataNature for the authenticated user's storage items.
     * Returns latest classification per item (by id) and aggregates counts.
     *
     * @return array{
     *     tier_counts: array<string, int>,
     *     data_nature_counts: array<string, int>,
     *     total_items: int
     * }
     */
    #[Computed]
    public function classificationSummary(): array
    {
        $storageItems = StorageItem::whereHas('server', function ($query): void {
            $query->where('user_id', Auth::id());
        })
            ->with([
                'classifications' => function ($query): void {
                    $query->latest('id');
                },
            ])
            ->get();

        $tierCounts = [
            Tier::EXPLICIT->value => 0,
            Tier::CONFIDENT->value => 0,
            Tier::LIKELY->value => 0,
            Tier::UNKNOWN->value => 0,
        ];

        $dataNatureCounts = [
            DataNature::PERSISTENT->value => 0,
            DataNature::REGENERATABLE->value => 0,
            DataNature::DERIVED->value => 0,
            DataNature::NOT_BACKABLE->value => 0,
            DataNature::UNRESOLVED->value => 0,
        ];

        $totalClassified = 0;

        foreach ($storageItems as $item) {
            /** @var Classification|null $latest */
            $latest = $item->classifications->first();

            if ($latest !== null) {
                $tierCounts[$latest->tier->value]++;
                $dataNatureCounts[$latest->data_nature->value]++;
                $totalClassified++;
            }
        }

        return [
            'tier_counts' => $tierCounts,
            'data_nature_counts' => $dataNatureCounts,
            'total_items' => $totalClassified,
        ];
    }
};
?>

<section class="w-full">
    @php
        // Badge color map — maps enum badgeColor() returns to brand token classes
        // recovery-teal (verified/settled), access-blue (interactive) — Storvanta brand tokens
        $badgeColorMap = [
            'teal' => 'text-recovery-teal',
            'blue' => 'text-access-blue',
            'red' => 'text-red-600 dark:text-red-400',
            'amber' => 'text-amber-600 dark:text-amber-400',
            'zinc' => 'text-zinc-600 dark:text-zinc-400',
        ];
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <a href="{{ route('servers.index') }}" class="block">
            <x-stat-card title="Servers" description="Total server count" value="{{ $this->serverCount }}" />
        </a>

        <a href="{{ route('plans.index') }}" class="block">
            <x-stat-card title="Last backup run" description="Status" value="{{ $this->lastBackupStatus() }}" />
        </a>

        <a href="{{ route('classifications.index') }}" class="block">
            <x-stat-card title="UNKNOWN-tier storage items" description="Items blocking plan finalization" value="{{ $this->unknownTierCount }}" />
        </a>

        <a href="{{ route('plans.index') }}" class="block">
            <x-stat-card title="Blocked plans" description="Plans blocked from finalization" value="{{ $this->blockedPlanCount }}" />
        </a>

        <a href="{{ route('plans.index') }}" class="block">
            <x-stat-card title="Estimated backup size saved" description="Plan-time excluded bytes" value="{{ $this->estimatedBackupSizeSaved['saved_human'] }}" variant="trend" :value="$this->estimatedBackupSizeSaved['saved_human']">
                @if ($this->estimatedBackupSizeSaved['total_bytes'] > 0)
                    <div class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                        {{ $this->estimatedBackupSizeSaved['percent'] }}% of plan bytes excluded
                    </div>
                @else
                    <div class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                        <a href="{{ route('plans.index') }}" class="underline hover:no-underline">{{ __('no sized plan yet') }}</a>
                    </div>
                @endif
                @if ($this->observedBackupSaving['observed_line'])
                    <div class="mt-1 text-sm text-zinc-600 dark:text-zinc-400">
                        {{ $this->observedBackupSaving['observed_line'] }}
                    </div>
                @else
                    <div class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        —
                    </div>
                @endif
            </x-stat-card>
        </a>

        <a href="{{ $this->lastVerification ? route('servers.verification', $this->lastVerification->server) : route('servers.index') }}" class="block">
            <x-stat-card title="Last restore verification" description="Status + RTO" variant="trend" :value="$this->lastVerification ? $this->lastVerification->status->label() : __('No restore verification yet')">
                @if ($this->lastVerification)
                    <div class="mt-2 flex items-center gap-2">
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-transparent {{ $badgeColorMap[$this->lastVerification->status->badgeColor()] }}">
                            {{ $this->lastVerification->status->label() }}
                        </span>
                        @if ($this->lastVerification->rto_seconds !== null)
                            @php
                                $minutes = (int) floor($this->lastVerification->rto_seconds / 60);
                                $seconds = $this->lastVerification->rto_seconds % 60;
                                $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                            @endphp
                            <span class="text-xs font-mono text-zinc-600 dark:text-zinc-400">{{ $rtoFormatted }}</span>
                        @endif
                    </div>
                    <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                        {{ $this->lastVerification->started_at->diffForHumans() }}
                    </div>
                @else
                    <div class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                        <a href="{{ route('servers.index') }}" class="underline hover:no-underline">{{ __('View servers') }}</a>
                    </div>
                @endif
            </x-stat-card>
        </a>
    </div>

    <div class="mt-6">
        <a href="{{ route('classifications.index') }}" class="block">
            <x-stat-card title="Classification health" description="Tier and data nature distribution" variant="trend" :value="$this->classificationSummary['total_items']">
                @if ($this->classificationSummary['total_items'] > 0)
                    <div class="flex flex-wrap gap-1.5 mb-2" role="group" aria-label="Tier counts">
                        @foreach (['explicit', 'confident', 'likely', 'unknown'] as $tierValue)
                            <?php $tier = \App\Enums\Tier::tryFrom($tierValue); ?>
                            @if ($tier)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-transparent {{ $badgeColorMap[$tier->badgeColor()] }}">
                                    {{ $tier->label() }}: {{ $this->classificationSummary['tier_counts'][$tier->value] }}
                                </span>
                            @endif
                        @endforeach
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-xs text-zinc-600 dark:text-zinc-400" role="group" aria-label="Data nature counts">
                        @foreach (['persistent', 'regeneratable', 'derived', 'not_backable', 'unresolved'] as $natureValue)
                            <?php $nature = \App\Enums\DataNature::tryFrom($natureValue); ?>
                            @if ($nature)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-zinc-100 dark:bg-zinc-800">
                                    {{ $nature->label() }}: {{ $this->classificationSummary['data_nature_counts'][$nature->value] }}
                                </span>
                            @endif
                        @endforeach
                    </div>
                @else
                    <p class="text-zinc-500 dark:text-zinc-400 text-sm">No classifications yet</p>
                @endif
            </x-stat-card>
        </a>
    </div>
</section>
