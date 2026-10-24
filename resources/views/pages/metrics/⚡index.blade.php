<?php

use App\Models\DailyMetricSnapshot;
use App\Models\Server;
use App\Services\Backup\BackupSavings;
use App\Support\ByteSize;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Metrics')] class extends Component {
    /**
     * The authenticated user's servers with their latest metric snapshots.
     * Scoped to the owning user — never a global query.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'metricSnapshots' => function ($query): void {
                    $query->orderBy('recorded_at', 'asc');
                },
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Whether the user has any metric snapshots across all servers.
     */
    #[Computed]
    public function hasSnapshots(): bool
    {
        return $this->servers->contains(fn(Server $server): bool => $server->metricSnapshots->isNotEmpty());
    }

    /**
     * Calculate the unknown rate percentage for a snapshot.
     */
    public function unknownRate(DailyMetricSnapshot $snapshot): ?float
    {
        if ($snapshot->classified_items === 0) {
            return null;
        }

        return round(($snapshot->unknown_items / $snapshot->classified_items) * 100, 1);
    }

    /**
     * Get unknown rate trend data points for a server's sparkline.
     *
     * @return array<int, float|null>
     */
    public function unknownRateTrend(Server $server): array
    {
        return $server->metricSnapshots->map(fn(DailyMetricSnapshot $s) => $this->unknownRate($s))->values()->toArray();
    }

    /**
     * Calculate rate percentage from totals.
     */
    private function rateFromTotals(int $total, int $failed): ?float
    {
        if ($total === 0) {
            return null;
        }

        return round((($total - $failed) / $total) * 100, 1);
    }

    /**
     * Calculate restore success rate percentage for a server.
     */
    public function restoreSuccessRate(Server $server): ?float
    {
        $snapshots = $server->metricSnapshots;

        if ($snapshots->isEmpty()) {
            return null;
        }

        $latest = $snapshots->last();
        $totalRestores = $latest->restores_total ?? 0;
        $failedRestores = $latest->restores_failed ?? 0;

        return $this->rateFromTotals($totalRestores, $failedRestores);
    }

    /**
     * Calculate verified-restore pass rate percentage for a server.
     */
    public function verificationPassRate(Server $server): ?float
    {
        $snapshots = $server->metricSnapshots;

        if ($snapshots->isEmpty()) {
            return null;
        }

        $latest = $snapshots->last();
        $totalVerifications = $latest->verification_runs_total ?? 0;
        $failedVerifications = $latest->verification_runs_failed ?? 0;

        return $this->rateFromTotals($totalVerifications, $failedVerifications);
    }

    /**
     * Format bytes using ByteSize.
     */
    public function formatBytes(?int $bytes): string
    {
        return ByteSize::from($bytes)->toNullableHuman();
    }
};

?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Metrics') }}</flux:heading>
            <flux:subheading>
                {{ __('Beta health dashboard — classification accuracy, backup efficiency, and restore reliability') }}
            </flux:subheading>
        </div>
    </div>

    @if ($this->hasSnapshots)
        @foreach ($this->servers as $server)
            @php
                $snapshots = $server->metricSnapshots;
                $hasData = $snapshots->isNotEmpty();
            @endphp

            @if ($hasData)
                <div class="mt-8">
                    <div class="flex items-center gap-3 mb-3">
                        <flux:heading level="2" class="flex-1">
                            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}
                            </flux:link>
                        </flux:heading>
                        <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
                    </div>

                    <div class="grid gap-6 md:grid-cols-2 lg:grid-cols-4">
                        {{-- UNKNOWN Rate Trend --}}
                        @php
                            $latestRate = $this->unknownRate($snapshots->last());
                            $latestSnapshot = $snapshots->last();
                        @endphp
                        <x-stat-card title="{{ __('UNKNOWN Rate Trend') }}" description="{{ __('% of classified items with UNKNOWN data_nature') }}" :value="$latestRate !== null ? $latestRate . '%' : '—'" :subValue="'(' . $snapshots->count() . ' ' . Str::plural('day', $snapshots->count()) . ')'" color="{{ $latestRate !== null && $latestRate > 20 ? 'amber' : 'zinc' }}" value-size="lg" variant="trend">
                            <x-sparkline :data="$this->unknownRateTrend($server)" color="amber" />
                            <x-slot name="supplemental">
                                @if ($latestSnapshot?->unknown_bytes !== null)
                                    <flux:text class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ __('Unknown bytes:') }}
                                        {{ $this->formatBytes($latestSnapshot->unknown_bytes) }}
                                    </flux:text>
                                @endif
                            </x-slot>
                        </x-stat-card>

                        {{-- Backup Size Reduction --}}
                        @php
                            $savings = app(BackupSavings::class)->forServer($server);
                            $baselineBytes = $savings['baseline_bytes'] ?? null;
                            $storedBytes = $savings['stored_bytes'] ?? null;
                            $reductionPct = $savings['reduction_pct'] ?? null;
                            $coveragePct = $savings['coverage_pct'] ?? null;

                            $hasData = $reductionPct !== null || $baselineBytes !== null || $storedBytes !== null;
                            $zeroState = $reductionPct === null && $baselineBytes === null && $storedBytes === null;

                            if ($reductionPct !== null) {
                                $value = $reductionPct . '%';
                            } elseif ($hasData) {
                                $value = '—';
                            } else {
                                $value = null;
                            }

                            $subValue = null;
                            if (!$zeroState) {
                                $subValue = $this->formatBytes($storedBytes) . ' stored of ' . $this->formatBytes($baselineBytes);
                                if ($coveragePct !== null) {
                                    $subValue .= ' · We only scan ' . $coveragePct . '% of the disk';
                                }
                            }
                        @endphp
                        <x-stat-card title="{{ __('Backup Size Reduction') }}" description="{{ __('Stored vs full-disk footprint') }}" :value="$value" :subValue="$subValue" color="emerald" value-size="3xl" variant="metric">
                            @if ($zeroState)
                                <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('Insufficient data') }}
                                </flux:text>
                            @endif
                        </x-stat-card>

                        {{-- Restore Success Rate --}}
                        @php
                            $restoreRate = $this->restoreSuccessRate($server);
                            $latest = $snapshots->last();
                            $restoreTotal = $latest->restores_total ?? 0;
                            $restoreFailed = $latest->restores_failed ?? 0;
                        @endphp
                        <x-stat-card title="{{ __('Restore Success Rate') }}" description="{{ __('Successful restores / total restores') }}" :value="$restoreRate !== null ? $restoreRate . '%' : null" :subValue="$restoreRate !== null ? $restoreTotal - $restoreFailed . ' of ' . $restoreTotal . ' successful' : null" :rate="$restoreRate" value-size="3xl" variant="metric">
                            @if ($restoreRate === null)
                                <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('No restores recorded') }}
                                </flux:text>
                            @endif
                        </x-stat-card>

                        {{-- Verified-Restore Pass Rate --}}
                        @php
                            $verificationRate = $this->verificationPassRate($server);
                            $latest = $snapshots->last();
                            $verificationTotal = $latest->verification_runs_total ?? 0;
                            $verificationFailed = $latest->verification_runs_failed ?? 0;
                        @endphp
                        <x-stat-card title="{{ __('Verified-Restore Pass Rate') }}" description="{{ __('Passed verification runs / total runs') }}" :value="$verificationRate !== null ? $verificationRate . '%' : null" :subValue="$verificationRate !== null ? $verificationTotal - $verificationFailed . ' of ' . $verificationTotal . ' passed' : null" :rate="$verificationRate" value-size="3xl" variant="metric">
                            @if ($verificationRate === null)
                                <flux:text class="text-zinc-400 dark:text-zinc-500">
                                    {{ __('No verifications recorded') }}</flux:text>
                            @endif
                        </x-stat-card>
                    </div>
                </div>
            @endif
        @endforeach
    @else
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon name="chart-bar" class="size-10 text-zinc-300 dark:text-zinc-600" />
            <flux:heading level="3" class="mt-4">{{ __('No metrics yet') }}</flux:heading>
            <flux:text class="mt-2 max-w-sm">
                {{ __('Daily metric snapshots are collected automatically. Metrics will appear here once snapshots exist for your servers.') }}
            </flux:text>
        </div>
    @endif
</section>
