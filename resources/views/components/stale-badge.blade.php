@props([
    'variant' => 'badge',
])

@php
    $isHeading = $variant === 'heading';
@endphp

@if ($isHeading)
    <flux:table.row data-test="stale-heading" class="bg-zinc-50 dark:bg-zinc-800/50">
        <flux:table.cell colspan="5" class="px-3 py-2 font-medium">
            <div class="flex items-center gap-2">
                <flux:icon.archive-box-x-mark variant="mini" class="text-zinc-500 dark:text-zinc-400 shrink-0" />
                {{ __('Stale') }}
            </div>
        </flux:table.cell>
    </flux:table.row>
@else
    <flux:badge color="amber">{{ __('Stale') }}</flux:badge>
@endif
