@props(['restore', 'applications', 'restoredPaths'])

@if ($restore->status === App\Enums\RestoreStatus::COMPLETED && $restore->target_path)
    @if ($applications->isNotEmpty())
        <div class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
            <flux:text size="sm" class="font-medium text-zinc-900 dark:text-zinc-100 mb-2">
                {{ __('Relaunch command') }}
            </flux:text>
            @foreach ($applications as $app)
                @php
                    $command = app(\App\Support\RestoreRelaunchCommandBuilder::class)->build($restore->target_path, $app, $app->storageItems()->whereNotNull('host_path')->get(), $restoredPaths);
                @endphp
                <div class="mb-3 last:mb-0">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-1">
                        <flux:text size="sm" class="min-w-0 break-all font-medium text-zinc-700 dark:text-zinc-300">
                            {{ $app->name }} ({{ $app->image }})
                        </flux:text>
                        <flux:button variant="ghost" size="xs" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($command)); copied = true; setTimeout(() => copied = false, 2000)" class="shrink-0 text-blue-600 dark:text-blue-400 hover:text-blue-700 dark:hover:text-blue-300" aria-label="{{ __('Copy relaunch command for') }} {{ $app->name }}" data-test="copy-relaunch-command">
                            <flux:icon.clipboard-document x-show="!copied" variant="mini" class="size-4" />
                            <flux:icon.clipboard-document-check x-show="copied" variant="mini" class="size-4 text-recovery-teal" />
                        </flux:button>
                    </div>
                    <div class="rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm dark:bg-zinc-800 overflow-x-auto whitespace-nowrap">
                        {{ $command }}
                    </div>
                </div>
            @endforeach
        </div>
    @else
        <div class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
            <flux:text size="sm" class="text-zinc-500">
                {{ __('No captured runtime env — run discovery first') }}
            </flux:text>
        </div>
    @endif
@endif
