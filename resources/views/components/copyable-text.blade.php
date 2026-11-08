@props([
    'text' => null,
    'copyText' => null,
    'placeholder' => '—',
    'maxHeight' => 'max-h-20',
])

@php
    $hasText = $text !== null && trim((string) $text) !== '';
    $copyValue = $copyText ?? $text;
    $hasCopy = $text !== null ? $hasText : $copyText !== null && trim((string) $copyText) !== '';
@endphp

<div class="flex items-start gap-2">
    <div class="min-w-0 {{ $maxHeight }} overflow-y-auto whitespace-pre-wrap break-all font-mono text-sm">
        @if ($text !== null)
            @if ($hasText)
                {{ $text }}
            @else
                {{ $placeholder }}
            @endif
        @elseif (trim((string) $slot) !== '')
            {{ $slot }}
        @else
            {{ $placeholder }}
        @endif
    </div>

    @if ($hasCopy)
        <flux:button variant="ghost" size="xs" class="shrink-0" x-data="{ copied: false }" x-on:click.stop="navigator.clipboard?.writeText(@js($copyValue)); copied = true; setTimeout(() => copied = false, 2000)" aria-label="{{ __('Copy') }}">
            <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
            <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
        </flux:button>
    @endif
</div>
