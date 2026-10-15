<div class="w-full relative" wire:loading.class="opacity-50 pointer-events-none" wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot">
    {{-- Full-coverage frosted scrim over the entire browser --}}
    <div
        wire:loading
        wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"
        class="absolute inset-0 bg-white/70 dark:bg-zinc-900/70 backdrop-blur-sm pointer-events-auto"
        data-test="browse-loading-state"
        aria-hidden="true"
    ></div>

    {{-- Breadcrumb: one crumb per click, current level is not a link --}}
    <nav
        class="mb-4 flex flex-wrap items-center gap-1 text-sm"
        aria-label="{{ __('Directory breadcrumb') }}"
        wire:loading.class="opacity-50 pointer-events-none"
        wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"
    >
        @foreach ($this->breadcrumbs as $index => $crumb)
            @if ($index > 0)
                <flux:icon.chevron-right class="size-4 text-zinc-400 dark:text-zinc-500" aria-hidden="true" />
            @endif

            @if ($index === array_key_last($this->breadcrumbs))
                <span class="px-1 py-0.5 font-medium text-zinc-900 dark:text-zinc-100">{{ $crumb['name'] }}</span>
            @else
                <button
                    type="button"
                    wire:click="navigateToBreadcrumb(@js($crumb['path']))"
                    class="rounded px-1 py-0.5 text-zinc-600 transition-colors hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                    aria-label="{{ __('Navigate to :name', ['name' => $crumb['name']]) }}"
                    wire:loading.attr="disabled"
                    wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"
                >
                    {{ $crumb['name'] }}
                </button>
            @endif
        @endforeach
    </nav>

    {{-- Truncated flag: name the cap so the notice is actionable --}}
    @if ($listing['truncated'])
        <div
            class="mb-3 flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-900/30"
            role="status"
            data-test="browse-truncated-notice"
        >
            <flux:icon.exclamation-triangle class="size-5 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
            <flux:text size="sm" class="text-amber-800 dark:text-amber-200">
                {{ __('Listing truncated at the :cap-entry cap — not every item in this directory is shown.', ['cap' => config('restore.browse_max_entries')]) }}
            </flux:text>
        </div>
    @endif

    {{-- Error state: distinct from the empty state --}}
    @if ($error !== null)
        <div
            class="mb-4 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-900/30"
            role="alert"
            data-test="browse-error-state"
        >
            <flux:icon.x-circle class="mt-0.5 size-5 shrink-0 text-red-600 dark:text-red-400" aria-hidden="true" />
            <div>
                <flux:text class="font-medium text-red-800 dark:text-red-200">{{ $error }}</flux:text>
                <flux:text size="sm" class="text-red-700 dark:text-red-300">
                    {{ __('The directory could not be loaded. Try navigating to a different path.') }}
                </flux:text>
            </div>
        </div>
    @endif

    {{-- Selection summary + clear action + apply action --}}
    @if ($this->selectionCount > 0)
        <div
            class="mb-4 flex items-center justify-between gap-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 dark:border-blue-800 dark:bg-blue-900/30"
            data-test="browse-selection-summary"
        >
            <div class="flex items-center gap-3">
                <flux:icon.check-circle class="size-5 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                <div>
                    <flux:text class="font-medium text-blue-800 dark:text-blue-200">
                        {{ trans_choice(':count path selected|:count paths selected', $this->selectionCount, ['count' => $this->selectionCount]) }}
                    </flux:text>
                    <flux:text size="sm" class="text-blue-700 dark:text-blue-300">
                        {{ __('Maximum :max', ['max' => $this->maxSelection]) }}
                    </flux:text>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <flux:button
                    variant="ghost"
                    size="xs"
                    wire:click="clearSelection"
                    icon="x-mark"
                    aria-label="{{ __('Clear all selections') }}"
                    data-test="browse-clear-selection"
                />
                <flux:button
                    variant="primary"
                    size="xs"
                    wire:click="applySelection"
                    icon="check"
                    aria-label="{{ __('Apply selection and close') }}"
                    data-test="browse-apply-selection"
                >
                    {{ __('Apply') }}
                </flux:button>
            </div>
        </div>
    @endif

    {{-- Listing panel --}}
    <div class="relative">
        @if ($error === null && ! $hasListed)
                {{-- Neutral state: nothing browsed yet --}}
                <div class="flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700" data-test="browse-initial-state">
                    <flux:icon.folder-open class="size-10 text-zinc-400 dark:text-zinc-500" aria-hidden="true" />
                    <flux:heading level="3" class="mt-4 text-zinc-900 dark:text-zinc-100">{{ __('Browse the snapshot') }}</flux:heading>
                    <flux:text class="mt-1 max-w-sm text-zinc-500 dark:text-zinc-400">
                        {{ __('Open the snapshot root and pick the files or folders you want to restore.') }}
                    </flux:text>
                    <flux:button variant="primary" class="mt-6" wire:click="navigateToRoot" icon="folder-open" data-test="browse-root">
                        {{ __('Browse snapshot root') }}
                    </flux:button>
                </div>
            @elseif ($error === null && empty($listing['entries']))
                {{-- Empty directory state --}}
                <div class="flex flex-col items-center justify-center rounded-xl border border-zinc-200 bg-white px-6 py-16 text-center dark:border-zinc-700 dark:bg-zinc-800" data-test="browse-empty-state">
                    <flux:icon.folder class="size-12 text-zinc-300 dark:text-zinc-600" aria-hidden="true" />
                    <flux:heading level="3" class="mt-4 text-zinc-900 dark:text-zinc-100">{{ __('This directory is empty') }}</flux:heading>
                    <flux:text size="sm" class="mt-1 text-zinc-500 dark:text-zinc-400">
                        {{ __('No files or subdirectories were found here.') }}
                    </flux:text>
                    <flux:button variant="filled" class="mt-6" wire:click="navigateToRoot" icon="arrow-uturn-left">
                        {{ __('Back to root') }}
                    </flux:button>
                </div>
            @elseif ($error === null)
                {{-- Directory listing --}}
                <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column class="w-10">
                                <input
                                    type="checkbox"
                                    wire:click="toggleSelectAll"
                                    @checked($this->selectAll)
                                    class="size-4 rounded border-zinc-300 text-blue-600 focus:ring-blue-500 dark:border-zinc-600 dark:bg-zinc-700"
                                    aria-label="{{ __('Select all entries') }}"
                                    data-test="browse-select-all"
                                >
                            </flux:table.column>
                            <flux:table.column>{{ __('Name') }}</flux:table.column>
                            <flux:table.column>{{ __('Type') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                            <flux:table.column>{{ __('Modified') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($listing['entries'] as $entry)
                                <flux:table.row :key="$entry['path']">
                                    <flux:table.cell>
                                        <input
                                            type="checkbox"
                                            wire:click="toggleSelection(@js($entry['path']))"
                                            @checked(in_array($entry['path'], $selectedPaths, true))
                                            class="size-4 rounded border-zinc-300 text-blue-600 focus:ring-blue-500 dark:border-zinc-600 dark:bg-zinc-700"
                                            aria-label="{{ __('Select :name', ['name' => $entry['name']]) }}"
                                        >
                                    </flux:table.cell>

                                    <flux:table.cell variant="strong">
                                        @if ($entry['type'] === 'dir')
                                            <button
                                                type="button"
                                                wire:click="browseDirectory(@js($entry['path']))"
                                                class="flex items-center gap-2 font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300"
                                                aria-label="{{ __('Open :name', ['name' => $entry['name']]) }}"
                                            >
                                                <flux:icon.folder class="size-5" aria-hidden="true" />
                                                {{ $entry['name'] }}
                                            </button>
                                        @else
                                            <span class="flex items-center gap-2 text-zinc-900 dark:text-zinc-100">
                                                <flux:icon.document class="size-5 text-zinc-400 dark:text-zinc-500" aria-hidden="true" />
                                                {{ $entry['name'] }}
                                            </span>
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        @if ($entry['type'] === 'dir')
                                            <flux:badge color="blue" size="sm">{{ __('Directory') }}</flux:badge>
                                        @else
                                            <flux:badge color="zinc" size="sm">{{ __('File') }}</flux:badge>
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell align="end" class="font-mono text-sm">
                                        {{ $this->formatSize($entry['size']) }}
                                    </flux:table.cell>

                                    <flux:table.cell class="text-sm">
                                        {{ $this->formatMtime($entry['mtime']) }}
                                    </flux:table.cell>

                                    <flux:table.cell align="end">
                                        @if ($entry['type'] === 'dir')
                                            <flux:button
                                                variant="ghost"
                                                size="xs"
                                                wire:click="browseDirectory(@js($entry['path']))"
                                                icon="arrow-right"
                                                aria-label="{{ __('Open :name', ['name' => $entry['name']]) }}"
                                            />
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
    </div>

    {{-- Viewport-centered loading indicator chip --}}
    <div
        wire:loading
        wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"
        class="fixed inset-0 flex items-center justify-center pointer-events-none z-[99]"
        aria-live="polite"
        aria-hidden="false"
    >
        <div class="flex flex-col items-center gap-3 rounded-lg bg-white px-6 py-4 shadow-xl ring-1 ring-zinc-900/10 dark:bg-zinc-800 dark:ring-white/10">
            <flux:icon.arrow-path class="size-8 animate-spin text-blue-600 dark:text-blue-400" aria-hidden="true" />
            <flux:text class="text-zinc-900 dark:text-zinc-100">{{ __('Loading directory…') }}</flux:text>
        </div>
    </div>
</div>
