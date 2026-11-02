@props([
    'percent' => null,
    'bytesDone' => null,
    'bytesTotal' => null,
    'size' => 'text-sm',
])

<?php

use App\Support\ByteSize;

$pct = $percent !== null ? max(0, min(100, $percent)) : null;

?>

@if ($percent !== null)
    <div class="relative h-1.5 w-full overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($percent) }}" data-test="ops-progress" data-flux-progress style="--flux-progress-percentage: {{ $pct }}%;">
        <div class="h-full rounded-full transition-[width] duration-300 ease-out" style="width: {{ $pct }}%; background-color: var(--color-accent, var(--color-access-blue));"></div>
    </div>
    <div class="text-zinc-500 dark:text-zinc-400 {{ $size }}">
        {{ round($percent) }}% · {{ ByteSize::from($bytesDone)->toNullableHuman() }} / {{ ByteSize::from($bytesTotal)->toNullableHuman() }}
    </div>
@endif