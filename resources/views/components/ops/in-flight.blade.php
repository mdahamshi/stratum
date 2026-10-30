@props([
    'variant' => 'card',
    'label' => null,
    'badgeLabel' => null,
    'badgeColor' => null,
    'dismiss' => null,
    'percent' => null,
    'bytesDone' => null,
    'bytesTotal' => null,
])

<?php

use App\Support\ByteSize;

/**
 * In-Flight Operation Indicator.
 *
 * Single source of truth for the "long-running operation in progress" surface, so pages
 * stop hand-copying the markup. The component always renders the mini arrow-path glyph
 * with the `animate-spin text-zinc-400` classes as its indicator, plus the optional badge
 * when `badgeLabel` is set. The indicator markup lives in exactly one place; the variant
 * only decides whether the content is wrapped in a card shell.
 *
 * Props:
 *  @prop string      $variant    'card' (default) wraps the content in a card; 'row'
 *                                renders the same content inline without the card shell;
 *                                'sticky' renders a full-width banner that sticks to the
 *                                top of the scroll area with an opaque brand background.
 *  @prop string|null $label      Optional heading/label text for the operation.
 *  @prop string|null $badgeLabel Optional badge text; the badge renders only when set.
 *  @prop string|null $badgeColor Optional badge color token (defaults to 'zinc').
 *  @prop string|null $dismiss    Optional Livewire action name; when set, renders an X
 *                                dismiss button at the banner's right end with
 *                                wire:click="{{ $dismiss }}" and aria-label 'Dismiss'.
 *                                Only applies to the 'sticky' variant.
 *
 * Positioning: the sticky bar pins within its parent box — the poll wrapper (or any direct parent) must be boxless (display: contents) or span the full page height; never leave the bar inside a bar-height wrapper.
 *
 * The consuming page owns the `wire:poll` wrapper and any `data-test` anchors; the
 * component renders neither. Extra attributes are forwarded to the root element.
 */

$attributes = $attributes ?? new \Illuminate\View\ComponentAttributeBag();
$isCard = $variant === 'card';
$isSticky = $variant === 'sticky';

?>

@if ($isSticky)
    {{-- Sticky variant: full-width banner that sticks to top --}}
    <div {{ $attributes->merge([
        'class' => 'sticky top-0 z-[90] bg-cloud-gray/95 dark:bg-midnight-navy/95 border-b border-zinc-200 dark:border-zinc-700 shadow-sm backdrop-blur-sm supports-[backdrop-filter]:bg-cloud-gray/80 dark:supports-[backdrop-filter]:bg-midnight-navy/80',
        'role' => 'status',
        'aria-live' => 'polite',
    ]) }}>
        <div class="flex items-center justify-between gap-4 px-4 py-3">
            <div class="flex-1 min-w-0">
                @if ($label)
                    <flux:heading level="3" class="mb-1 text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $label }}</flux:heading>
                @endif
                <div class="text-zinc-500 dark:text-zinc-400 text-sm">
                    {{ $slot ?? '' }}
                </div>
                @if ($percent !== null)
                    <flux:progress style="--flux-progress-percentage: {{ max(0, min(100, $percent)) }}%" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($percent) }}" data-test="ops-progress" />
                    <div class="text-zinc-500 dark:text-zinc-400 text-sm">
                        {{ round($percent) }}% · {{ ByteSize::from($bytesDone)->toNullableHuman() }} / {{ ByteSize::from($bytesTotal)->toNullableHuman() }}
                    </div>
                @endif
            </div>
            <div class="flex items-center gap-3 shrink-0">
                <flux:icon.arrow-path variant="mini" class="animate-spin text-zinc-400" />
                @if ($badgeLabel)
                    <flux:badge :color="$badgeColor ?? 'zinc'">{{ $badgeLabel }}</flux:badge>
                @endif
                @if ($dismiss)
                    <button type="button" wire:click="{{ $dismiss }}" aria-label="{{ __('Dismiss') }}" class="p-1 rounded-md text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition-colors">
                        <flux:icon.x-mark variant="mini" class="size-4" />
                    </button>
                @endif
            </div>
        </div>
    </div>
@else
    @if ($isCard)
        <flux:card {{ $attributes->merge(['class' => 'p-4']) }}>
    @endif
    @php
        // The row variant forwards the caller's attributes exactly once, merged with the
        // shared layout classes. The card shell already owns $attributes, so its inner
        // row must not forward them again.
        $rowAttributes = $isCard
            ? new \Illuminate\View\ComponentAttributeBag([
                'class' => 'flex items-center justify-between gap-4',
                'role' => 'status',
                'aria-live' => 'polite',
            ])
            : $attributes->merge([
                'class' => 'flex items-center justify-between gap-4',
                'role' => 'status',
                'aria-live' => 'polite',
            ]);
    @endphp
    <div {{ $rowAttributes }}>
        <div>
            @if ($label)
                @if ($isCard)
                    <flux:heading level="3" class="mb-1">{{ $label }}</flux:heading>
                @else
                    {{-- Row variant: render label as compact span --}}
                    <span class="font-medium text-sm">{{ $label }}</span>
                @endif
            @endif
            {{-- Row variant: render slot in a block container (div) instead of flux:text (p) --}}
            @if (!$isCard)
                <div class="text-zinc-500">{{ $slot ?? '' }}</div>
            @else
                <flux:text class="text-zinc-500">
                    {{ $slot ?? '' }}
                </flux:text>
            @endif
            @if ($percent !== null)
                <flux:progress style="--flux-progress-percentage: {{ max(0, min(100, $percent)) }}%" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($percent) }}" data-test="ops-progress" />
                <div class="text-zinc-500 text-sm">
                    {{ round($percent) }}% · {{ ByteSize::from($bytesDone)->toNullableHuman() }} / {{ ByteSize::from($bytesTotal)->toNullableHuman() }}
                </div>
            @endif
        </div>
        <div class="flex items-center gap-3">
            <flux:icon.arrow-path variant="mini" class="animate-spin text-zinc-400" />
            @if ($badgeLabel)
                <flux:badge :color="$badgeColor ?? 'zinc'">{{ $badgeLabel }}</flux:badge>
            @endif
        </div>
    </div>
    @if ($isCard)
        </flux:card>
    @endif
@endif
