@props(['text' => null])

<div class="p-4 rounded-lg bg-red-50 dark:bg-red-950/40 ring-1 ring-red-200 dark:ring-red-900" data-test="failure-note">
    <flux:text class="text-xs font-medium text-red-600 dark:text-red-400 mb-1">
        {{ __('Failure') }}
    </flux:text>
    <div class="flex items-start gap-2">
        <div data-test="failure-note-text" class="w-full min-w-0 max-h-24 overflow-y-auto whitespace-pre-wrap break-all font-mono text-sm text-red-600 dark:text-red-400">
            @if ($text !== null && trim((string) $text) !== '')
                {{ $text }}
            @else
                {{ __('Run failed — no error output was captured.') }}
            @endif
        </div>
        @if ($text !== null && trim((string) $text) !== '')
            <flux:button variant="ghost" size="xs" class="shrink-0" x-data="{ copied: false }" x-on:click="navigator.clipboard?.writeText(@js($text)); copied = true; setTimeout(() => copied = false, 2000)" data-test="copy-failure-note" aria-label="{{ __('Copy error output') }}">
                <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
            </flux:button>
        @endif
    </div>
</div>