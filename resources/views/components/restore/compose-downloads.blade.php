@props(['restore', 'entries'])

@if (count($entries) > 0)
    <div class="mt-2" data-test="compose-downloads">
        @foreach ($entries as $entry)
            <div>
                <span>{{ $entry['project'] }}</span>
                @foreach ($entry['files'] as $file)
                    <flux:button variant="ghost" size="xs" wire:click="downloadCompose({{ $restore->id }}, @js($entry['project']), @js($file))" data-test="download-compose" class="text-blue-600 dark:text-blue-400 hover:text-blue-700 dark:hover:text-blue-300">{{ __('Download :file', ['file' => $file]) }}</flux:button>
                @endforeach
                @if ($entry['has_env'])
                    <flux:button variant="ghost" size="xs" wire:click="downloadEnv({{ $restore->id }}, @js($entry['project']))" data-test="download-env" class="text-blue-600 dark:text-blue-400 hover:text-blue-700 dark:hover:text-blue-300">{{ __('Download .env') }}</flux:button>
                @endif
            </div>
        @endforeach
        <flux:text size="sm" class="text-zinc-500">{{ __('Named docker volumes are left as-is and need manual handling.') }}</flux:text>
    </div>
@endif
