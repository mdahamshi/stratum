@props(['restore', 'entries', 'labels' => [], 'warnings' => [], 'deployAfterRestore' => false])

@if (count($entries) > 0)
    <div class="mt-2" data-test="compose-downloads">
        @foreach ($entries as $entry)
            <div>
                <span>{{ $labels[$entry['project']] ?? 'unknown-compose-project' }}</span>
                @foreach ($entry['files'] as $file)
                    <x-row-action icon="arrow-down-tray" wire:click="downloadCompose({{ $restore->id }}, @js($entry['project']), @js($file))" data-test="download-compose">{{ __('Download :file', ['file' => $file]) }}</x-row-action>
                @endforeach
                @if ($entry['has_env'])
                    <x-row-action icon="arrow-down-tray" wire:click="downloadEnv({{ $restore->id }}, @js($entry['project']))" data-test="download-env">{{ __('Download .env') }}</x-row-action>
                @endif
                @foreach ($warnings as $warningGroup)
                    @if (($warningGroup['project'] ?? null) === ($entry['project'] ?? null))
                        @foreach (($warningGroup['warnings'] ?? []) as $warning)
                            <flux:text size="sm" class="text-zinc-500" data-test="compose-warning">{{ $warning }}</flux:text>
                        @endforeach
                    @endif
                @endforeach
            </div>
        @endforeach
        <flux:text size="sm" class="text-zinc-500">
            @if ($deployAfterRestore)
                {{ __('Named docker volumes are remapped, database dumps are imported, and data is moved to the deploy root.') }}
            @else
                {{ __('Compose files are rewritten against the restored tree — bind and named volumes mount from the restored copy; volumes that were not restored mount empty. Relaunching is manual — no automatic deploy.') }}
            @endif
        </flux:text>
    </div>
@endif
