@props(['restore', 'entries', 'labels' => [], 'deployAfterRestore' => false])

@if (count($entries) > 0)
    <div class="mt-2" data-test="compose-downloads">
        @foreach ($entries as $entry)
            <div>
                <span>{{ $labels[$entry['project']] ?? 'unknown-compose-project' }}</span>
                @foreach ($entry['files'] as $file)
                    <flux:button size="sm" variant="outline" icon="arrow-down-tray" wire:click="downloadCompose({{ $restore->id }}, @js($entry['project']), @js($file))" data-test="download-compose" class="row-action">{{ __('Download :file', ['file' => $file]) }}</flux:button>
                @endforeach
                @if ($entry['has_env'])
                    <flux:button size="sm" variant="outline" icon="arrow-down-tray" wire:click="downloadEnv({{ $restore->id }}, @js($entry['project']))" data-test="download-env" class="row-action">{{ __('Download .env') }}</flux:button>
                @endif
            </div>
        @endforeach
        <flux:text size="sm" class="text-zinc-500">
            @if ($deployAfterRestore)
                {{ __('Named docker volumes are remapped, database dumps are imported, and data is moved to the deploy root.') }}
            @else
                {{ __('Named docker volumes are left as-is and need manual handling.') }}
            @endif
        </flux:text>
    </div>
@endif
