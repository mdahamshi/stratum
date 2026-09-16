@props(['viewingKeyId', 'showViewModal', 'keys'])

<flux:modal name="view-public-key" class="max-w-2xl" wire:model="showViewModal" @close="closeViewModal">
    @if ($viewingKeyId !== null && ($viewingKey = $keys->firstWhere('id', $viewingKeyId)))
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('Public key') }} — {{ $viewingKey->label }}</flux:heading>
                <flux:subheading>{{ __('Add this to ~/.ssh/authorized_keys on each target server.') }}</flux:subheading>
            </div>

            <div class="flex items-start gap-2">
                <flux:text class="w-full flex-1 select-all break-all rounded-lg bg-zinc-50 p-3 font-mono text-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="viewed-public-key">
                    {{ $viewingKey->public_key }}
                </flux:text>

                <flux:button
                    variant="outline"
                    size="sm"
                    x-data="{ copied: false }"
                    x-on:click="navigator.clipboard?.writeText(@js($viewingKey->public_key)); copied = true"
                    data-test="copy-viewed-key"
                >
                    <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                    <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
                    <span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span>
                </flux:button>
            </div>

            <div class="flex justify-end">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Close') }}</flux:button>
                </flux:modal.close>
            </div>
        </div>
    @endif
</flux:modal>