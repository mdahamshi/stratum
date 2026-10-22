<?php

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
 *                                renders the same content inline without the card shell.
 *  @prop string      $label      Heading/label text for the operation.
 *  @prop string|null $badgeLabel Optional badge text; the badge renders only when set.
 *  @prop string|null $badgeColor Optional badge color token (defaults to 'zinc').
 *
 * The consuming page owns the `wire:poll` wrapper and any `data-test` anchors; the
 * component renders neither. Extra attributes are forwarded to the root element.
 */

$variant = $variant ?? 'card';
$badgeLabel = $badgeLabel ?? null;
$badgeColor = $badgeColor ?? null;

$attributes = $attributes ?? new \Illuminate\View\ComponentAttributeBag();
$isCard = $variant === 'card';

?>

@if ($isCard)
    <flux:card {{ $attributes->merge(['class' => 'p-4']) }}>
@endif
<div @if ($isCard) class="flex items-center justify-between gap-4" @else {{ $attributes->merge(['class' => 'flex items-center justify-between gap-4']) }} @endif>
    <div>
        <flux:heading level="3" class="mb-1">{{ $label }}</flux:heading>
        <flux:text class="text-zinc-500">
            {{ $slot ?? '' }}
        </flux:text>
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
