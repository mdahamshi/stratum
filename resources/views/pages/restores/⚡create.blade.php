<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Livewire\Concerns\ProvidesRestoreArtifacts;
use App\Livewire\Restore\FileBrowser;
use App\Models\Application;
use App\Models\Backup;
use App\Models\ComposeStack;
use App\Models\Restore;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Restore\AppRestorePathResolver;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Services\Restore\RestoreRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Restore')] class extends Component {
    use ProvidesRestoreArtifacts;
    public ?int $serverId = null;
    public ?int $backupId = null;
    #[Url(as: 'restore', history: true)]
    public ?int $restoreId = null;
    public bool $restoreDatabases = false;
    public bool $restorePersistent = true;
    public bool $showConfirmModal = false;
    public bool $showBrowseModal = false;
    /** @var list<string> */
    public array $selectedBrowsePaths = [];
    /** @var list<string> */
    public array $pickedStackHandles = [];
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

        return Backup::query()->where('server_id', $this->selectedServer->id)->restorable()->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn($query) => $query->where('user_id', Auth::id()))->with('repository.destination')->orderByDesc('id')->get();
    }

    /**
     * Non-archived applications on the selected server whose data exists in
     * the selected backup snapshot, grouped by compose stack.
     *
     * Null-project apps are individual groups (never merged into one null pile).
     *
     * @return list<array{handle: string, display_name: string, path_count: int, application_ids: list<int>}>
     */
    #[Computed]
    public function stacksInBackup(): array
    {
        $backup = $this->selectedBackup;
        $server = $this->selectedServer;

        if ($backup === null || $server === null) {
            return [];
        }

        $applications = Application::query()
            ->where('server_id', $server->id)
            ->whereNull('archived_at')
            ->with('storageItems')
            ->orderBy('id')
            ->get();

        if ($applications->isEmpty()) {
            return [];
        }

        /** @var array<string, list<Application>> $groups */
        $groups = [];
        foreach ($applications as $application) {
            $groupKey = $application->compose_project !== null
                ? ComposeStack::keyFor($application->compose_project, $application->compose_working_dir)
                : 'app-'.$application->id;

            $groups[$groupKey][] = $application;
        }

        $stackRows = ComposeStack::query()
            ->where('server_id', $server->id)
            ->get()
            ->keyBy(fn (ComposeStack $stack): string => ComposeStack::keyFor($stack->compose_project, $stack->compose_working_dir));

        $resolver = app(AppRestorePathResolver::class);
        $entries = [];

        foreach ($groups as $groupKey => $groupApps) {
            $derived = $resolver->resolve($backup, $groupApps);

            if ($derived === []) {
                continue;
            }

            $first = $groupApps[0];
            $isStandalone = $first->compose_project === null;

            if ($isStandalone) {
                $displayName = $first->displayName();
            } else {
                $stackRow = $stackRows->get($groupKey);
                $displayName = is_string($stackRow?->name_override) && $stackRow->name_override !== ''
                    ? $stackRow->name_override
                    : (ApplicationNaming::projectLabels($server->id, ApplicationNaming::factsFor(collect($groupApps)))[$first->compose_project] ?? $first->compose_project);
            }

            $entries[] = [
                'handle' => md5($groupKey),
                'display_name' => $displayName,
                'path_count' => count($derived),
                'application_ids' => array_map(static fn (Application $app): int => (int) $app->id, $groupApps),
            ];
        }

        usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']));

        return $entries;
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
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
    }

    public function updatedBackupId(): void
    {
        $this->restoreDatabases = $this->backupHasDumps;
        $this->restorePersistent = true;
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
    }

    public function mount(): void
    {
        if ($this->restoreId === null) {
            return;
        }

        $restore = Restore::query()->whereKey($this->restoreId)->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))->first();

        if (!$restore instanceof Restore) {
            $this->restoreId = null;

            return;
        }

        try {
            $this->authorize('view', $restore);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->restoreId = null;

            return;
        }

        $this->serverId = $restore->server_id;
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
            ->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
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

        $restores = Restore::where('server_id', $this->selectedServer->id)
            ->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->with(['backup', 'deployments'])
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($this->restoreId !== null) {
            $deepLinked = Restore::query()
                ->whereKey($this->restoreId)
                ->where('server_id', $this->selectedServer->id)
                ->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
                ->with(['backup', 'deployments'])
                ->first();

            if ($deepLinked instanceof Restore && !$restores->contains('id', $deepLinked->id)) {
                $restores = $restores->push($deepLinked)->sortByDesc('id')->values();
            }
        }

        return $restores;
    }

    #[Computed]
    public function hasRunningRestore(): bool
    {
        if ($this->selectedServer === null) {
            return false;
        }

        $exists = Restore::executingOn($this->selectedServer)
            ->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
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
            ->whereHas('backup', fn($query) => $query->whereHas('repository.destination', fn($destQuery) => $destQuery->where('user_id', Auth::id())))
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->orderByRaw("case when status = 'running' then 0 else 1 end")
            ->orderByRaw('started_at desc nulls last')
            ->orderByDesc('id')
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
            $backup = Backup::query()->where('server_id', $server->id)->restorable()->where('id', $this->backupId)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn($query) => $query->where('user_id', Auth::id()))->with('repository.destination')->first();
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
            $backup = Backup::query()->where('server_id', $server->id)->restorable()->where('id', $this->backupId)->where('status', BackupStatus::COMPLETED)->whereNotNull('snapshot_id')->whereHas('repository.destination', fn($query) => $query->where('user_id', Auth::id()))->with('repository.destination')->first();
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
        $this->pickedStackHandles = [];
        $this->showBrowseModal = false;

        // Applied selection switches the blade into browse mode via hasBrowseSelection;
        // checkboxes keep their values so clearing the selection restores the previous component intent.
    }

    public function applyStackToggle(string $stackHandle): void
    {
        $server = Server::query()->where('user_id', Auth::id())->where('id', $this->serverId)->first();

        $backup = null;
        if ($server !== null) {
            $backup = Backup::query()
                ->where('server_id', $server->id)
                ->restorable()
                ->where('id', $this->backupId)
                ->where('status', BackupStatus::COMPLETED)
                ->whereNotNull('snapshot_id')
                ->whereHas('repository.destination', fn($query) => $query->where('user_id', Auth::id()))
                ->with('repository.destination')
                ->first();
        }

        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        if ($server === null || $backup === null) {
            $this->dispatch('toast', text: 'Select a server and a backup to restore', variant: 'error');

            return;
        }

        $entry = collect($this->stacksInBackup)->firstWhere('handle', $stackHandle);

        if (! is_array($entry)) {
            $this->dispatch('toast', text: 'Selected stack is not available for this backup', variant: 'error');

            return;
        }

        $isPicked = in_array($stackHandle, $this->pickedStackHandles, true);
        $nextHandles = $isPicked
            ? array_values(array_filter($this->pickedStackHandles, static fn (string $handle): bool => $handle !== $stackHandle))
            : [...$this->pickedStackHandles, $stackHandle];

        $union = $this->unionPathsForStackHandles($server, $backup, $nextHandles);

        if ($union === null) {
            $this->dispatch('toast', text: 'Selected stack is not available for this backup', variant: 'error');

            return;
        }

        $maxSelected = (int) config('restore.browse_max_selected', 50);

        if (count($union) > $maxSelected) {
            $this->dispatch('toast', text: "Selection limit of {$maxSelected} paths reached.", variant: 'error');

            return;
        }

        $this->pickedStackHandles = $nextHandles;
        $this->selectedBrowsePaths = $union;
        $this->showBrowseModal = false;
    }

    /**
     * @param  list<string>  $handles
     * @return list<string>|null
     */
    private function unionPathsForStackHandles(Server $server, Backup $backup, array $handles): ?array
    {
        if ($handles === []) {
            return [];
        }

        $stacksByHandle = collect($this->stacksInBackup)->keyBy('handle');
        $resolver = app(AppRestorePathResolver::class);
        $paths = [];

        foreach ($handles as $handle) {
            $entry = $stacksByHandle->get($handle);

            if (! is_array($entry)) {
                return null;
            }

            $apps = Application::query()
                ->whereIn('id', $entry['application_ids'])
                ->where('server_id', $server->id)
                ->whereNull('archived_at')
                ->with('storageItems')
                ->orderBy('id')
                ->get()
                ->all();

            if ($apps === []) {
                return null;
            }

            $derived = $resolver->resolve($backup, $apps);

            if ($derived === []) {
                return null;
            }

            foreach ($derived as $path) {
                $paths[$path] = true;
            }
        }

        $union = array_keys($paths);
        sort($union);

        return array_values($union);
    }

    public function clearBrowseSelection(): void
    {
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
    }

    private function resetWizard(): void
    {
        $this->showConfirmModal = false;
        $this->showBrowseModal = false;
        $this->selectedBrowsePaths = [];
        $this->pickedStackHandles = [];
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
                        $badgeLabel = $latestRestore ? $latestRestore->status->label() : '';
                        $badgeColor = $latestRestore ? $latestRestore->status->badgeColor() : 'zinc';
                    @endphp
                    <x-ops.in-flight variant="sticky" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$latestRestore?->progress_percent" :bytes-done="$latestRestore?->progress_bytes_done" :bytes-total="$latestRestore?->progress_total_bytes" :dismiss="'dismissRestoreBar'" data-test="restore-in-flight-bar">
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
                                    #{{ $backupOption->id }} · {{ \App\Support\LocalTime::format($backupOption->created_at) }} ·
                                    {{ \Illuminate\Support\Str::limit($backupOption->snapshot_id, 16) }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:field>
            </flux:card>

            @if ($this->selectedBackup !== null)
                <flux:card>
                    <flux:heading size="sm">{{ __('Choose what to restore') }}</flux:heading>

                    @if ($this->stacksInBackup !== [])
                        <div class="mt-4 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" data-test="apps-in-backup">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <flux:heading size="xs">{{ __('Apps in this backup') }}</flux:heading>
                                    <flux:text size="sm" class="text-zinc-500">
                                        {{ __('Pick a stack to fill the restore selection with its backed-up paths.') }}
                                    </flux:text>
                                </div>
                            </div>

                            <div class="mt-3 space-y-2">
                                @foreach ($this->stacksInBackup as $stack)
                                    @php
                                        $isSelectedStack = in_array($stack['handle'], $this->pickedStackHandles, true);
                                        $pathCount = (int) $stack['path_count'];
                                    @endphp
                                    <button
                                        type="button"
                                        wire:click="applyStackToggle('{{ $stack['handle'] }}')"
                                        wire:key="restore-stack-{{ $stack['handle'] }}"
                                        data-test="restore-stack-{{ $stack['handle'] }}"
                                        @class([
                                            'flex w-full items-center justify-between gap-4 rounded-lg border px-3 py-2 text-left transition',
                                            'border-blue-200 bg-blue-50 dark:border-blue-800 dark:bg-blue-900/30' => $isSelectedStack,
                                            'border-zinc-200 hover:border-zinc-300 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:border-zinc-600 dark:hover:bg-zinc-800/60' => ! $isSelectedStack,
                                        ])
                                        aria-pressed="{{ $isSelectedStack ? 'true' : 'false' }}"
                                    >
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <span class="truncate font-medium text-zinc-900 dark:text-zinc-100">{{ $stack['display_name'] }}</span>
                                                @if ($isSelectedStack)
                                                    <flux:icon.check-circle variant="mini" class="size-4 shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />
                                                @endif
                                            </div>
                                            <flux:text size="sm" class="text-zinc-500">
                                                {{ trans_choice(':count path|:count paths', $pathCount, ['count' => $pathCount]) }}
                                            </flux:text>
                                        </div>
                                        <span @class([
                                            'text-sm font-medium',
                                            'text-blue-700 dark:text-blue-300' => $isSelectedStack,
                                            'text-zinc-600 dark:text-zinc-300' => ! $isSelectedStack,
                                        ])>
                                            {{ $isSelectedStack ? __('Selected') : __('Use paths') }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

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
                                                @if ($this->pickedStackHandles !== [])
                                                    {{ trans_choice(':count stack|:count stacks', count($this->pickedStackHandles), ['count' => count($this->pickedStackHandles)]) }} · {{ trans_choice(':count path selected|:count paths selected', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                                @else
                                                    {{ trans_choice(':count path selected|:count paths selected', count($this->selectedBrowsePaths), ['count' => count($this->selectedBrowsePaths)]) }}
                                                @endif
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
                            <div class="mt-3 rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm dark:bg-zinc-800 break-all">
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
                            <div wire:key="restore-{{ $restore->id }}" @if ($this->restoreId === $restore->id) data-test="restore-highlight-{{ $restore->id }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })" class="ring-2 ring-access-blue dark:ring-access-blue" @endif>
                                <x-ops.in-flight variant="row" :label="'#' . $restore->id . ' · backup #' . $restore->backup_id" :badgeLabel="$restore->status->label()" :badgeColor="$restore->status->badgeColor()" :percent="$restore->progress_percent" :bytes-done="$restore->progress_bytes_done" :bytes-total="$restore->progress_total_bytes" data-test="restore-history-row">
                                    <div class="block truncate font-mono text-sm text-zinc-500">
                                        {{ $restore->target_path ?? '—' }}
                                    </div>
                                </x-ops.in-flight>
                            </div>
                        @else
                            <div wire:key="restore-{{ $restore->id }}" class="flex items-center justify-between gap-4 border-b border-zinc-100 py-2 last:border-0 dark:border-zinc-800 @if ($this->restoreId === $restore->id) ring-2 ring-access-blue dark:ring-access-blue @endif" @if ($this->restoreId === $restore->id) data-test="restore-highlight-{{ $restore->id }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })" @endif>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="font-medium">#{{ $restore->id }} · backup #{{ $restore->backup_id }}</span>
                                        <flux:badge :color="$restore->status->badgeColor()" class="ml-2">
                                            {{ $restore->status->label() }}
                                        </flux:badge>
                                    </div>
                                    @php
                                        // For migration restores (target_server_id set), check if any project deployment has started
                                        $isMigrationRestore = $restore->target_server_id !== null;
                                        $projectDeployments = $isMigrationRestore ? $restore->deployments->reject(fn($d) => $d->project === '__deployment__') : collect();

                                        $hasStartedProjectDeployment = $projectDeployments->where('started_at', '!=', null)->isNotEmpty();
                                        $startedProjectDeploymentsWithPath = $projectDeployments->where('started_at', '!=', null)->where('deploy_path', '!=', null);

                                        // Show relaunch command only for same-host restores OR migration restores with no started project deployments
                                        $showRelaunchCommand = $restore->status === RestoreStatus::COMPLETED && (!$isMigrationRestore || !$hasStartedProjectDeployment);

                                        // Deploy-after-restore flag driven by actual deploy state, not request flag
                                        $deployAfterRestore = $isMigrationRestore && $hasStartedProjectDeployment;
                                    @endphp
                                    @if ($startedProjectDeploymentsWithPath->isNotEmpty())
                                        @foreach ($startedProjectDeploymentsWithPath as $deployment)
                                            <flux:text size="sm" class="block truncate font-mono text-recovery-teal" data-test="deploy-path">
                                                {{ $deployment->deploy_path }}
                                            </flux:text>
                                        @endforeach
                                    @else
                                        <flux:text size="sm" class="block truncate font-mono text-zinc-500">
                                            {{ $restore->target_path ?? '—' }}
                                        </flux:text>
                                    @endif
                                    @if ($restore->status === RestoreStatus::FAILED && $restore->error)
                                        <flux:text size="sm" class="block truncate text-red-600 dark:text-red-400">
                                            {{ $restore->error }}
                                        </flux:text>
                                    @endif
                                    @if ($restore->status === RestoreStatus::COMPLETED)
                                        <x-restore.compose-downloads :restore="$restore" :entries="$this->composeArtifactsFor($restore)" :labels="$this->composeProjectLabelsFor($restore)" :warnings="$this->composeWarningsFor($restore)" :deploy-after-restore="$deployAfterRestore" />
                                    @endif
                                </div>
                                <flux:text size="sm" class="shrink-0 text-zinc-500">
                                    {{ $restore->started_at?->diffForHumans() ?? 'queued' }}
                                </flux:text>
                            </div>

                            @if ($showRelaunchCommand)
                                <x-restore.relaunch-commands :restore="$restore" :applications="$this->relaunchApplicationsFor($restore)" :restored-paths="$this->restoredHostPathsFor($restore)" />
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
        <flux:modal name="restore-browse" wire:model="showBrowseModal" @close="closeBrowse" class="max-w-4xl max-h-[85svh] w-[calc(100vw-2rem)]">
            @if ($this->showBrowseModal && $this->selectedServer !== null && $this->selectedBackup !== null)
                <livewire:restore.file-browser :serverId="$this->selectedServer->id" :backupId="$this->selectedBackup->id" :selectedPaths="$this->selectedBrowsePaths" />
            @endif
        </flux:modal>
    </div>
</section>
