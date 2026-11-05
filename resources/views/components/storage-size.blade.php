@props(['item'])

@php
    $reason = $item->size_unresolved_reason;
    $volumeName = \App\Services\StorageDiscovery\DockerVolumePath::hintVolumeName($item->host_path) ?? 'data';
    $isDockerInternalPath = $reason === \App\Enums\SizeUnresolvedReason::DOCKER_INTERNAL_PATH;
    $mountHint = "Mount it by name ({$volumeName}:{$item->mount_path}) and re-scan so Stratum can size it.";
    $badgeTitle = "In Compose, declare a named volume and mount it by name ({$volumeName}:{$item->mount_path}), then re-scan.";
@endphp

<div class="flex flex-col items-end gap-1">
    @if ($item->size_bytes !== null)
        <span>{{ \App\Support\ByteSize::from($item->size_bytes)->toNullableHuman() }}</span>
    @elseif ($reason !== null)
        <span class="inline-flex items-center gap-1.5">
            <span class="text-zinc-400">—</span>
            @if ($isDockerInternalPath)
                <flux:badge :color="$reason->badgeColor()" size="sm" title="{{ $badgeTitle }}">
                    {{ $reason->label() }}
                </flux:badge>
            @else
                <flux:badge :color="$reason->badgeColor()" size="sm">
                    {{ $reason->label() }}
                </flux:badge>
            @endif
        </span>
    @else
        <span class="text-zinc-400">—</span>
    @endif

    @if ($isDockerInternalPath)
        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{ $mountHint }}</flux:text>
    @endif
</div>
