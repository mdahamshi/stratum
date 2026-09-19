<?php

use App\Models\DailyMetricSnapshot;
use App\Models\Server;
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
        return $this->servers->contains(fn (Server $server): bool => $server->metricSnapshots->isNotEmpty());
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
        return $server->metricSnapshots
            ->map(fn (DailyMetricSnapshot $s) => $this->unknownRate($s))
            ->values()
            ->toArray();
    }

    /**
     * Calculate backup size reduction percentage from snapshots.
     * Reduction = (excluded_bytes / (included_bytes + excluded_bytes)) * 100
     */
    public function backupSizeReduction(Server $server): ?float
    {
        $latest = $server->metricSnapshots->last();

        if (!$latest || !$latest->included_bytes || !$latest->excluded_bytes) {
            return null;
        }

        $total = $latest->included_bytes + $latest->excluded_bytes;

        if ($total === 0) {
            return null;
        }

        return round(($latest->excluded_bytes / $total) * 100, 1);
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

        $totalRestores = $snapshots->sum('restores_total');
        $failedRestores = $snapshots->sum('restores_failed');

        if ($totalRestores === 0) {
            return null;
        }

        return round((($totalRestores - $failedRestores) / $totalRestores) * 100, 1);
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

        $totalVerifications = $snapshots->sum('verification_runs_total');
        $failedVerifications = $snapshots->sum('verification_runs_failed');

        if ($totalVerifications === 0) {
            return null;
        }

        return round((($totalVerifications - $failedVerifications) / $totalVerifications) * 100, 1);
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
            <flux:subheading>{{ __('Beta health dashboard — classification accuracy, backup efficiency, and restore reliability') }}</flux:subheading>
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
                            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:link>
                        </flux:heading>
                        <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
                    </div>

                    <div class="grid gap-6 md:grid-cols-2 lg:grid-cols-4">
                        {{-- UNKNOWN Rate Trend --}}
                        <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20 p-4">
                            <div class="mb-2">
                                <flux:heading level="3" class="text-sm font-medium">{{ __('UNKNOWN Rate Trend') }}</flux:heading>
                                <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('% of classified items with UNKNOWN data_nature') }}
                                </flux:text>
                            </div>
                            <div class="h-24">
                                <x-sparkline :data="$this->unknownRateTrend($server)" color="amber" />
                            </div>
                            @php
                                $latestRate = $this->unknownRate($snapshots->last());
                                $latestSnapshot = $snapshots->last();
                            @endphp
                            <flux:text class="mt-2 text-lg font-mono font-medium {{ $latestRate !== null && $latestRate > 20 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-600 dark:text-zinc-400' }}">
                                {{ $latestRate !== null ? $latestRate.'%' : '—' }}
                                <span class="text-sm font-normal text-zinc-500 dark:text-zinc-400 ml-2">
                                    ({{ $snapshots->count() }} {{ Str::plural('day', $snapshots->count()) }})
                                </span>
                            </flux:text>
                            @if ($latestSnapshot?->unknown_bytes !== null)
                                <flux:text class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Unknown bytes:') }} {{ $this->formatBytes($latestSnapshot->unknown_bytes) }}
                                </flux:text>
                            @endif
                        </div>

                        {{-- Backup Size Reduction --}}
                        <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20 p-4">
                            <div class="mb-2">
                                <flux:heading level="3" class="text-sm font-medium">{{ __('Backup Size Reduction') }}</flux:heading>
                                <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Excluded bytes as % of total') }}
                                </flux:text>
                            </div>
                            <div class="h-24 flex items-end justify-center">
                                @php
                                    $reduction = $this->backupSizeReduction($server);
                                    $latest = $snapshots->last();
                                @endphp
                                @if ($reduction !== null)
                                    <div class="text-center">
                                        <flux:text class="text-3xl font-mono font-medium text-emerald-600 dark:text-emerald-400">
                                            {{ $reduction }}%
                                        </flux:text>
                                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                                            {{ $this->formatBytes($latest?->excluded_bytes) }} excluded of {{ $this->formatBytes(($latest?->included_bytes ?? 0) + ($latest?->excluded_bytes ?? 0)) }}
                                        </flux:text>
                                    </div>
                                @else
                                    <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('Insufficient data') }}</flux:text>
                                @endif
                            </div>
                        </div>

                        {{-- Restore Success Rate --}}
                        <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20 p-4">
                            <div class="mb-2">
                                <flux:heading level="3" class="text-sm font-medium">{{ __('Restore Success Rate') }}</flux:heading>
                                <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Successful restores / total restores') }}
                                </flux:text>
                            </div>
                            <div class="h-24 flex items-end justify-center">
                                @php
                                    $rate = $this->restoreSuccessRate($server);
                                    $total = $snapshots->sum('restores_total');
                                    $failed = $snapshots->sum('restores_failed');
                                @endphp
                                @if ($rate !== null)
                                    <div class="text-center">
                                        <flux:text class="text-3xl font-mono font-medium {{ $rate === 100 ? 'text-emerald-600 dark:text-emerald-400' : ($rate >= 80 ? 'text-blue-600 dark:text-blue-400' : 'text-red-600 dark:text-red-400') }}">
                                            {{ $rate }}%
                                        </flux:text>
                                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                                            {{ $total - $failed }} of {{ $total }} successful
                                        </flux:text>
                                    </div>
                                @else
                                    <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('No restores recorded') }}</flux:text>
                                @endif
                            </div>
                        </div>

                        {{-- Verified-Restore Pass Rate --}}
                        <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20 p-4">
                            <div class="mb-2">
                                <flux:heading level="3" class="text-sm font-medium">{{ __('Verified-Restore Pass Rate') }}</flux:heading>
                                <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Passed verification runs / total runs') }}
                                </flux:text>
                            </div>
                            <div class="h-24 flex items-end justify-center">
                                @php
                                    $rate = $this->verificationPassRate($server);
                                    $total = $snapshots->sum('verification_runs_total');
                                    $failed = $snapshots->sum('verification_runs_failed');
                                @endphp
                                @if ($rate !== null)
                                    <div class="text-center">
                                        <flux:text class="text-3xl font-mono font-medium {{ $rate === 100 ? 'text-emerald-600 dark:text-emerald-400' : ($rate >= 80 ? 'text-blue-600 dark:text-blue-400' : 'text-red-600 dark:text-red-400') }}">
                                            {{ $rate }}%
                                        </flux:text>
                                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                                            {{ $total - $failed }} of {{ $total }} passed
                                        </flux:text>
                                    </div>
                                @else
                                    <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('No verifications recorded') }}</flux:text>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        @endforeach
    @else
        <div class="mt-8">
            <flux:card class="max-w-2xl mx-auto text-center py-12">
                <flux:icon name="chart-bar" class="size-12 text-zinc-300 dark:text-zinc-600 mx-auto mb-4" />
                <flux:heading level="3" class="mb-2">{{ __('No metrics yet') }}</flux:heading>
                <flux:text class="text-zinc-500 dark:text-zinc-400">
                    {{ __('Daily metric snapshots are collected automatically. Metrics will appear here once snapshots exist for your servers.') }}
                </flux:text>
            </flux:card>
        </div>
    @endif
</section>