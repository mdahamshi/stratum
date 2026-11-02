@props([
    'percent' => null,
    'bytesDone' => null,
    'bytesTotal' => null,
    'size' => 'text-sm',
])

<?php

use App\Support\ByteSize;

?>

@if ($percent !== null)
    <flux:progress style="--flux-progress-percentage: {{ max(0, min(100, $percent)) }}%" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($percent) }}" data-test="ops-progress" />
    <div class="text-zinc-500 dark:text-zinc-400 {{ $size }}">
        {{ round($percent) }}% · {{ ByteSize::from($bytesDone)->toNullableHuman() }} / {{ ByteSize::from($bytesTotal)->toNullableHuman() }}
    </div>
@endif
