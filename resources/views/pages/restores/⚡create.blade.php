<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Livewire\Restore\FileBrowser;
use App\Models\Application;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Restore\RestoreRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Restore')] class extends Component {
    public ?int $serverId = null;
    public ?int $backupId = null;
    public bool $restoreDatabases = false;
    public bool $restorePersistent = true;
    public bool $showConfirmModal = false;
    public bool $showBrowseModal = false;
    /** @var list<string> */
    public array $selectedBrowsePaths = [];
    public bool $restoreBarDismissed = false;

    /**
     * The authenticated user's servers that have at least one restorable
     * backup, ordered by name.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function allServers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->whereHas('backups', fn($q) => $q->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id'))
            ->with('backups')
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Completed backups for the selected server that have a snapshot id,
     * latest first.
     *
     * @return Collection<int, Backup>
     */
    #[Computed]
    public function backups(): Collection
    {
        if ($this->selectedServer === null) {
            return collect();
        }

        return Backup::query()->where('server_id', $this->selectedServer->id)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('destination', fn($query) => $query->where('user_id', Auth::id()))->with('destination')->orderByDesc('id')->get();
    }

    #[Computed]
    public function selectedServer(): ?Server
    {
        if ($this->serverId === null) {
            return null;
        }

        return $this->servers->firstWhere('id', $this->serverId);
    }

    #[Computed]
    public function selectedBackup(): ?Backup
    {
        if ($this->backupId === null) {
            return null;
        }

        return $this->backups->firstWhere('id', $this->backupId);
    }

    /**
     * Whether the selected backup actually contains DB dumps in its snapshot.
     * The Database component is enabled only when a dump exists.
     */
    #[Computed]
    public function backupHasDumps(): bool
    {
        $backup = $this->selectedBackup;

        return $backup !== null && is_array($backup->manifest['db_dumps'] ?? null) && count($backup->manifest['db_dumps']) > 0;
    }

    /**
     * The target root the restore will land in. Shows the stable base
     * (base/server/backup) before the run is dispatched; the exact
     * deterministic path from RestoreRunner::buildTargetPath() requires
     * a persisted row ID which we only have after confirm.
     */
    #[Computed]
    public function targetPreview(): string
    {
        $selectedServer = $this->selectedServer;
        $base = config('restore.base_dir');

        if ($selectedServer === null) {
            return $base;
        }

        return "{$base}/{$selectedServer->id}/" . ($this->backupId ?? '…');
    }

    public function updatedServerId(): void
    {
        $this->backupId = null;
        $this->restoreDatabases = false;
        $this->restorePersistent = true;
    }

    public function updatedBackupId(): void
    {
        $this->restoreDatabases = $this->backupHasDumps;
        $this->restorePersistent = true;
    }

    /**
     * D6: at most one QUEUED/RUNNING restore per server, scoped to owned servers.
     * Mirrors the partial unique indexes on restores (target_server_id when set,
     * else server_id).
     */
    #[Computed]
    public function serverHasActiveRestore(): bool
    {
        if ($this->selectedServer === null) {
            return false;
        }

        return Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn($query) => $query->whereHas('destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();
    }

    /**
     * Recent restores for the selected server, newest first.
     *
     * @return Collection<int, Restore>
     */
    #[Computed]
    public function recentRestores(): Collection
    {
        if ($this->selectedServer === null) {
            return collect();
        }

        return Restore::where('server_id', $this->selectedServer->id)->whereHas('backup', fn($query) => $query->whereHas('destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))->with('backup')->orderByDesc('id')->limit(10)->get();
    }

    public function downloadCompose(int $restoreId)
    {
        $restore = Restore::findOrFail($restoreId);
        abort_unless($restore->backup?->destination?->user_id === Auth::id(), 403);
        abort_unless($restore->status === RestoreStatus::COMPLETED, 403);

        $targetPath = (string) $restore->target_path;
        $hostPaths = $restore->backup?->server?->storageItems?->pluck('host_path')->filter()->values()->all() ?? [];
        $rewriter = new \App\Services\Restore\RestoreComposeRewriter($targetPath, $hostPaths);

        $backup = $restore->backup;
        $server = $backup?->server;
        $repoConfig = app(\App\Services\Backup\ResticRepository::class)->build($backup->destination);
        $env = $repoConfig['env'];
        $restic = app(\App\Services\Backup\ResticWrapper::class);

        $manifest = $backup->manifest ?? [];
        $composeEntries = $manifest['compose_files'] ?? [];
        $documents = [];
        foreach ($composeEntries as $entry) {
            foreach ($entry['files'] ?? [] as $filePath) {
                // restic dump of compose file from the backup snapshot
                $dumped = $restic->dump($server, (string) $backup->snapshot_id, (string) $filePath, $env);
                $documents[] = $rewriter->rewrite($dumped);
            }
        }
        $rewritten = implode("\n---\n", $documents);

        return response()->streamDownload(
            function () use ($rewritten): void {
                echo $rewritten;
            },
            'compose.yml',
            ['Content-Type' => 'text/yaml'],
        );
    }

    /**
     * Applications for the selected server that have an image and non-empty runtime_env.
     * Used for the Relaunch command section on COMPLETED restore rows.
     *
     * @return Collection<int, Application>
     */
    #[Computed]
    public function relaunchableApplications(): Collection
    {
        if ($this->selectedServer === null) {
            return collect();
        }

        return Application::where('server_id', $this->selectedServer->id)->whereNotNull('image')->whereNotNull('runtime_env')->whereRaw("runtime_env::text != '[]'")->get();
    }

    #[Computed]
    public function hasRunningRestore(): bool
    {
        if ($this->selectedServer === null) {
            return false;
        }

        $exists = Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn($query) => $query->whereHas('destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->exists();

        // Reset dismiss flag when no in-flight restore exists, so the bar
        // reappears automatically when a new restore starts.
        if (!$exists) {
            $this->restoreBarDismissed = false;
        }

        return $exists;
    }

    /**
     * Get the newest in-flight restore for the selected server.
     */
    #[Computed]
    public function newestInFlightRestore(): ?Restore
    {
        if ($this->selectedServer === null) {
            return null;
        }

        return Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn($query) => $query->whereHas('destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->latest('id')
            ->first();
    }

    /**
     * Validate the selection and open the confirmation modal.
     * The QUEUED Restore row is created at dispatch time in confirmRestore()
     * (create-at-dispatch), so an abandoned modal never leaves a row that
     * blocks re-dispatch via the partial unique index.
     */
    public function openConfirm(): void
    {
        $server = $this->selectedServer;
        $backup = $this->selectedBackup;

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->authorize('update', $server);

        // Reap orphaned QUEUED/RUNNING restores for this server BEFORE the
        // guard — a stranded row would otherwise refuse the very run that
        // could clear it.
        app(\App\Services\Restore\StaleInFlightRestoreReaper::class)->reap($server);

        if ($this->serverHasActiveRestore) {
            $this->dispatch('toast', text: 'A restore is already running for this server', variant: 'error');

            return;
        }

        // Validation differs by mode: browse selection (include_paths) vs component checkboxes
        if ($this->hasBrowseSelection) {
            // Browse mode: at least one path must be selected (enforced by FileBrowser cap)
            // No component checkbox validation needed
        } else {
            // Component mode: at least one component checkbox must be checked
            if (!$this->restoreDatabases && !$this->restorePersistent) {
                $this->dispatch('toast', text: 'Select at least one component to restore', variant: 'error');

                return;
            }

            if ($this->restoreDatabases && !$this->backupHasDumps) {
                $this->dispatch('toast', text: 'This backup contains no database dumps', variant: 'error');

                return;
            }
        }

        $this->showConfirmModal = true;
    }

    public function confirmRestore(AuditLogger $audit): void
    {
        $server = $this->selectedServer;
        $backup = $this->selectedBackup;

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->authorize('update', $server);

        // Re-validate the guard at dispatch time (create-at-dispatch)
        app(\App\Services\Restore\StaleInFlightRestoreReaper::class)->reap($server);

        if ($this->serverHasActiveRestore) {
            $this->dispatch('toast', text: 'A restore is already running for this server', variant: 'error');

            return;
        }

        // Validation differs by mode: browse selection (include_paths) vs component checkboxes
        if ($this->hasBrowseSelection) {
            // Browse mode: at least one path must be selected
            // (FileBrowser enforces cap server-side; empty array would be caught by runner)
        } else {
            // Component mode: at least one component checkbox must be checked
            if (!$this->restoreDatabases && !$this->restorePersistent) {
                $this->dispatch('toast', text: 'Select at least one component to restore', variant: 'error');

                return;
            }

            if ($this->restoreDatabases && !$this->backupHasDumps) {
                $this->dispatch('toast', text: 'This backup contains no database dumps', variant: 'error');

                return;
            }
        }

        // Create the QUEUED Restore row at dispatch moment
        $restore = Restore::create([
            'server_id' => $server->id,
            'backup_id' => $backup->id,
            'status' => RestoreStatus::QUEUED,
            'restore_databases' => $this->restoreDatabases,
            'restore_persistent' => $this->restorePersistent,
            'include_paths' => $this->hasBrowseSelection ? $this->selectedBrowsePaths : null,
        ]);

        $runner = app(RestoreRunner::class);
        $targetPath = $runner->buildTargetPath($restore);

        $restore->update(['target_path' => $targetPath]);

        RunRestoreJob::dispatch($restore->id);

        $audit->record(AuditAction::RESTORE_CREATE, AuditResult::SUCCESS, Restore::class, $restore->id, "Restore #{$restore->id} for {$server->name}", ['restore_id' => $restore->id, 'server_id' => $server->id, 'backup_id' => $restore->backup_id]);

        $this->dispatch('toast', text: 'Restore started — files land in a fresh folder, originals untouched', variant: 'success');

        $this->resetWizard();
    }

    /**
     * Cancel the confirmation modal without dispatching anything.
     * No staged row exists (create-at-dispatch), so just close the modal.
     */
    public function closeConfirm(): void
    {
        $this->showConfirmModal = false;
    }

    /**
     * Dismiss the sticky in-flight restore bar.
     */
    public function dismissRestoreBar(): void
    {
        $this->restoreBarDismissed = true;
    }

    public function getStatusColor(RestoreStatus $status): string
    {
        return match ($status) {
            RestoreStatus::QUEUED => 'gray',
            RestoreStatus::RUNNING => 'blue',
            RestoreStatus::COMPLETED => 'green',
            RestoreStatus::FAILED => 'red',
        };
    }

    #[Computed]
    public function hasBrowseSelection(): bool
    {
        return $this->selectedBrowsePaths !== [];
    }

    public function openBrowse(): void
    {
        $server = Server::query()->where('user_id', Auth::id())->where('id', $this->serverId)->first();

        $backup = null;
        if ($server !== null) {
            $backup = Backup::query()->where('server_id', $server->id)->where('id', $this->backupId)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('destination', fn($query) => $query->where('user_id', Auth::id()))->with('destination')->first();
        }

        // Authorize FIRST (16c) — even if null, the policy will deny
        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $this->showBrowseModal = true;
    }

    public function closeBrowse(): void
    {
        $this->showBrowseModal = false;
    }

    #[On('apply-selection')]
    public function applyBrowseSelection(array $paths): void
    {
        $server = Server::query()->where('user_id', Auth::id())->where('id', $this->serverId)->first();

        $backup = null;
        if ($server !== null) {
            $backup = Backup::query()->where('server_id', $server->id)->where('id', $this->backupId)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('destination', fn($query) => $query->where('user_id', Auth::id()))->with('destination')->first();
        }

        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        // Server-side cap on the carried payload: the FileBrowser already caps
        // per-path toggles, but the wizard must refuse an over-cap list on this
        // trust boundary too (a forged event or direct component-state write
        // never reaches the browse component's own guard).
        $maxSelected = (int) config('restore.browse_max_selected', 50);

        if (count($paths) > $maxSelected) {
            $this->dispatch('toast', text: "Selection limit of {$maxSelected} paths reached.", variant: 'error');

            return;
        }

        $this->selectedBrowsePaths = $paths;
        $this->showBrowseModal = false;

        // Applied selection switches the blade into browse mode via hasBrowseSelection;
        // checkboxes keep their values so clearing the selection restores the previous component intent.
    }

    public function clearBrowseSelection(): void
    {
        $this->selectedBrowsePaths = [];
    }

    private function resetWizard(): void
    {
        $this->showConfirmModal = false;
        $this->showBrowseModal = false;
        $this->selectedBrowsePaths = [];
        $this->backupId = null;
        $this->restoreDatabases = false;
        $this->restorePersistent = true;
    }
};
?>

<x-slot name="title">{{ __('Restore') }}</x-slot>

<section class="w-full">
    <div class="flex flex-col gap-6">
        <div>
            <flux:heading size="xl">{{ __('Restore backups') }}</flux:heading>
            <flux:subheading>
                {{ __('Select a backup, choose what to restore, and keep your running data untouched.') }}
            </flux:subheading>
        </div>

        @if ($this->allServers->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

                <flux:heading level="2" class="mt-4">{{ __('No servers yet') }}</flux:heading>

                <flux:text class="mt-2 max-w-sm">
                    {{ __('Connect a server and run a backup before you can restore.') }}
                </flux:text>

                <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                    <flux:icon.plus variant="mini" />
                    {{ __('Add your first server') }}
                </flux:button>
            </div>
        @elseif ($this->servers->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

                <flux:heading level="2" class="mt-4">{{ __('No restorable backups yet') }}</flux:heading>

                <flux:text class="mt-2 max-w-sm">
                    {{ __('Your servers are connected, but none has a completed backup yet. Once a backup completes, its restorable points appear here.') }}
                </flux:text>

                <flux:button :href="route('servers.index')" variant="primary" class="mt-6" wire:navigate data-test="view-servers">
                    <flux:icon.eye variant="mini" />
                    {{ __('View your servers') }}
                </flux:button>
            </div>
        @else
            {{-- In-flight restore sticky bar --}}
            <div wire:poll.3s class="contents">
                @if ($this->hasRunningRestore && !$this->restoreBarDismissed)
                    @php
                        $latestRestore = $this->newestInFlightRestore;
                        $label = '1 restore running for ' . $this->selectedServer->name;
                        $badgeLabel = $latestRestore ? strtoupper($latestRestore->status->value) : '';
                        $badgeColor = $latestRestore ? $this->getStatusColor($latestRestore->status) : 'zinc';
                    @endphp
                    <x-ops.in-flight variant="sticky" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :dismiss="'dismissRestoreBar'" data-test="restore-in-flight-bar">
                    </x-ops.in-flight>
                @endif
            </div>

            <flux:card>
                <div class="grid gap-6 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Server') }}</flux:label>
                        <flux:select wire:model.live="serverId" searchable data-test="restore-server-select">
                            <flux:select.option value="">—</flux:select.option>
                            @foreach ($this->servers as $serverOption)
                                <flux:select.option :value="$serverOption->id" :selected="$serverOption->id === (int) $this->serverId">
                                    {{ $serverOption->name }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Backup snapshot') }}</flux:label>
                        <flux:select wire:model.live="backupId" searchable data-test="restore-backup-select" :disabled="$this->serverId === null">
                            <flux:select.option value="">—</flux:select.option>
                            @foreach ($this->backups as $backupOption)
                                <flux:select.option :value="$backupOption->id">
                                    #{{ $backupOption->id }} · {{ $backupOption->created_at?->format('Y-m-d H:i') }} ·
                                    {{ \Illuminate\Support\Str::limit($backupOption->snapshot_id, 16) }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>
            </flux:card>

            @if ($this->selectedBackup !== null)
                <flux:card>
                    <flux:heading size="sm">{{ __('Choose what to restore') }}</flux:heading>

                    <div class="mt-4 grid gap-3 sm:grid-cols-3">
                        <div class="space-y-3">
                            @if ($this->hasBrowseSelection)
                                {{-- Browse mode: component checkboxes disabled with caption --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Database') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-500">
                                            {{ __('Specific files selected via file browser') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled />
                                </div>

                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Persistent files') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-500">
                                            {{ __('Specific files selected via file browser') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled />
                                </div>

                                {{-- Cache: deliberately unavailable/greyed out, never just an unchecked box --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 bg-zinc-50 p-3 opacity-60 dark:border-zinc-700 dark:bg-zinc-800/50">
                                    <div>
                                        <flux:text class="font-medium text-zinc-500 dark:text-zinc-400">
                                            {{ __('Cache') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-400">
                                            {{ __('Never backed up — excluded data is not a restore option') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled data-test="restore-component-cache" />
                                </div>

                                {{-- Browse selection summary + clear action --}}
                                <div class="mt-3 flex items-center justify-between gap-4 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 dark:border-blue-800 dark:bg-blue-900/30">
                                    <div class="flex items-center gap-3">
                                        <flux:icon.check-circle class="size-5 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                                        <div>
                                            <flux:text class="font-medium text-blue-800 dark:text-blue-200">
                                                {{ trans_choice(':count path selected|:count paths selected', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                            </flux:text>
                                            <flux:text size="sm" class="text-blue-700 dark:text-blue-300">
                                                {{ __('Click to change selection') }}
                                            </flux:text>
                                        </div>
                                    </div>
                                    <flux:button variant="ghost" size="xs" wire:click="clearBrowseSelection" icon="x-mark" aria-label="{{ __('Clear file selection and return to component mode') }}" data-test="browse-clear-selection-wizard" />
                                </div>
                            @else
                                {{-- Component mode: normal checkboxes --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Database') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-500">
                                            {{ $this->backupHasDumps ? __('Restores the pg_dump/mysqldump output from the snapshot') : __('This backup contains no database dumps') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox wire:model="restoreDatabases" :disabled="! $this->backupHasDumps" data-test="restore-component-databases" />
                                </div>

                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                                    <div>
                                        <flux:text class="font-medium">{{ __('Persistent files') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-500">
                                            {{ __('Every persistent path in the snapshot') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox wire:model="restorePersistent" data-test="restore-component-persistent" />
                                </div>

                                {{-- Cache: deliberately unavailable/greyed out, never just an unchecked box --}}
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 bg-zinc-50 p-3 opacity-60 dark:border-zinc-700 dark:bg-zinc-800/50">
                                    <div>
                                        <flux:text class="font-medium text-zinc-500 dark:text-zinc-400">
                                            {{ __('Cache') }}</flux:text>
                                        <flux:text size="sm" class="text-zinc-400">
                                            {{ __('Never backed up — excluded data is not a restore option') }}
                                        </flux:text>
                                    </div>
                                    <flux:checkbox disabled data-test="restore-component-cache" />
                                </div>

                                {{-- Browse files button --}}
                                <div class="mt-3">
                                    <flux:button variant="outline" wire:click="openBrowse" icon="folder-open" class="w-full" data-test="open-file-browser">
                                        {{ __('Browse files…') }}
                                    </flux:button>
                                </div>
                            @endif
                        </div>

                        <flux:card class="sm:col-span-2">
                            <flux:heading size="sm">{{ __('Destination') }}</flux:heading>
                            <flux:text size="sm">
                                {{ __('Data always lands in a fresh folder; your running data is never overwritten.') }}
                            </flux:text>
                            <div class="mt-3 rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm dark:bg-zinc-800">
                                {{ $this->targetPreview }}<span class="text-zinc-400">/…</span>
                            </div>

                            <div class="mt-4 flex justify-end">
                                <flux:button variant="primary" wire:click="openConfirm" data-test="open-restore-confirm">
                                    {{ __('Review restore + destination') }}
                                </flux:button>
                            </div>
                        </flux:card>
                    </div>
                </flux:card>
            @endif

            <flux:card>
                <flux:heading size="sm">{{ __('Recent restores') }}</flux:heading>
                <div class="mt-3" @if ($this->hasRunningRestore) wire:poll.3s @endif data-test="restore-history">
                    @forelse ($this->recentRestores as $restore)
                        @if (in_array($restore->status, [RestoreStatus::QUEUED, RestoreStatus::RUNNING]))
                            <div wire:key="restore-{{ $restore->id }}">
                                <x-ops.in-flight variant="row" :label="'#' . $restore->id . ' · backup #' . $restore->backup_id" :badgeLabel="strtoupper($restore->status->value)" :badgeColor="$this->getStatusColor($restore->status)" data-test="restore-history-row">
                                    <flux:text size="sm" class="block truncate font-mono text-zinc-500">
                                        {{ $restore->target_path ?? '—' }}
                                    </flux:text>
                                </x-ops.in-flight>
                            </div>
                        @else
                            <div wire:key="restore-{{ $restore->id }}" class="flex items-center justify-between gap-4 border-b border-zinc-100 py-2 last:border-0 dark:border-zinc-800">
                                <div class="min-w-0">
                                    <flux:text class="font-medium">
                                        #{{ $restore->id }} · backup #{{ $restore->backup_id }}
                                        <flux:badge :color="$this->getStatusColor($restore->status)" class="ml-2">
                                            {{ strtoupper($restore->status->value) }}
                                        </flux:badge>
                                    </flux:text>
                                    <flux:text size="sm" class="block truncate font-mono text-zinc-500">
                                        {{ $restore->target_path ?? '—' }}
                                    </flux:text>
                                    @if ($restore->status === RestoreStatus::FAILED && $restore->error)
                                        <flux:text size="sm" class="block truncate text-red-600 dark:text-red-400">
                                            {{ $restore->error }}
                                        </flux:text>
                                    @endif
                                    @if ($restore->status === RestoreStatus::COMPLETED)
                                        <div class="mt-2">
                                            <flux:button variant="ghost" size="xs" wire:click="downloadCompose({{ $restore->id }})" data-test="download-compose" class="text-blue-600 dark:text-blue-400 hover:text-blue-700 dark:hover:text-blue-300">Download compose</flux:button>
                                            <flux:text size="sm" class="text-zinc-500">Named docker volumes are left as-is and need manual handling.</flux:text>
                                        </div>
                                    @endif
                                </div>
                                <flux:text size="sm" class="shrink-0 text-zinc-500">
                                    {{ $restore->started_at?->diffForHumans() ?? 'queued' }}
                                </flux:text>
                            </div>

                            {{-- Relaunch command section for COMPLETED restores --}}
                            @if ($restore->status === RestoreStatus::COMPLETED && $restore->target_path)
                                @if ($this->relaunchableApplications->isNotEmpty())
                                    <div class="mt-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                                        <flux:text size="sm" class="font-medium text-zinc-900 dark:text-zinc-100 mb-2">
                                            {{ __('Relaunch command') }}
                                        </flux:text>
                                        @foreach ($this->relaunchableApplications as $app)
                                            @php
                                                $restoredPaths = [];
                                                if ($restore->backup && $restore->backup->plan) {
                                                    $restoredPaths = $restore->backup->plan->items()->where('included', true)->with('storageItem')->get()->map(fn($item) => $item->storageItem?->host_path)->filter(fn($path): bool => $path !== null)->values()->all();
                                                }
                                                $command = app(\App\Support\RestoreRelaunchCommandBuilder::class)->build($restore->target_path, $app, $app->storageItems()->whereNotNull('host_path')->get(), $restoredPaths);
                                            @endphp
                                            <div class="mb-3 last:mb-0">
                                                <div class="flex items-center justify-between gap-2 mb-1">
                                                    <flux:text size="sm" class="font-medium text-zinc-700 dark:text-zinc-300">
                                                        {{ $app->name }} ({{ $app->image }})
                                                    </flux:text>
                                                    <flux:button variant="ghost" size="xs" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($command)); copied = true; setTimeout(() => copied = false, 2000)" class="text-blue-600 dark:text-blue-400 hover:text-blue-700 dark:hover:text-blue-300" aria-label="{{ __('Copy relaunch command for') }} {{ $app->name }}" data-test="copy-relaunch-command">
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
                        @endif
                    @empty
                        <flux:text size="sm" class="text-zinc-500">{{ __('No restores for this server yet.') }}
                        </flux:text>
                    @endforelse
                </div>
            </flux:card>
        @endif

        {{-- Destination confirmation --}}
        <flux:modal name="restore-confirm" wire:model="showConfirmModal" @close="closeConfirm" class="max-w-lg">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Restore into a fresh location?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('The snapshot will be restored into a NEW folder on the server. Nothing at the original paths is touched — restore is designed so a bad restore cannot destroy your working data.') }}
                    </flux:subheading>
                </div>

                @if ($this->showConfirmModal)
                    @if ($this->hasBrowseSelection)
                        <div class="space-y-4">
                            <div>
                                <flux:label>{{ __('Selected paths') }}</flux:label>
                                <flux:text class="font-medium">
                                    {{ trans_choice(':count path|:count paths', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                </flux:text>
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach (array_slice($this->selectedBrowsePaths, 0, 3) as $path)
                                        <span class="inline-flex items-center rounded bg-zinc-100 px-2 py-0.5 text-xs font-mono text-zinc-900 dark:bg-zinc-800 dark:text-zinc-100">
                                            {{ Str::limit($path, 40) }}
                                        </span>
                                    @endforeach
                                    @if (count($this->selectedBrowsePaths) > 3)
                                        <span class="inline-flex items-center rounded bg-zinc-100 px-2 py-0.5 text-xs text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                                            {{ __('and :count more', ['count' => count($this->selectedBrowsePaths) - 3]) }}
                                        </span>
                                    @endif
                                </div>
                            </div>

                            <div>
                                <flux:label>{{ __('Restore destination') }}</flux:label>
                                <div class="rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm break-all dark:bg-zinc-800">
                                    {{ $this->targetPreview }}
                                </div>
                                <flux:text size="sm" class="mt-2">
                                    {{ __('A fresh numbered folder under this base is created for this run.') }}
                                </flux:text>
                            </div>

                            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-900/30">
                                <flux:text size="sm" class="text-amber-800 dark:text-amber-200">
                                    {{ __('Parent folders of selected paths are included in the restored tree (restic materializes the parent chain).') }}
                                </flux:text>
                            </div>
                        </div>
                    @else
                        <div>
                            <flux:label>{{ __('Restore destination') }}</flux:label>
                            <div class="rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm break-all dark:bg-zinc-800">
                                {{ $this->targetPreview }}
                            </div>
                            <flux:text size="sm" class="mt-2">
                                {{ __('A fresh numbered folder under this base is created for this run.') }}
                            </flux:text>
                        </div>
                    @endif

                    <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                        <flux:button variant="filled" wire:click="closeConfirm">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="primary" wire:click="confirmRestore" data-test="confirm-restore">
                            {{ __('Start restore') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        </flux:modal>

        {{-- File browser modal --}}
        <flux:modal name="restore-browse" wire:model="showBrowseModal" @close="closeBrowse" class="max-w-4xl max-h-[85vh]">
            @if ($this->showBrowseModal && $this->selectedServer !== null && $this->selectedBackup !== null)
                <livewire:restore.file-browser :serverId="$this->selectedServer->id" :backupId="$this->selectedBackup->id" :selectedPaths="$this->selectedBrowsePaths" />
            @endif
        </flux:modal>
    </div>
</section>
