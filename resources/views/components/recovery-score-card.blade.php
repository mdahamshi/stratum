@props(['score', 'plan' => null, 'latestReport' => null, 'server' => null, 'details' => [], 'openDetails' => []])

@php
    $components = [['label' => __('Backup completed'), 'column' => 'backup_completed_score'], ['label' => __('DB dump integrity'), 'column' => 'db_dump_integrity_score'], ['label' => __('Persistent volumes backed up'), 'column' => 'persistent_volumes_score'], ['label' => __('Derived data correctly excluded'), 'column' => 'derived_excluded_score'], ['label' => __('Restore-safety procedure verified'), 'column' => 'restore_safety_score'], ['label' => __('Verified restore test passed'), 'column' => 'verified_restore_score']];

    $rtoSeconds = $score->verificationRun?->rto_seconds;
    $rtoFormatted = null;
    if ($rtoSeconds !== null) {
        $minutes = (int) floor($rtoSeconds / 60);
        $seconds = $rtoSeconds % 60;
        $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
    }

    $unknownBytes = $plan?->unknown_size_bytes;
    $unknownHuman = null;
    if ($unknownBytes !== null) {
        $unknownHuman = \App\Support\ByteSize::from($unknownBytes)->toHuman();
    }
@endphp

<div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
    <div class="mb-6 text-center">
        <div class="text-5xl font-bold tracking-tight text-zinc-900 dark:text-white">
            {{ $score->total }}<span class="text-2xl font-normal text-zinc-400">/100</span>
        </div>
        <div class="mt-1 text-sm text-zinc-500">{{ __('Recovery Score') }}</div>
    </div>

    <div class="space-y-3">
        @foreach ($components as $component)
            @php
                $value = $score->{$component['column']};
                $state = match (true) {
                    $value === null => 'na',
                    $value > 0 => 'pass',
                    default => 'fail',
                };
            @endphp
            <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-zinc-700 dark:text-zinc-300">{{ $component['label'] }}</span>
                <div class="flex items-center gap-2">
                    @if ($state === 'pass')
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-recovery-teal">
                            <flux:icon.check-circle variant="mini" />
                            {{ __('Pass') }}
                        </span>
                    @elseif ($state === 'fail')
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-red-600 dark:text-red-400">
                            <flux:icon.x-circle variant="mini" />
                            {{ __('Fail') }}
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 text-sm font-medium text-zinc-400 dark:text-zinc-500">
                            {{ __('N/A') }}
                        </span>
                    @endif
                </div>
            </div>
            @if ($state === 'fail')
                @php
                    $detailLines = $details[$component['column']] ?? [];
                @endphp
                @if (is_array($detailLines) && count($detailLines) > 0)
                    <details class="mt-1 ml-2" @if (in_array($component['column'], $openDetails, true)) open @endif>
                        <summary wire:click.prevent="toggleScoreDetail('{{ $component['column'] }}')">{{ __('Details') }}</summary>
                        <ul class="mt-1 list-disc pl-5 text-sm text-zinc-600 dark:text-zinc-400">
                            @foreach ($detailLines as $line)
                                <li>{{ $line }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            @endif
        @endforeach
    </div>

    @if ($score->staleness_capped)
        <div class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
            {{ __('Capped at 50 — restore not verified within 2× the scheduled test interval') }}
        </div>
    @endif

    @if ($score->unknown_data_penalty > 0)
        <div class="mt-3 rounded-lg bg-zinc-50 p-3 text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
            @if ($unknownHuman !== null)
                {{ $unknownHuman . ' unknown data, −' . $score->unknown_data_penalty }}
            @else
                {{ '−' . $score->unknown_data_penalty }}
            @endif
        </div>
    @endif

    @if ($rtoFormatted !== null)
        <div class="mt-4 flex items-center justify-center gap-2 text-sm text-zinc-500 dark:text-zinc-400">
            <flux:icon.clock variant="mini" />
            <span>{{ __('RTO :rto', ['rto' => $rtoFormatted]) }}</span>
        </div>
    @endif

    @if ($score->calculated_at !== null)
        <div class="mt-4 text-center text-xs text-zinc-400 dark:text-zinc-500">
            {{ __('Calculated :time', ['time' => $score->calculated_at->diffForHumans()]) }}
        </div>
    @endif

    {{-- Report Actions --}}
    @if ($server !== null)
        <div class="mt-6 pt-4 border-t border-zinc-200 dark:border-zinc-700">
            @if ($latestReport !== null)
                <div class="mb-3">
                    <flux:link :href="route('servers.report', [$server, $latestReport])" data-test="latest-report-link" class="text-sm">
                        <flux:icon.document-text variant="mini" class="me-1" />
                        {{ __('Latest report: :time', ['time' => $latestReport->created_at->diffForHumans()]) }}
                    </flux:link>
                </div>
            @endif
            <flux:button wire:click="generateReport" loading="generateReport" variant="primary" data-test="generate-report" icon="document-arrow-down" class="w-full">
                {{ __('Generate report') }}
            </flux:button>
        </div>
    @endif
</div>
