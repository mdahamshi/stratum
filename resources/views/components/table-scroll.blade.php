@props(['label', 'variant' => 'default', 'poll' => false])

<?php

$classes = match ($variant) {
    'nested' => 'overflow-x-auto rounded-lg ring-1 ring-zinc-200 dark:ring-zinc-700',
    default => 'overflow-x-auto rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20',
};

$classes .= ' focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2';

?>

<div {{ $attributes->class($classes) }} tabindex="0" role="region" aria-label="{{ $label }}" @if ($poll) wire:poll.3s @endif>{{ $slot }}</div>
