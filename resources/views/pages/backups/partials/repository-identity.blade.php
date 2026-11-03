{{--
    Repository identity rows shared by the destructive modals.

    Renders the server name and repository path so every modal that names a
    repository target reads the same way. `$repository` is the BackupRepository
    (or null); `$testPrefix` drives the `data-test` hooks (`<prefix>-server`,
    `<prefix>-path`).
--}}
<div class="space-y-1">
    <div data-test="{{ $testPrefix ?? '' }}-server">{{ __('Server') }}: {{ ($repository ?? null)?->server?->name }}</div>
    <div class="font-mono text-xs break-all" data-test="{{ $testPrefix ?? '' }}-path">{{ __('Repository path') }}: {{ ($repository ?? null)?->path }}</div>
</div>
