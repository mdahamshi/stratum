@props(['savings' => [], 'reportUrl' => null, 'baselineMeasuredAt' => null, 'paper' => false])

@php
    $pct = $savings['reduction_pct'] ?? null;
    $baseline = $savings['baseline_bytes'] ?? null;
    $stored = $savings['stored_bytes'] ?? null;
    $scanned = $savings['scanned_bytes'] ?? null;
    $excluded = $savings['excluded_bytes'] ?? null;
    $nothingMeasured = $baseline === null && $stored === null;
    $barPercent = is_int($baseline) && $baseline > 0 && is_int($stored) ? round(min(100, max(0, ($stored / $baseline) * 100)), 1) : null;
    $baselineHuman = \App\Support\ByteSize::from($baseline)->toNullableHuman();
    $storedHuman = \App\Support\ByteSize::from($stored)->toNullableHuman();
    $scannedHuman = \App\Support\ByteSize::from($scanned)->toNullableHuman();
    $excludedHuman = \App\Support\ByteSize::from($excluded)->toNullableHuman();
@endphp

<flux:card class="p-5 sm:p-6{{ $paper ? ' bg-white dark:bg-white border-zinc-200 dark:border-zinc-200' : '' }}" data-test="backup-savings-card">
    <div class="flex items-start justify-between gap-4">
        <div class="flex items-center gap-3">
            <div class="flex size-9 shrink-0 items-center justify-center rounded-lg {{ $paper ? 'bg-[#10796b]/10' : 'bg-recovery-teal/10' }}">
                <flux:icon.chart-bar class="size-5 {{ $paper ? 'text-[#10796b]' : 'text-recovery-teal' }}" aria-hidden="true" />
            </div>
            <div>
                <flux:heading level="2" class="{{ $paper ? 'text-zinc-900 dark:text-zinc-900' : '' }}">{{ __('Backup savings') }}</flux:heading>
                <flux:text class="text-sm {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Storage optimization') }}</flux:text>
            </div>
        </div>
    </div>

    @if ($nothingMeasured)
        @if ($reportUrl)
            <flux:text class="{{ $paper ? 'text-zinc-500 dark:text-zinc-500' : '' }}">
                <a href="{{ $reportUrl }}" class="text-inherit underline underline-offset-2">{{ __('Not measured yet') }}</a>
            </flux:text>
        @else
            <flux:text class="{{ $paper ? 'text-zinc-500 dark:text-zinc-500' : '' }}">{{ __('Not measured yet') }}</flux:text>
        @endif
    @else
        @if (is_int($pct) && $pct >= 0)
            <div class="mt-6 flex flex-wrap items-end gap-x-4 gap-y-1">
                <div class="text-5xl font-bold tracking-tight tabular-nums {{ $pct > 0 ? ($paper ? 'text-[#10796b]' : 'text-recovery-teal') : ($paper ? 'text-zinc-400 dark:text-zinc-400' : 'text-zinc-400 dark:text-zinc-500') }}">{{ $pct }}%</div>
                <div>
                    <flux:heading level="3" class="{{ $paper ? 'text-zinc-900 dark:text-zinc-900' : '' }}">{{ $pct > 0 ? __('Less data backed up') : __('Same size as a full-disk backup') }}</flux:heading>
                    <flux:text class="text-sm {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Compared with a full-disk backup') }}</flux:text>
                </div>
            </div>
        @elseif (!is_int($pct) || $pct < 0)
            <p class="mt-6 text-sm {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">
                @if ($pct === null)
                    {{ __('Size reduction is not available yet.') }}
                @else
                    {{ __('Backup size is larger than the full-disk baseline.') }}
                @endif
            </p>
        @endif

        <div class="mt-6">
            <div class="flex items-baseline justify-between gap-3">
                <span class="text-xs uppercase tracking-wide {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Actual backup') }}</span>
                <span class="font-semibold tabular-nums {{ $paper ? 'text-zinc-900 dark:text-zinc-900' : 'text-zinc-900 dark:text-white' }}">{{ $storedHuman }}</span>
            </div>
            @if ($barPercent !== null)
                <div role="img" aria-label="{{ __('Actual backup is :stored of a :baseline full-disk baseline', ['stored' => $storedHuman, 'baseline' => $baselineHuman]) }}" data-test="backup-savings-bar" class="mt-2 h-2 w-full overflow-hidden rounded-full {{ $paper ? 'bg-zinc-200 dark:bg-zinc-200' : 'bg-zinc-200 dark:bg-white/10' }}">
                    <div class="h-full rounded-full {{ $paper ? 'bg-[#10796b]' : 'bg-recovery-teal' }}" style="width: {{ $barPercent }}%"></div>
                </div>
            @endif
            <div class="flex items-baseline justify-between gap-3">
                <span class="text-xs uppercase tracking-wide {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Full-disk baseline') }}</span>
                <span class="font-semibold tabular-nums {{ $paper ? 'text-zinc-900 dark:text-zinc-900' : 'text-zinc-900 dark:text-white' }}">{{ $baselineHuman }}</span>
            </div>
            @if ($baselineMeasuredAt !== null)
                <flux:text class="mt-1 text-xs {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}" data-test="backup-savings-baseline-age">
                    {{ __('Measured :age', ['age' => $baselineMeasuredAt->diffForHumans()]) }}
                </flux:text>
            @endif
        </div>

        <div class="mt-6 border-t {{ $paper ? 'border-zinc-200 pt-5 dark:border-zinc-200' : 'border-zinc-200 pt-5 dark:border-white/10' }}">
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <div class="text-xs uppercase tracking-wide {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Scanned') }}</div>
                    <div class="mt-1 text-sm font-semibold tabular-nums {{ $paper ? 'text-zinc-900 dark:text-zinc-900' : 'text-zinc-900 dark:text-white' }}">{{ $scannedHuman }}</div>
                </div>
                <div>
                    <div class="text-xs uppercase tracking-wide {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">{{ __('Estimated excluded') }}</div>
                    <div class="mt-1 text-sm font-semibold tabular-nums {{ $paper ? 'text-zinc-900 dark:text-zinc-900' : 'text-zinc-900 dark:text-white' }}">{{ $excludedHuman }}</div>
                </div>
            </div>
        </div>

        <div class="mt-5 flex items-start gap-2 text-xs {{ $paper ? 'text-zinc-500 dark:text-zinc-500' : 'text-zinc-500 dark:text-zinc-400' }}">
            <flux:icon.information-circle variant="mini" class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>{{ __('A smaller backup doesn\'t prove it can be restored — verify restores to confirm.') }}</span>
        </div>
    @endif
</flux:card>
