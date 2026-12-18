@props(['restore', 'applications', 'restoredPaths', 'stackEntries' => []])

@if ($restore->status === App\Enums\RestoreStatus::COMPLETED && $restore->target_path)
    @php
        $stackEntries = is_array($stackEntries) ? $stackEntries : [];
        $isCoveredByStack = function ($app) use ($stackEntries): bool {
            $appProject = (string) ($app->compose_project ?? '');
            $appWorkingDir = is_string($app->compose_working_dir) ? $app->compose_working_dir : null;

            foreach ($stackEntries as $entry) {
                $project = (string) ($entry['project'] ?? '');
                $workingDir = is_string($entry['working_dir'] ?? null) ? $entry['working_dir'] : null;

                if (\App\Models\ComposeStack::keyFor($appProject, $appWorkingDir) === \App\Models\ComposeStack::keyFor($project, $workingDir)) {
                    return true;
                }
            }

            return false;
        };
    @endphp

    @if ($applications->isNotEmpty() || $stackEntries !== [])
        <div class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
            <flux:text size="sm" class="font-medium text-zinc-900 dark:text-zinc-100 mb-2">
                {{ __('Relaunch command') }}
            </flux:text>

            @foreach ($stackEntries as $entry)
                @php
                    $label = (string) ($entry['label'] ?? 'unknown-compose-project');
                    $command = (string) ($entry['command'] ?? '');
                @endphp
                <div class="mb-3 last:mb-0">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-1">
                        <flux:text size="sm" class="min-w-0 break-all font-medium text-zinc-700 dark:text-zinc-300">
                            {{ $label }}
                        </flux:text>
                        <flux:button variant="ghost" size="xs" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($command)); copied = true; setTimeout(() => copied = false, 2000)" class="shrink-0 text-[var(--color-access-blue)]" aria-label="{{ __('Copy stack relaunch command for') }} {{ $label }}" data-test="copy-stack-relaunch-command"> <flux:icon.clipboard-document x-show="!copied" variant="mini" class="size-4" />
                            <flux:icon.clipboard-document-check x-show="copied" variant="mini" class="size-4 text-recovery-teal" />
                        </flux:button>
                    </div>
                    <div class="rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm dark:bg-zinc-800 overflow-x-auto whitespace-nowrap">
                        {{ $command }}
                    </div>
                    <flux:text size="sm" class="mt-1 text-zinc-500">
                        {{ __('Download the compose files below into one directory on the server, then run this command from that directory.') }}
                    </flux:text>
                </div>
            @endforeach

            @foreach ($applications as $app)
                @continue($isCoveredByStack($app))
                @php
                    $command = app(\App\Support\RestoreRelaunchCommandBuilder::class)->build($restore->target_path, $app, $app->storageItems()->whereNotNull('host_path')->get(), $restoredPaths, $restore->backup);
                @endphp
                <div class="mb-3 last:mb-0">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-1">
                        <flux:text size="sm" class="min-w-0 break-all font-medium text-zinc-700 dark:text-zinc-300">
                            {{ $app->displayName() }} ({{ $app->image }})
                        </flux:text>
                        <flux:button variant="ghost" size="xs" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($command)); copied = true; setTimeout(() => copied = false, 2000)" class="shrink-0 text-[var(--color-access-blue)]" aria-label="{{ __('Copy relaunch command for') }} {{ $app->displayName() }}" data-test="copy-relaunch-command"> <flux:icon.clipboard-document x-show="!copied" variant="mini" class="size-4" />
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
