@props(['item'])

<div class="flex flex-wrap gap-1">
    @if ($item->is_tmpfs)
        <flux:badge color="zinc" data-test="storage-mount-type">{{ __('tmpfs') }}</flux:badge>
    @elseif ($item->mount_type !== null)
        <flux:badge color="blue" data-test="storage-mount-type">{{ $item->mount_type->label() }}</flux:badge>
    @else
        <span class="text-zinc-400">—</span>
    @endif
    @if ($item->mount_scope === 'shared_remote')
        <flux:badge color="slate" size="sm" data-test="storage-shared-badge" title="Host-managed — back up at the source host">{{ __('Shared') }}</flux:badge>
    @endif
</div>
