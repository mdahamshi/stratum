<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use App\Enums\ServerConnectionStatus;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\Backup;
use App\Models\BackupExclusion;
use App\Models\BackupRepository;
use App\Models\DiskLayoutAdvisory;
use App\Models\DiskUsageSnapshot;
use App\Models\HostFact;
use App\Models\Report;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\AuditLogger;
use App\Services\Backup\BackupSavings;
use App\Services\DiskLayout\EscalationResolver;
use App\Services\DiskLayout\ScriptGenerator;
use App\Services\Measurements\DiskFootprintCalculator;
use App\Services\Measurements\DiskUsageReadings;
use App\Services\StorageDiscovery\ApplicationIdentityMerger;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Services\StorageDiscovery\MountSourceResolver;
use App\Support\ByteSize;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Server')] class extends Component {
    public Server $server;

    public string $deleteServerName = '';

    public bool $acknowledgeRemoteDeletion = false;

    /**
     * Per-advisory storage pool selections, keyed by advisory id.
     *
     * @var array<int, string>
     */
    public array $selectedPool = [];

    public bool $showAcceptHostKeyModal = false;

    public bool $showDeleteServerModal = false;

    public bool $showStaleItems = false;

    public bool $scanBarDismissed = false;

    public ?int $editingApplicationId = null;

    public string $editingName = '';

    public ?int $confirmingDismissApplicationId = null;

    /**
     * Identity candidate selection per proposal, keyed by proposal id.
     *
     * @var array<int, int>
     */
    public array $identityCandidateSelection = [];

    // Backup exclusion modal state
    public ?string $confirmingExcludeStackKey = null; // "compose_project|compose_working_dir"
    public ?string $confirmingIncludeStackKey = null;

    public ?int $confirmingExcludeApplicationId = null;
    public ?int $confirmingIncludeApplicationId = null;

    public function dismissScanBar(): void
    {
        $this->scanBarDismissed = true;
    }

    public function volumeDisplayName(StorageItem $item): string
    {
        $composeProject = $item->application?->compose_project;

        if (is_string($composeProject) && $composeProject !== '') {
            $prefix = $composeProject . '_';

            if (str_starts_with($item->name, $prefix)) {
                return substr($item->name, strlen($prefix));
            }
        }

        return $item->name;
    }

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;

        $this->selectedPool = $this->defaultPoolSelections();
    }

    public function booted(): void
    {
        $this->syncAdvisories();
    }

    /**
     * Idempotently create DiskLayoutAdvisory rows (status DETECTED) for the
     * storage items that currently meet the escalation condition but do not
     * have an advisory yet. Runs on page load so the banner and its actions
     * always have a row to operate on; safe to call again after a re-scan or
     * re-classification — existing advisories keep their status.
     */
    private function syncAdvisories(): void
    {
        $hostFact = $this->server->hostFacts()->latest('probed_at')->first();

        $storageItems = $this->server->storageItems()->with('classifications')->get();

        $flagged = [];

        if ($hostFact !== null) {
            $correctedNatures = UserClassificationCorrection::query()
                ->where('user_id', Auth::id())
                ->get(['path_signature', 'data_nature'])
                ->mapWithKeys(
                    fn(UserClassificationCorrection $c): array => [
                        $c->path_signature => $c->data_nature,
                    ],
                );

            $flagged = EscalationResolver::evaluate($hostFact, $storageItems, $correctedNatures);
        }

        $flaggedIds = collect($flagged)->pluck('id')->all();

        // Mark each existing non-STALE advisory as STALE when its storage item
        // no longer meets the escalation condition (including missing/non-Proxmox
        // host facts, which yield an empty flagged set). Leave STALE rows alone.
        $serverStorageItemIds = $this->server->storageItems()->pluck('id');

        $existingAdvisories = DiskLayoutAdvisory::query()->whereIn('storage_item_id', $serverStorageItemIds)->get();

        foreach ($existingAdvisories as $advisory) {
            if ($advisory->status === DiskLayoutAdvisoryStatus::STALE) {
                // Reopen a stale advisory when its storage item meets the
                // escalation condition again: back to DETECTED for re-review.
                // Leave STALE rows whose item is outside the flagged set
                // untouched, and do not clear any stored content or timestamps.
                if (in_array($advisory->storage_item_id, $flaggedIds, true)) {
                    $advisory->update(['status' => DiskLayoutAdvisoryStatus::DETECTED]);
                }

                continue;
            }

            if (!in_array($advisory->storage_item_id, $flaggedIds, true)) {
                $advisory->update(['status' => DiskLayoutAdvisoryStatus::STALE]);
            }
        }

        if ($flagged === []) {
            return;
        }

        $existingItemIds = DiskLayoutAdvisory::query()->whereIn('storage_item_id', collect($flagged)->pluck('id'))->pluck('storage_item_id')->flip();

        foreach ($flagged as $item) {
            if ($existingItemIds->has($item->id)) {
                continue;
            }

            DiskLayoutAdvisory::create([
                'storage_item_id' => $item->id,
                'proxmox_guest_type' => $hostFact->proxmox_guest_type,
                'status' => DiskLayoutAdvisoryStatus::DETECTED,
            ]);
        }
    }

    /**
     * Pre-populate the pool selector defaults from the host facts before the
     * first {@see generatedHtml} pass, so the wire:click -> generateScript
     * path always has a concrete pool to hand the ScriptGenerator.
     *
     * @return array<int, string>
     */
    private function defaultPoolSelections(): array
    {
        $pools = $this->server->hostFacts()->latest('probed_at')->first()?->proxmox_storage_pools ?? [];

        $default = $pools[0] ?? '';

        // Key by advisory id (not storage item id) to match wire:model in the blade
        $advisoryIds = DiskLayoutAdvisory::query()
            ->whereIn('storage_item_id', $this->server->storageItems()->pluck('id'))
            ->pluck('id')
            ->toArray();

        return collect($advisoryIds)->mapWithKeys(fn(int $advisoryId): array => [$advisoryId => $default])->all();
    }

    /**
     * Validate a Proxmox storage pool name against the allowed charset.
     *
     * Proxmox pool names must match: ^[a-zA-Z0-9_][a-zA-Z0-9._\/-]*$
     * (start with alphanumeric or underscore, then alphanumeric, underscore, dot, dash, or slash)
     */
    private function isValidStoragePool(string $pool): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9._\/-]*$/', $pool);
    }

    /**
     * The age of the full-disk baseline measurement backing the backup savings card.
     */
    #[Computed]
    public function diskFootprint(): array
    {
        return app(DiskFootprintCalculator::class)->footprint($this->server);
    }

    #[Computed]
    public function baselineMeasuredAt(): ?Carbon
    {
        return $this->diskFootprint['measured_at'];
    }

    /**
     * The server's most recent report, if any.
     */
    #[Computed]
    public function backupSavings(): array
    {
        return app(BackupSavings::class)->forServer($this->server, $this->diskFootprint['bytes']);
    }

    /**
     * The server's latest report, if any.
     */
    #[Computed]
    public function latestReport(): ?Report
    {
        return $this->server->reports()->latest('created_at')->first();
    }

    #[Computed]
    public function hostFact(): ?HostFact
    {
        return $this->server->hostFacts()->latest('probed_at')->first();
    }

    #[Computed]
    public function repositoryCount(): int
    {
        return BackupRepository::where('server_id', $this->server->id)->count();
    }

    #[Computed]
    public function backupCount(): int
    {
        return Backup::where('server_id', $this->server->id)->count();
    }

    #[Computed]
    public function restoreCount(): int
    {
        return Restore::where('server_id', $this->server->id)->count();
    }

    // Aliases for alternate naming used by tests/consumers.
    #[Computed]
    public function repositoryCountForDelete(): int
    {
        return BackupRepository::where('server_id', $this->server->id)->count();
    }

    #[Computed]
    public function backupCountForDelete(): int
    {
        return Backup::where('server_id', $this->server->id)->count();
    }

    #[Computed]
    public function restoreCountForDelete(): int
    {
        return Restore::where('server_id', $this->server->id)->count();
    }

    /**
     * Disk layout table rows: the scan-time `df` strings overlaid with the
     * newest measured usage per mount from `disk_usage_snapshots`, plus the
     * timestamp of the newest measurement used to label the table.
     *
     * @return array{rows: list<array{filesystem: string, mounted_on: string, size: string, used: string, avail: string, use_percent: string, is_shared: bool, shared_source_host: string|null}>, measured_at: Carbon|null}
     */
    #[Computed]
    public function diskLayoutReadings(): array
    {
        $layout = $this->hostFact?->disk_layout;

        $dfRows = is_array($layout) && isset($layout['df']) && is_array($layout['df']) ? $layout['df'] : [];

        $findmnt = is_array($layout) && isset($layout['findmnt']) && is_array($layout['findmnt']) ? $layout['findmnt'] : [];

        $byMount = app(DiskUsageReadings::class)->newestPerMount($this->server)->keyBy('mount_target');

        $measuredAt = null;

        $rows = array_map(function (array $row) use ($byMount, $findmnt, &$measuredAt): array {
            $backing = MountSourceResolver::backing($findmnt, $row['mounted_on']);
            $isShared = $backing !== null && MountSourceResolver::isSharedRemote($backing['fstype']);
            $source = $backing['source'] ?? '';
            $sharedSourceHost = $source !== '' ? MountSourceResolver::hostFrom($source) : null;

            $snapshot = $byMount->get((string) ($row['mounted_on'] ?? ''));

            if ($snapshot instanceof DiskUsageSnapshot) {
                $used = (int) $snapshot->used_bytes;
                $total = (int) $snapshot->total_bytes;

                if ($measuredAt === null || $snapshot->recorded_at > $measuredAt) {
                    $measuredAt = $snapshot->recorded_at;
                }

                return array_merge($row, [
                    'filesystem' => $row['filesystem'] ?? '',
                    'mounted_on' => $row['mounted_on'] ?? '',
                    'size' => ByteSize::from($total)->toNullableHuman(),
                    'used' => ByteSize::from($used)->toNullableHuman(),
                    'avail' => ByteSize::from(max(0, $total - $used))->toNullableHuman(),
                    'use_percent' => $total > 0 ? (int) round(($used / $total) * 100) . '%' : '—',
                    'is_shared' => $isShared,
                    'shared_source_host' => $sharedSourceHost,
                ]);
            }

            return array_merge($row, [
                'is_shared' => $isShared,
                'shared_source_host' => $sharedSourceHost,
            ]);
        }, $dfRows);

        return ['rows' => $rows, 'measured_at' => $measuredAt];
    }

    /**
     * The server's discovered storage items, with the mounting application.
     *
     * Raw discovery facts only — no classification surface in this phase.
     * NOT_BACKABLE items (e.g. docker.sock, /etc/localtime) are filtered out
     * as they are not data the user decides on.
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function storageItems(): Collection
    {
        return $this->server->storageItems()->with('application')->orderBy('mount_path')->get()->reject(fn(StorageItem $item): bool => $item->is_not_backable)->values();
    }

    /**
     * Non-stale storage items (those with is_stale = false).
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function nonStaleItems(): Collection
    {
        return $this->storageItems->reject(fn(StorageItem $item): bool => $item->is_stale)->values();
    }

    /**
     * Stale storage items (those with is_stale = true).
     *
     * Items belonging to archived applications are excluded.
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function staleItems(): Collection
    {
        $archivedApplicationIds = Application::query()->where('server_id', $this->server->id)->whereNotNull('archived_at')->pluck('id')->toArray();

        return $this->storageItems
            ->filter(function (StorageItem $item) use ($archivedApplicationIds): bool {
                return $item->is_stale && (!$item->application_id || !in_array($item->application_id, $archivedApplicationIds, true));
            })
            ->values();
    }

    /**
     * Application IDs that can be dismissed (have no non-stale StorageItems).
     *
     * An application is dismissible when it has no StorageItems with is_stale = false.
     * This includes applications whose items are all stale, or those with no items at all.
     * Archived applications are excluded.
     *
     * @return array<int>
     */
    #[Computed]
    public function dismissibleApplicationIds(): array
    {
        // Application IDs that have at least one non-stale StorageItem on this server
        $nonStaleApplicationIds = $this->server->storageItems()->where('is_stale', false)->whereNotNull('application_id')->pluck('application_id')->unique()->values()->all();

        // All non-archived application IDs for this server
        $allApplicationIds = $this->server->applications()->whereNull('archived_at')->pluck('id')->all();

        // Dismissible = all non-archived apps EXCEPT those with non-stale items
        return array_values(array_diff($allApplicationIds, $nonStaleApplicationIds));
    }

    /**
     * The server's applications that have at least one non-stale StorageItem,
     * eager-loaded with storageItems, ordered by name.
     *
     * Archived applications are excluded.
     *
     * @return Collection<int, Application>
     */
    #[Computed]
    public function applications(): Collection
    {
        $nonStaleApplicationIds = $this->server->storageItems()->where('is_stale', false)->pluck('application_id')->filter()->unique()->values()->all();

        // Also include applications that have a pending identity proposal
        $proposalApplicationIds = ApplicationIdentityProposal::query()->where('server_id', $this->server->id)->where('status', 'pending')->pluck('application_id')->filter()->unique()->values()->all();

        $allApplicationIds = array_unique(array_merge($nonStaleApplicationIds, $proposalApplicationIds));

        if ($allApplicationIds === []) {
            return collect();
        }

        return Application::query()->whereIn('id', $allApplicationIds)->whereNull('archived_at')->with('storageItems')->orderBy('name')->get();
    }

    /**
     * Applications from the list that lack a stable identity key.
     *
     * @return Collection<int, Application>
     */
    #[Computed]
    public function applicationsWithoutIdentityKey(): Collection
    {
        return $this->applications->filter(fn(Application $app): bool => $app->identity_key === null)->values();
    }

    /**
     * Computed default names for each application (base name without the deterministic word suffix).
     *
     * @return array<int, string>
     */
    #[Computed]
    public function applicationDefaults(): array
    {
        return ApplicationNaming::defaultsFor($this->server->id, ApplicationNaming::factsFor($this->server->applications));
    }

    /**
     * Current user's classification corrections, keyed by path_signature.
     *
     * @return Collection<string, DataNature>
     */
    #[Computed]
    public function correctedNatures(): Collection
    {
        return UserClassificationCorrection::query()
            ->where('user_id', Auth::id())
            ->get(['path_signature', 'data_nature'])
            ->mapWithKeys(
                fn(UserClassificationCorrection $c): array => [
                    $c->path_signature => $c->data_nature,
                ],
            );
    }

    /**
     * StorageItems that meet the escalation condition (classification-model.md §4).
     *
     * These are DERIVED/REGENERATABLE paths on a Proxmox guest whose backing
     * device shares a physical disk with the vzdump system disk.
     *
     * @return list<StorageItem>
     */
    #[Computed]
    public function flaggedItems(): array
    {
        $hostFact = $this->hostFact;

        if ($hostFact === null) {
            return [];
        }

        $storageItems = $this->server->storageItems()->with('classifications')->get();

        return EscalationResolver::evaluate($hostFact, $storageItems, $this->correctedNatures);
    }

    /**
     * DiskLayoutAdvisories for this server's storage items, with storageItem loaded.
     *
     * @return Collection<int, DiskLayoutAdvisory>
     */
    #[Computed]
    public function diskLayoutAdvisories(): Collection
    {
        $storageItemIds = $this->storageItems->pluck('id')->toArray();

        if ($storageItemIds === []) {
            return collect();
        }

        return DiskLayoutAdvisory::query()->whereIn('storage_item_id', $storageItemIds)->with('storageItem')->get();
    }

    /**
     * True when the last scan failed due to a host key mismatch.
     *
     * ServerDiscoveryJob's typed HostKeyMismatchException catch surfaces it as
     * HOST_KEY_MISMATCH — a terminal variant of FAILED. The page consumes the
     * structured status instead of string-matching last_scan_error.
     */
    #[Computed]
    public function isHostKeyMismatch(): bool
    {
        return $this->server->connection_status === ServerConnectionStatus::HOST_KEY_MISMATCH;
    }

    /**
     * Open the accept-new-host-key confirmation modal.
     */
    public function confirmAcceptHostKey(): void
    {
        $this->authorize('update', $this->server);

        $this->showAcceptHostKeyModal = true;
    }

    /**
     * Reset the accept-host-key modal state when it closes.
     */
    public function closeAcceptHostKeyModal(): void
    {
        $this->showAcceptHostKeyModal = false;
    }

    /**
     * Open the server delete confirmation modal.
     */
    public function confirmDeleteServer(): void
    {
        $this->authorize('update', $this->server);

        $this->deleteServerName = '';
        $this->acknowledgeRemoteDeletion = false;
        $this->showDeleteServerModal = true;
    }

    /**
     * Reset the server delete modal state when it closes.
     */
    public function closeDeleteServerModal(): void
    {
        $this->deleteServerName = '';
        $this->acknowledgeRemoteDeletion = false;
        $this->showDeleteServerModal = false;
    }

    /**
     * Toggle the stale items expander open/closed.
     */
    public function toggleStaleItems(): void
    {
        $this->showStaleItems = !$this->showStaleItems;
    }

    /**
     * Clear the stored host key fingerprint to re-arm TOFU on next connect.
     */
    public function acceptHostKey(): void
    {
        // The confirmation modal must be opened first — there is no one-click
        // clear path. A direct call with the modal closed is a no-op.
        if (!$this->showAcceptHostKeyModal) {
            return;
        }

        $this->authorize('update', $this->server);

        $this->server->host_key_fingerprint = null;
        $this->server->save();

        Flux::toast(variant: 'success', text: __('Host key cleared. The next scan will capture the new fingerprint.'));

        $this->closeAcceptHostKeyModal();

        unset($this->hostFact, $this->storageItems, $this->flaggedItems, $this->diskLayoutAdvisories);
    }

    /**
     * Generate hypervisor + guest scripts for an advisory.
     *
     * Transitions the advisory from DETECTED → SCRIPT_GENERATED and stores
     * the generated scripts for review.
     */
    public function generateScript(int $advisoryId): void
    {
        $advisory = DiskLayoutAdvisory::findOrFail($advisoryId);
        $this->authorize('update', $advisory->storageItem->server);

        if ($advisory->status !== DiskLayoutAdvisoryStatus::DETECTED) {
            Flux::toast(variant: 'info', text: __('Scripts were already generated for this advisory.'));

            return;
        }

        $hostFact = $this->hostFact;

        if ($hostFact === null) {
            Flux::toast(variant: 'danger', text: __('No host facts available. Re-scan the server first.'));

            return;
        }

        $item = $advisory->storageItem;
        $item->loadMissing('classifications');

        $storagePool = $this->selectedPool[$advisoryId] ?? '';

        if ($storagePool === '') {
            Flux::toast(variant: 'danger', text: __('Please select or enter a storage pool before generating the script.'));

            return;
        }

        if (!$this->isValidStoragePool($storagePool)) {
            Flux::toast(variant: 'danger', text: __('Invalid storage pool name. Only alphanumeric characters, underscore, dot, dash, and slash are allowed.'));

            return;
        }

        $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, $storagePool);

        $advisory->update([
            'status' => DiskLayoutAdvisoryStatus::SCRIPT_GENERATED,
            'host_script_content' => $scripts['hypervisor'],
            'guest_script_content' => $scripts['guest'],
            'generated_at' => now(),
        ]);

        Flux::toast(variant: 'success', text: __('Migration scripts generated. Review below before running.'));

        unset($this->diskLayoutAdvisories, $this->flaggedItems);
    }

    /**
     * Regenerate scripts for an advisory that is already SCRIPT_GENERATED.
     *
     * Allows the user to correct the storage pool and re-generate without
     * losing progress. Only legal for SCRIPT_GENERATED status (before
     * USER_CONFIRMED_RUN / RESTORE_VERIFIED where regeneration would be a
     * false-confirm risk, and before STALE where re-scan is required first).
     */
    public function regenerateScript(int $advisoryId, AuditLogger $audit): void
    {
        $advisory = DiskLayoutAdvisory::findOrFail($advisoryId);
        $this->authorize('update', $advisory->storageItem->server);

        if ($advisory->status !== DiskLayoutAdvisoryStatus::SCRIPT_GENERATED) {
            Flux::toast(variant: 'info', text: __('Regeneration is only allowed for script-generated advisories.'));

            return;
        }

        $hostFact = $this->hostFact;

        if ($hostFact === null) {
            Flux::toast(variant: 'danger', text: __('No host facts available. Re-scan the server first.'));

            return;
        }

        $item = $advisory->storageItem;
        $item->loadMissing('classifications');

        $storagePool = $this->selectedPool[$advisoryId] ?? '';

        if ($storagePool === '') {
            Flux::toast(variant: 'danger', text: __('Please select or enter a storage pool before regenerating the script.'));

            return;
        }

        if (!$this->isValidStoragePool($storagePool)) {
            Flux::toast(variant: 'danger', text: __('Invalid storage pool name. Only alphanumeric characters, underscore, dot, dash, and slash are allowed.'));

            return;
        }

        $scripts = ScriptGenerator::generate($advisory, $item, $hostFact, $storagePool);

        $advisory->update([
            'host_script_content' => $scripts['hypervisor'],
            'guest_script_content' => $scripts['guest'],
            'generated_at' => now(),
        ]);

        $audit->record(AuditAction::ADVISORY_REGENERATE, AuditResult::SUCCESS, DiskLayoutAdvisory::class, $advisory->id, $advisory->storageItem->name, ['advisory_id' => $advisory->id, 'server_id' => $advisory->storageItem->server_id, 'storage_pool' => $storagePool]);

        Flux::toast(variant: 'success', text: __('Migration scripts regenerated. Review below before running.'));

        unset($this->diskLayoutAdvisories, $this->flaggedItems);
    }

    /**
     * Confirm the user has run the generated scripts.
     *
     * Transitions SCRIPT_GENERATED → USER_CONFIRMED_RUN.
     */
    public function confirmRun(int $advisoryId, AuditLogger $audit): void
    {
        $advisory = DiskLayoutAdvisory::findOrFail($advisoryId);
        $this->authorize('update', $advisory->storageItem->server);

        if ($advisory->status !== DiskLayoutAdvisoryStatus::SCRIPT_GENERATED) {
            Flux::toast(variant: 'info', text: __('This advisory is not in the correct state for confirmation.'));

            return;
        }

        $advisory->update([
            'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
            'confirmed_run_at' => now(),
        ]);

        $audit->record(AuditAction::ADVISORY_CONFIRM_RUN, AuditResult::SUCCESS, DiskLayoutAdvisory::class, $advisory->id, $advisory->storageItem->name, ['advisory_id' => $advisory->id, 'server_id' => $advisory->storageItem->server_id]);

        Flux::toast(variant: 'success', text: __('Marked as run. Restore-safety verification is part of Phase 8.'));

        Flux::modal("confirm-run-{$advisoryId}")->close();

        unset($this->diskLayoutAdvisories, $this->flaggedItems);
    }

    /**
     * Confirm the user has run the host (hypervisor) script.
     *
     * Sets host_confirmed_at timestamp, which unlocks the guest script step.
     * Only legal for SCRIPT_GENERATED status.
     */
    public function confirmHostRun(int $advisoryId): void
    {
        $advisory = DiskLayoutAdvisory::findOrFail($advisoryId);
        $this->authorize('update', $advisory->storageItem->server);

        if ($advisory->status !== DiskLayoutAdvisoryStatus::SCRIPT_GENERATED) {
            Flux::toast(variant: 'info', text: __('This advisory is not in the correct state for host confirmation.'));

            return;
        }

        if ($advisory->host_confirmed_at !== null) {
            Flux::toast(variant: 'info', text: __('Host step already confirmed.'));

            return;
        }

        $advisory->update([
            'host_confirmed_at' => now(),
        ]);

        Flux::toast(variant: 'success', text: __('Host step confirmed. You can now run the guest script.'));

        unset($this->diskLayoutAdvisories, $this->flaggedItems);
    }

    /**
     * Re-run connection probe + storage discovery on demand (item 5).
     *
     * Mutates the server's HostFact and StorageItem rows, so it authorizes
     * `update` rather than `view`. The scan itself runs off the request cycle
     * on a Horizon worker (ServerDiscoveryJob); this page polls for progress
     * while the server is CONNECTING/DISCOVERING (see the scanning panel below).
     */
    public function reScan(): void
    {
        $this->authorize('update', $this->server);

        if ($this->isScanActive()) {
            Flux::toast(variant: 'info', text: __('A scan is already in progress.'));

            return;
        }

        $this->startScan();

        Flux::toast(variant: 'success', text: __('Server scan started. This page updates automatically.'));
    }

    /**
     * True while a scan is plausibly running on a worker.
     *
     * An active status alone isn't proof of a live job: if the worker died
     * mid-flight (OOM, Horizon down, hive kill) the row can sit in DISCOVERING
     * with nothing consuming the queue. Allow reScan to reclaim any status that
     * hasn't been touched within ServerDiscoveryJob's max scan window.
     */
    private function isScanActive(): bool
    {
        if (!$this->server->connection_status?->isActive()) {
            return false;
        }

        return $this->server->updated_at !== null && $this->server->updated_at->gte(now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS));
    }

    /**
     * Retry after a FAILED scan — same as reScan, minus the guard (a FAILED
     * server was never left scanning).
     */
    public function retryScan(): void
    {
        $this->authorize('update', $this->server);

        $this->startScan();

        Flux::toast(variant: 'success', text: __('Retrying the server scan.'));
    }

    private function startScan(): void
    {
        $this->server->update([
            'connection_status' => ServerConnectionStatus::CONNECTING,
            'last_scan_error' => null,
        ]);

        ServerDiscoveryJob::dispatch($this->server);

        $this->scanBarDismissed = false;

        unset($this->hostFact, $this->storageItems, $this->flaggedItems, $this->diskLayoutAdvisories);
    }

    /**
     * Delete the server, cascading through everything it owns (item 6).
     */
    public function deleteServer(AuditLogger $audit): void
    {
        $this->authorize('delete', $this->server);

        if (trim($this->deleteServerName) !== $this->server->name || !$this->acknowledgeRemoteDeletion) {
            Flux::toast(variant: 'danger', text: __('Type the server name and acknowledge the remote data warning before deleting.'));

            return;
        }

        $deletedRepositoryCount = BackupRepository::where('server_id', $this->server->id)->count();
        $deletedBackupCount = Backup::where('server_id', $this->server->id)->count();
        $deletedRestoreCount = Restore::where('server_id', $this->server->id)->count();

        DB::transaction(function () use ($audit, $deletedRepositoryCount, $deletedBackupCount, $deletedRestoreCount): void {
            Restore::where('server_id', $this->server->id)->delete();

            $this->server->delete();

            $audit->record(AuditAction::SERVER_DELETE, AuditResult::SUCCESS, Server::class, $this->server->id, $this->server->name, [
                'deleted_repository_count' => $deletedRepositoryCount,
                'deleted_backup_count' => $deletedBackupCount,
                'deleted_restore_count' => $deletedRestoreCount,
            ]);
        });

        Flux::toast(variant: 'success', text: __('Server deleted.'));

        $this->redirectRoute('servers.index', navigate: true);
    }

    /**
     * Start editing an application name.
     */
    public function startEditing(int $applicationId): void
    {
        $application = Application::findOrFail($applicationId);
        $this->authorize('update', $application);

        $this->editingApplicationId = $applicationId;

        $default = $this->applicationDefaults[$application->container_name ?? ''] ?? $application->displayName();
        $this->editingName = $default;
    }

    /**
     * Save the edited application name.
     */
    public function saveApplicationName(AuditLogger $audit): void
    {
        $application = Application::findOrFail($this->editingApplicationId);
        $this->authorize('update', $application);

        $oldName = $application->displayName();

        $this->validate([
            'editingName' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('applications', 'name_override')->where('server_id', $this->server->id)->ignore($application->id)],
        ]);

        $application->name_override = trim($this->editingName);
        $application->save();

        $audit->record(AuditAction::APPLICATION_RENAME, AuditResult::SUCCESS, Application::class, $application->id, $application->displayName(), [
            'server_id' => $this->server->id,
            'old_name' => $oldName,
            'new_name' => $application->displayName(),
        ]);

        $this->editingApplicationId = null;
        $this->editingName = '';

        unset($this->applications, $this->applicationDefaults);

        Flux::toast(variant: 'success', text: __('Application name updated.'));
    }

    /**
     * Cancel editing an application name.
     */
    public function cancelEditing(): void
    {
        $this->editingApplicationId = null;
        $this->editingName = '';
    }

    /**
     * Open the dismiss application confirmation modal.
     */
    public function confirmDismissApplication(int $applicationId): void
    {
        $this->confirmingDismissApplicationId = $this->confirmingDismissApplicationId === $applicationId ? null : $applicationId;
    }

    /**
     * Live validation hint for invalid characters in the application name.
     */
    #[Computed]
    public function editingNameHint(): ?string
    {
        if ($this->editingName === '') {
            return null;
        }

        return preg_match('/^[A-Za-z0-9-]+$/', $this->editingName) ? null : __('Use letters, numbers, and hyphens only.');
    }

    /**
     * Reset an application name to its computed default.
     */
    public function resetApplicationName(int $applicationId, AuditLogger $audit): void
    {
        $application = Application::findOrFail($applicationId);
        $this->authorize('update', $application);

        $oldName = $application->displayName();

        $application->name_override = null;
        $application->save();

        $newName = $application->displayName();

        $audit->record(AuditAction::APPLICATION_RENAME, AuditResult::SUCCESS, Application::class, $application->id, $newName, [
            'server_id' => $this->server->id,
            'old_name' => $oldName,
            'new_name' => $newName,
        ]);

        $this->editingApplicationId = null;
        $this->editingName = '';

        unset($this->applications, $this->applicationDefaults);

        Flux::toast(variant: 'success', text: __('Application name reset to default.'));
    }

    /**
     * Pending identity proposals for this server with their candidate applications.
     *
     * @return Collection<int, ApplicationIdentityProposal>
     */
    #[Computed]
    public function pendingIdentityProposals(): Collection
    {
        $proposals = ApplicationIdentityProposal::query()->where('server_id', $this->server->id)->where('status', 'pending')->with('application')->get();

        // Load candidate applications for each proposal
        $allCandidateIds = $proposals->flatMap(fn($p) => $p->candidate_application_ids ?? [])->unique()->values();
        $candidates = Application::query()->whereIn('id', $allCandidateIds)->with('storageItems')->get()->keyBy('id');

        foreach ($proposals as $proposal) {
            $proposal->setRelation(
                'candidateApplications',
                collect($proposal->candidate_application_ids ?? [])
                    ->map(fn(int $id) => $candidates->get($id))
                    ->filter()
                    ->values(),
            );
        }

        return $proposals;
    }

    /**
     * Confirm an application identity proposal by merging into a candidate.
     */
    public function confirmApplicationIdentity(int $proposalId): void
    {
        $proposal = ApplicationIdentityProposal::findOrFail($proposalId);
        $this->authorize('update', $proposal->application);

        $candidateId = $this->identityCandidateSelection[$proposalId] ?? null;

        if ($candidateId === null) {
            // Fallback: if the proposal has exactly one candidate, use it automatically
            $candidateIds = $proposal->candidate_application_ids ?? [];
            if (count($candidateIds) === 1) {
                $candidateId = $candidateIds[0];
            } else {
                Flux::toast(variant: 'danger', text: __('Please select a candidate application.'));

                return;
            }
        }

        $merger = app(ApplicationIdentityMerger::class);
        $merger->confirm($proposal, $candidateId);

        Flux::toast(variant: 'success', text: __('Application identity confirmed.'));

        // Refresh computed properties
        unset($this->pendingIdentityProposals, $this->applications, $this->storageItems);
    }

    /**
     * Reject an application identity proposal, keeping both applications.
     */
    public function rejectApplicationIdentity(int $proposalId): void
    {
        $proposal = ApplicationIdentityProposal::findOrFail($proposalId);
        $this->authorize('update', $proposal->application);

        $merger = app(ApplicationIdentityMerger::class);
        $merger->reject($proposal);

        Flux::toast(variant: 'success', text: __('Application identity rejected. Both applications kept separate.'));

        // Refresh computed properties
        unset($this->pendingIdentityProposals, $this->applications, $this->storageItems);
    }

    /**
     * Dismiss a stale application by archiving it.
     *
     * Only allowed when the application has no non-stale StorageItems.
     * Archives the application, rejects all pending identity proposals
     * referencing it, and logs an audit entry.
     */
    public function dismissApplication(int $applicationId, AuditLogger $audit): void
    {
        $application = Application::findOrFail($applicationId);
        $this->authorize('update', $application);

        // Check if the application has any non-stale StorageItems
        $canDismiss = in_array($application->id, $this->dismissibleApplicationIds, true);

        if (!$canDismiss) {
            Flux::toast(variant: 'danger', text: __('Cannot dismiss an application with active storage items.'));

            return;
        }

        // Archive the application
        $application->archived_at = now();
        $application->save();

        // Reject every pending ApplicationIdentityProposal referencing this application
        $pendingProposals = ApplicationIdentityProposal::query()
            ->where('server_id', $this->server->id)
            ->where('status', 'pending')
            ->where(function ($query) use ($applicationId): void {
                $query->where('application_id', $applicationId)->orWhereJsonContains('candidate_application_ids', $applicationId);
            })
            ->get();

        $merger = app(ApplicationIdentityMerger::class);
        foreach ($pendingProposals as $proposal) {
            $merger->reject($proposal);
        }

        // Log audit
        $audit->record(AuditAction::APPLICATION_DISMISS, AuditResult::SUCCESS, Application::class, $application->id, $application->displayName(), [
            'server_id' => $this->server->id,
        ]);

        // Unset relevant computed state
        unset($this->applications, $this->applicationDefaults, $this->staleItems, $this->pendingIdentityProposals, $this->storageItems, $this->nonStaleItems);

        $this->confirmingDismissApplicationId = null;

        Flux::toast(variant: 'success', text: __('Application dismissed.'));
    }

    /**
     * Open the exclude-from-backups confirmation modal for a compose stack.
     */
    public function confirmExcludeStack(string $composeProject, string $composeWorkingDir): void
    {
        $this->confirmingExcludeStackKey = $composeProject . '|' . $composeWorkingDir;
    }

    /**
     * Close the exclude stack modal.
     */
    public function closeExcludeStackModal(): void
    {
        $this->confirmingExcludeStackKey = null;
    }

    /**
     * Open the include-in-backups confirmation modal for a compose stack.
     */
    public function confirmIncludeStack(string $composeProject, string $composeWorkingDir): void
    {
        $this->confirmingIncludeStackKey = $composeProject . '|' . $composeWorkingDir;
    }

    /**
     * Close the include stack modal.
     */
    public function closeIncludeStackModal(): void
    {
        $this->confirmingIncludeStackKey = null;
    }

    /**
     * Exclude a compose stack from backups.
     *
     * Creates a BackupExclusion for the server + (compose_project, compose_working_dir).
     */
    public function excludeStack(string $composeProject, string $composeWorkingDir, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        // Check if already excluded
        $existing = BackupExclusion::where('server_id', $this->server->id)->where('compose_project', $composeProject)->where('compose_working_dir', $composeWorkingDir)->first();

        if ($existing) {
            Flux::toast(variant: 'info', text: __('This stack is already excluded from backups.'));

            $this->closeExcludeStackModal();

            return;
        }

        // Get the applications in this stack to list affected services
        $apps = $this->server->applications()->where('compose_project', $composeProject)->where('compose_working_dir', $composeWorkingDir)->whereNull('archived_at')->get();

        $serviceNames = $apps->pluck('compose_service')->filter()->values()->all();

        $exclusion = BackupExclusion::create([
            'server_id' => $this->server->id,
            'compose_project' => $composeProject,
            'compose_working_dir' => $composeWorkingDir,
            'excluded_at' => now(),
        ]);

        $audit->record(AuditAction::BACKUP_EXCLUSION_EXCLUDE, AuditResult::SUCCESS, BackupExclusion::class, $exclusion->getKey(), $composeProject, [
            'server_id' => $this->server->id,
            'compose_project' => $composeProject,
            'compose_working_dir' => $composeWorkingDir,
            'affected_services' => $serviceNames,
        ]);

        // Unset computed state to refresh the UI
        unset($this->applications, $this->storageItems, $this->nonStaleItems, $this->staleItems);

        $this->closeExcludeStackModal();

        Flux::toast(variant: 'success', text: __('Stack excluded from backups.'));
    }

    /**
     * Include a previously excluded compose stack in backups.
     *
     * Deletes the BackupExclusion for the server + (compose_project, compose_working_dir).
     */
    public function includeStack(string $composeProject, string $composeWorkingDir, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        $exclusion = BackupExclusion::where('server_id', $this->server->id)->where('compose_project', $composeProject)->where('compose_working_dir', $composeWorkingDir)->first();

        if (!$exclusion) {
            Flux::toast(variant: 'info', text: __('This stack is not excluded from backups.'));

            $this->closeIncludeStackModal();

            return;
        }

        // Get the applications in this stack to list affected services
        $apps = $this->server->applications()->where('compose_project', $composeProject)->where('compose_working_dir', $composeWorkingDir)->whereNull('archived_at')->get();

        $serviceNames = $apps->pluck('compose_service')->filter()->values()->all();

        $exclusionId = $exclusion->getKey();

        $exclusion->delete();

        $audit->record(AuditAction::BACKUP_EXCLUSION_INCLUDE, AuditResult::SUCCESS, BackupExclusion::class, $exclusionId, $composeProject, [
            'server_id' => $this->server->id,
            'compose_project' => $composeProject,
            'compose_working_dir' => $composeWorkingDir,
            'affected_services' => $serviceNames,
        ]);

        // Unset computed state to refresh the UI
        unset($this->applications, $this->storageItems, $this->nonStaleItems, $this->staleItems);

        $this->closeIncludeStackModal();

        Flux::toast(variant: 'success', text: __('Stack included in backups.'));
    }

    /**
     * Open the exclude-from-backups confirmation modal for a standalone application.
     */
    public function confirmExcludeApplication(int $applicationId): void
    {
        $this->confirmingExcludeApplicationId = $applicationId;
    }

    /**
     * Close the exclude application modal.
     */
    public function closeExcludeApplicationModal(): void
    {
        $this->confirmingExcludeApplicationId = null;
    }

    /**
     * Open the include-in-backups confirmation modal for a standalone application.
     */
    public function confirmIncludeApplication(int $applicationId): void
    {
        $this->confirmingIncludeApplicationId = $applicationId;
    }

    /**
     * Close the include application modal.
     */
    public function closeIncludeApplicationModal(): void
    {
        $this->confirmingIncludeApplicationId = null;
    }

    /**
     * Exclude a standalone application from backups.
     *
     * Sets Application.backup_excluded_at.
     */
    public function excludeApplication(int $applicationId, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        $application = Application::findOrFail($applicationId);

        if ($application->backup_excluded_at !== null) {
            Flux::toast(variant: 'info', text: __('This application is already excluded from backups.'));

            $this->closeExcludeApplicationModal();

            return;
        }

        $application->backup_excluded_at = now();
        $application->save();

        $audit->record(AuditAction::BACKUP_EXCLUSION_EXCLUDE, AuditResult::SUCCESS, Application::class, $application->id, $application->displayName(), [
            'server_id' => $this->server->id,
            'compose_project' => $application->compose_project,
            'compose_working_dir' => $application->compose_working_dir,
            'compose_service' => $application->compose_service,
        ]);

        // Unset computed state to refresh the UI
        unset($this->applications, $this->storageItems, $this->nonStaleItems, $this->staleItems);

        $this->closeExcludeApplicationModal();

        Flux::toast(variant: 'success', text: __('Application excluded from backups.'));
    }

    /**
     * Include a previously excluded standalone application in backups.
     *
     * Clears Application.backup_excluded_at.
     */
    public function includeApplication(int $applicationId, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        $application = Application::findOrFail($applicationId);

        if ($application->backup_excluded_at === null) {
            Flux::toast(variant: 'info', text: __('This application is not excluded from backups.'));

            $this->closeIncludeApplicationModal();

            return;
        }

        $application->backup_excluded_at = null;
        $application->save();

        $audit->record(AuditAction::BACKUP_EXCLUSION_INCLUDE, AuditResult::SUCCESS, Application::class, $application->id, $application->displayName(), [
            'server_id' => $this->server->id,
            'compose_project' => $application->compose_project,
            'compose_working_dir' => $application->compose_working_dir,
            'compose_service' => $application->compose_service,
        ]);

        // Unset computed state to refresh the UI
        unset($this->applications, $this->storageItems, $this->nonStaleItems, $this->staleItems);

        $this->closeIncludeApplicationModal();

        Flux::toast(variant: 'success', text: __('Application included in backups.'));
    }

    /**
     * Check if a compose stack is excluded from backups.
     */
    public function isStackExcluded(string $composeProject, string $composeWorkingDir): bool
    {
        return BackupExclusion::where('server_id', $this->server->id)->where('compose_project', $composeProject)->where('compose_working_dir', $composeWorkingDir)->exists();
    }

    /**
     * Check if a standalone application is excluded from backups.
     */
    public function isApplicationExcluded(int $applicationId): bool
    {
        $application = Application::find($applicationId);

        return $application?->backup_excluded_at !== null;
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $server->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex flex-col gap-3 items-start sm:flex-row sm:items-start sm:justify-between sm:gap-4">
        <div class="min-w-0 max-w-full">
            <div class="flex items-center gap-3">
                <flux:heading level="1">{{ $server->name }}</flux:heading>
                @if ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === ProxmoxGuestType::VM)
                    <flux:badge color="indigo">{{ __('Proxmox VM') }}</flux:badge>
                @elseif ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === ProxmoxGuestType::LXC)
                    <flux:badge color="indigo">{{ __('Proxmox LXC') }}</flux:badge>
                @endif
            </div>
            <flux:subheading>{{ $server->hostname }}:{{ $server->ssh_port }} ({{ $server->ssh_user }})</flux:subheading>

            @if ($server->host_key_fingerprint)
                <div class="mt-2 flex flex-col gap-1 text-sm sm:flex-row sm:items-center sm:gap-2">
                    <flux:text class="text-zinc-400">{{ __('Host key fingerprint:') }}</flux:text>
                    <flux:text class="min-w-0 max-w-full overflow-x-auto whitespace-nowrap font-mono text-zinc-600 dark:text-zinc-300">{{ $server->host_key_fingerprint }}
                    </flux:text>
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button wire:click="reScan" variant="primary" loading="reScan" data-test="re-scan" icon="arrow-path">
                {{ __('Re-scan') }}
            </flux:button>

            @if ($this->isHostKeyMismatch)
                <flux:button wire:click="confirmAcceptHostKey" variant="outline" data-test="accept-host-key" icon="key">
                    {{ __('Accept new host key') }}
                </flux:button>
            @endif

            <flux:button :href="route('servers.migrate', $server)" variant="outline" wire:navigate data-test="migrate-server">
                <flux:icon.arrows-right-left variant="mini" />
                {{ __('Migrate to a new host') }}
            </flux:button>

            <flux:button :href="route('servers.plan', $server)" variant="outline" wire:navigate data-test="view-plan">
                {{ __('View plan') }}
            </flux:button>

            <flux:button :href="route('servers.verification', $server)" variant="outline" wire:navigate data-test="view-verification">
                <flux:icon.shield-check variant="mini" />
                {{ __('Verification') }}
            </flux:button>

            <flux:button :href="route('servers.classifications', $server)" variant="outline" wire:navigate data-test="view-classifications">
                {{ __('View classifications') }}
            </flux:button>

            <flux:button :href="route('servers.edit', $server)" variant="outline" wire:navigate data-test="edit-server">
                {{ __('Edit') }}
            </flux:button>

            <flux:button wire:click="confirmDeleteServer" variant="danger" data-test="delete-server-trigger" icon="trash">
                {{ __('Delete') }}
            </flux:button>
        </div>
    </div>

    {{-- Sticky in-flight scan bar (shows while scan is active and not dismissed) --}}
    @if ($server->connection_status?->isActive() && !$this->scanBarDismissed)
        <div wire:poll.2s class="contents" data-test="scan-in-flight-bar">
            <x-ops.in-flight variant="sticky" :dismiss="'dismissScanBar'" :label="$server->connection_status === \App\Enums\ServerConnectionStatus::DISCOVERING ? __('Discovering storage…') : __('Connecting to host…')">
                {{ __('This page refreshes itself while the scan runs.') }}
            </x-ops.in-flight>
        </div>
    @endif

    @if (in_array($server->connection_status, [\App\Enums\ServerConnectionStatus::FAILED, \App\Enums\ServerConnectionStatus::HOST_KEY_MISMATCH], true))
        <flux:callout variant="danger" icon="exclamation-triangle" class="mt-8" data-test="scan-failed">
            <flux:callout.heading>{{ __('Scan failed') }}</flux:callout.heading>
            <flux:callout.text class="mb-3">
                {{ $server->last_scan_error ?? __('The scan could not complete.') }}
            </flux:callout.text>

            <flux:button wire:click="retryScan" variant="danger" data-test="retry-scan" icon="arrow-path">
                {{ __('Retry scan') }}
            </flux:button>
        </flux:callout>
    @endif

    <div class="mt-8">
        <x-backup-savings-card :savings="$this->backupSavings" :baseline-measured-at="$this->baselineMeasuredAt" :report-url="$this->latestReport ? route('servers.report', [$server, $this->latestReport]) : null" />
    </div>

    @if ($this->hostFact)
        <div class="mt-8">
            <flux:heading level="2" class="mb-3">{{ __('Host facts') }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('OS') }}</flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->os ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Kernel') }}</flux:text>
                    <flux:heading level="3" class="mt-1 truncate">{{ $this->hostFact->kernel ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Docker version') }}
                    </flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->docker_version ?? __('Unknown') }}
                    </flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Last probed') }}
                    </flux:text>
                    <flux:heading level="3" class="mt-1">
                        {{ $this->hostFact->probed_at?->diffForHumans() ?? __('Never') }}</flux:heading>
                </flux:card>
            </div>

            <x-table-scroll class="mt-6" :label="__('Disk layout')">
                <flux:table class="min-w-[48rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Disk layout') }}</flux:table.column>
                        <flux:table.column>{{ __('Mount') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Used') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Avail') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Use %') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->diskLayoutReadings['rows'] as $row)
                            <flux:table.row>
                                <flux:table.cell>{{ $row['filesystem'] ?? '' }}</flux:table.cell>
                                <flux:table.cell>{{ $row['mounted_on'] ?? '' }} @if ($row['is_shared'] ?? false)
                                        <flux:badge data-test="shared-mount-badge" size="sm" class="ml-2 align-middle" title="Host-managed — back up at the source host" color="slate">{{ ($row['shared_source_host'] ?? null) !== null ? 'Shared · ' . $row['shared_source_host'] : 'Shared' }}</flux:badge>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">{{ $row['size'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['used'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['avail'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['use_percent'] ?? '' }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="6">{{ __('No disk layout facts recorded.') }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>
            <flux:text class="mt-2 text-sm text-zinc-500 dark:text-zinc-400" data-test="disk-layout-measured-at">
                @if ($this->diskLayoutReadings['measured_at'] !== null)
                    {{ __('Usage measured :age', ['age' => $this->diskLayoutReadings['measured_at']->diffForHumans()]) }}
                @else
                    {{ __('Usage from the last scan, :age', ['age' => $this->hostFact->probed_at?->diffForHumans() ?? __('unknown')]) }}
                @endif
            </flux:text>
        </div>
    @else
        <flux:callout variant="info" icon="information-circle" class="mt-8">
            {{ __('This server has not been probed yet. Run a scan to discover its host facts and storage.') }}
        </flux:callout>
    @endif

    @if ($this->applications->isNotEmpty())
        <div class="mt-10">
            <flux:heading level="2" class="mb-3">{{ __('Applications') }}</flux:heading>

            <x-table-scroll :label="__('Applications')" data-test="applications-table">
                <flux:table class="min-w-[40rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Name') }}</flux:table.column>
                        <flux:table.column>{{ __('Container / image') }}</flux:table.column>
                        <flux:table.column class="w-48">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @php
                            // Group applications by (compose_project, compose_working_dir)
                            // Applications with null compose_project are "standalone" and render without a header
                            $stacked = $this->applications->filter(fn($app) => $app->compose_project !== null)->groupBy(fn($app) => $app->compose_project . '|' . ($app->compose_working_dir ?? ''));
                            $standalone = $this->applications->filter(fn($app) => $app->compose_project === null);
                        @endphp

                        {{-- Render each compose stack with a header --}}
                        @foreach ($stacked as $key => $apps)
                            @php
                                [$composeProject, $composeWorkingDir] = explode('|', $key, 2);
                                $serviceCount = $apps->count();
                                $isStackExcluded = $this->isStackExcluded($composeProject, $composeWorkingDir);
                            @endphp
                            <flux:table.row :key="'stack-header-'.$composeProject.
                            '-'.$composeWorkingDir" data-test="compose-stack-header" class="bg-zinc-50 dark:bg-zinc-800/50">
                                <flux:table.cell colspan="3" class="px-3 py-2">
                                    <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                                        <div class="flex items-center gap-2">
                                            <flux:icon.server-stack variant="mini" class="text-zinc-500 dark:text-zinc-400 shrink-0" />
                                            <div>
                                                <span class="font-medium text-zinc-800 dark:text-white">{{ $composeProject }}</span>
                                                @if ($composeWorkingDir !== '')
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 ml-2">{{ $composeWorkingDir }}</flux:text>
                                                @endif
                                            </div>
                                            @if ($isStackExcluded)
                                                <flux:badge color="amber" size="sm" class="shrink-0">
                                                    {{ __('Excluded from backups') }}
                                                </flux:badge>
                                            @endif
                                        </div>
                                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-2">
                                            <flux:badge color="indigo" size="sm" class="shrink-0">
                                                {{ $serviceCount }} {{ Str::plural(__('service'), $serviceCount) }}
                                            </flux:badge>
                                            {{-- Exclude/Include stack action --}}
                                            @if ($isStackExcluded)
                                                <flux:button wire:click="confirmIncludeStack('{{ $composeProject }}', '{{ $composeWorkingDir }}')" variant="outline" size="sm" data-test="stack-include-backups" icon="archive-box">
                                                    {{ __('Include in backups') }}
                                                </flux:button>
                                            @else
                                                <flux:button wire:click="confirmExcludeStack('{{ $composeProject }}', '{{ $composeWorkingDir }}')" variant="outline" size="sm" data-test="stack-exclude-backups" icon="archive-box">
                                                    {{ __('Exclude from backups') }}
                                                </flux:button>
                                            @endif
                                        </div>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>

                            @foreach ($apps as $application)
                                {{-- Check if this application has a pending identity proposal --}}
                                @php
                                    $proposal = $this->pendingIdentityProposals->firstWhere('application_id', $application->id);
                                    $candidates = $proposal?->candidateApplications ?? collect();
                                @endphp

                                <flux:table.row :key="$application->id">
                                    <flux:table.cell data-test="application-name">
                                        @if ($this->editingApplicationId === $application->id)
                                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                                                <div class="flex flex-col w-full sm:w-auto flex-1">
                                                    <flux:input wire:model.live="editingName" class="w-full" data-test="application-name-input" />
                                                    @if ($this->editingNameHint !== null)
                                                        <flux:text class="mt-1 text-sm text-red-600 dark:text-red-400" data-test="application-name-hint">{{ $this->editingNameHint }}</flux:text>
                                                    @endif
                                                </div>
                                                <flux:button wire:click="saveApplicationName" variant="primary" size="sm" class="w-full sm:w-auto" data-test="application-save">
                                                    {{ __('Save') }}
                                                </flux:button>
                                                <flux:button wire:click="cancelEditing" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-cancel">
                                                    {{ __('Cancel') }}
                                                </flux:button>
                                                @if ($application->name_override !== null)
                                                    <flux:button wire:click="resetApplicationName({{ $application->id }})" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-reset">
                                                        {{ __('Reset') }}
                                                    </flux:button>
                                                @endif
                                            </div>
                                        @else
                                            {{ $application->displayName() }}
                                        @endif

                                        {{-- Identity confirmation prompt for new applications with pending proposals --}}
                                        @if ($proposal && $candidates->isNotEmpty())
                                            <div class="mt-3 p-3 bg-amber-50 dark:bg-amber-950/40 rounded-lg border border-amber-200 dark:border-amber-900" data-test="identity-prompt">
                                                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-2">
                                                    <div class="flex items-center gap-2">
                                                        <flux:badge color="amber" data-test="identity-badge">{{ __('Needs confirmation') }}</flux:badge>
                                                        <flux:text class="text-sm text-amber-800 dark:text-amber-200">
                                                            {{ __('Looks like a redeploy of') }}
                                                            @if ($candidates->count() === 1)
                                                                <strong>{{ $candidates->first()->displayName() }}</strong>.
                                                            @else
                                                                <strong>{{ $candidates->map(fn($c) => $c->displayName())->join(', ') }}</strong>.
                                                            @endif
                                                            {{ __('Same app?') }}
                                                        </flux:text>
                                                    </div>

                                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                                                        @if ($candidates->count() > 1)
                                                            {{-- Multiple candidates: show select --}}
                                                            <flux:select wire:model="identityCandidateSelection.{{ $proposal->id }}" class="w-full sm:w-auto min-w-[160px]" data-test="identity-candidate-select" placeholder="{{ __('Select candidate') }}">
                                                                @foreach ($candidates as $candidate)
                                                                    <flux:select.option value="{{ $candidate->id }}">{{ $candidate->displayName() }}</flux:select.option>
                                                                @endforeach
                                                            </flux:select>
                                                        @endif
                                                        {{-- Single candidate: no input needed; fallback in confirmApplicationIdentity() handles it --}}

                                                        <flux:button wire:click="confirmApplicationIdentity({{ $proposal->id }})" variant="primary" size="sm" data-test="identity-confirm">
                                                            {{ __('Confirm') }}
                                                        </flux:button>

                                                        <flux:button wire:click="rejectApplicationIdentity({{ $proposal->id }})" variant="outline" size="sm" data-test="identity-reject">
                                                            {{ __('Reject') }}
                                                        </flux:button>
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        @if ($application->container_name)
                                            <div class="font-mono text-sm">{{ $application->container_name }}</div>
                                        @endif
                                        @if ($application->image)
                                            <div class="text-sm text-zinc-500 dark:text-zinc-400 truncate max-w-xs">{{ $application->image }}</div>
                                        @endif
                                    </flux:table.cell>

                                    <flux:table.cell>
                                        @if ($this->editingApplicationId !== $application->id)
                                            <flux:button wire:click="startEditing({{ $application->id }})" variant="outline" size="sm" data-test="application-edit">
                                                {{ __('Edit') }}
                                            </flux:button>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        @endforeach

                        {{-- Render standalone applications (no compose_project) without a header --}}
                        @foreach ($standalone as $application)
                            {{-- Check if this application has a pending identity proposal --}}
                            @php
                                $proposal = $this->pendingIdentityProposals->firstWhere('application_id', $application->id);
                                $candidates = $proposal?->candidateApplications ?? collect();
                            @endphp

                            <flux:table.row :key="$application->id">
                                <flux:table.cell data-test="application-name">
                                    @if ($this->editingApplicationId === $application->id)
                                        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                                            <div class="flex flex-col w-full sm:w-auto flex-1">
                                                <flux:input wire:model.live="editingName" class="w-full" data-test="application-name-input" />
                                                @if ($this->editingNameHint !== null)
                                                    <flux:text class="mt-1 text-sm text-red-600 dark:text-red-400" data-test="application-name-hint">{{ $this->editingNameHint }}</flux:text>
                                                @endif
                                            </div>
                                            <flux:button wire:click="saveApplicationName" variant="primary" size="sm" class="w-full sm:w-auto" data-test="application-save">
                                                {{ __('Save') }}
                                            </flux:button>
                                            <flux:button wire:click="cancelEditing" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-cancel">
                                                {{ __('Cancel') }}
                                            </flux:button>
                                            @if ($application->name_override !== null)
                                                <flux:button wire:click="resetApplicationName({{ $application->id }})" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-reset">
                                                    {{ __('Reset') }}
                                                </flux:button>
                                            @endif
                                        </div>
                                    @else
                                        {{ $application->displayName() }}
                                    @endif

                                    {{-- Identity confirmation prompt for new applications with pending proposals --}}
                                    @if ($proposal && $candidates->isNotEmpty())
                                        <div class="mt-3 p-3 bg-amber-50 dark:bg-amber-950/40 rounded-lg border border-amber-200 dark:border-amber-900" data-test="identity-prompt">
                                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-2">
                                                <div class="flex items-center gap-2">
                                                    <flux:badge color="amber" data-test="identity-badge">{{ __('Needs confirmation') }}</flux:badge>
                                                    <flux:text class="text-sm text-amber-800 dark:text-amber-200">
                                                        {{ __('Looks like a redeploy of') }}
                                                        @if ($candidates->count() === 1)
                                                            <strong>{{ $candidates->first()->displayName() }}</strong>.
                                                        @else
                                                            <strong>{{ $candidates->map(fn($c) => $c->displayName())->join(', ') }}</strong>.
                                                        @endif
                                                        {{ __('Same app?') }}
                                                    </flux:text>
                                                </div>

                                                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                                                    @if ($candidates->count() > 1)
                                                        {{-- Multiple candidates: show select --}}
                                                        <flux:select wire:model="identityCandidateSelection.{{ $proposal->id }}" class="w-full sm:w-auto min-w-[160px]" data-test="identity-candidate-select" placeholder="{{ __('Select candidate') }}">
                                                            @foreach ($candidates as $candidate)
                                                                <flux:select.option value="{{ $candidate->id }}">{{ $candidate->displayName() }}</flux:select.option>
                                                            @endforeach
                                                        </flux:select>
                                                    @endif
                                                    {{-- Single candidate: no input needed; fallback in confirmApplicationIdentity() handles it --}}

                                                    <flux:button wire:click="confirmApplicationIdentity({{ $proposal->id }})" variant="primary" size="sm" data-test="identity-confirm">
                                                        {{ __('Confirm') }}
                                                    </flux:button>

                                                    <flux:button wire:click="rejectApplicationIdentity({{ $proposal->id }})" variant="outline" size="sm" data-test="identity-reject">
                                                        {{ __('Reject') }}
                                                    </flux:button>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                </flux:table.cell>

                                <flux:table.cell>
                                    @if ($application->container_name)
                                        <div class="font-mono text-sm">{{ $application->container_name }}</div>
                                    @endif
                                    @if ($application->image)
                                        <div class="text-sm text-zinc-500 dark:text-zinc-400 truncate max-w-xs">{{ $application->image }}</div>
                                    @endif
                                </flux:table.cell>

                                <flux:table.cell>
                                    @if ($this->editingApplicationId !== $application->id)
                                        <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-2">
                                            {{-- Exclude/Include application action --}}
                                            @php $isAppExcluded = $this->isApplicationExcluded($application->id); @endphp
                                            @if ($isAppExcluded)
                                                <flux:button wire:click="confirmIncludeApplication({{ $application->id }})" variant="outline" size="sm" data-test="application-include-backups" icon="archive-box">
                                                    {{ __('Include in backups') }}
                                                </flux:button>
                                            @else
                                                <flux:button wire:click="confirmExcludeApplication({{ $application->id }})" variant="outline" size="sm" data-test="application-exclude-backups" icon="archive-box">
                                                    {{ __('Exclude from backups') }}
                                                </flux:button>
                                            @endif

                                            <flux:button wire:click="startEditing({{ $application->id }})" variant="outline" size="sm" data-test="application-edit">
                                                {{ __('Edit') }}
                                            </flux:button>
                                        </div>

                                        @if ($isAppExcluded)
                                            <flux:badge color="amber" size="sm" class="mt-1 sm:mt-0 shrink-0">
                                                {{ __('Excluded from backups') }}
                                            </flux:badge>
                                        @endif
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>

            {{-- Consolidated identity label hint for applications without stable identity --}}
            @if ($this->applicationsWithoutIdentityKey->isNotEmpty())
                <flux:text class="mt-3 text-sm text-zinc-500 dark:text-zinc-400" data-test="identity-label-hint">
                    {{ __('No stable identity label: :names. Add com.stratum.application to their compose service labels, then re-scan.', ['names' => $this->applicationsWithoutIdentityKey->take(5)->map(fn($app) => $app->displayName())->join(', ') . ($this->applicationsWithoutIdentityKey->count() > 5 ? ' and ' . ($this->applicationsWithoutIdentityKey->count() - 5) . ' more' : '')]) }}
                </flux:text>
            @endif

        </div>
    @endif

    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Storage') }}</flux:heading>

        <x-table-scroll :label="__('Storage items')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->nonStaleItems as $item)
                        <flux:table.row :key="$item->id">
                            <flux:table.cell>{{ $item->application?->displayName() ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                            <flux:table.cell>{{ $this->volumeDisplayName($item) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <x-storage-size :item="$item" />
                            </flux:table.cell>
                            <flux:table.cell>
                                <x-storage-type :item="$item" />
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        @if ($this->staleItems->isNotEmpty())
                            {{-- All items are stale, they'll render in the expander below --}}
                        @else
                            <flux:table.row>
                                <flux:table.cell colspan="5">{{ __('No storage items discovered yet.') }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endif
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>

        @if ($this->staleItems->isNotEmpty())
            <div class="mt-4" data-test="stale-items-expander">
                <button type="button" wire:click="toggleStaleItems" class="flex items-center gap-2 text-sm font-medium text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white" data-test="stale-items-toggle">
                    <flux:icon :name="$this->showStaleItems ? 'chevron-up' : 'chevron-down'" variant="mini" class="size-4 shrink-0" />
                    <span>{{-- blade-formatter-disable --}}{{ count($this->staleItems) }} {{ Str::plural(__('stale mount'), count($this->staleItems)) }}{{-- blade-formatter-enable --}}</span>
                </button>

                @if ($this->showStaleItems)
                    <div class="mt-2">
                        <x-table-scroll :label="__('Stale storage items')">
                            <flux:table class="min-w-[48rem] lg:min-w-full">
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                                    <flux:table.column class="w-40">{{ __('Actions') }}</flux:table.column>
                                </flux:table.columns>

                                <flux:table.rows>
                                    @foreach ($this->staleItems as $item)
                                        @php
                                            // Check if this application can be dismissed (no non-stale storage items)
                                            $canDismiss = $item->application ? in_array($item->application->id, $this->dismissibleApplicationIds, true) : false;
                                        @endphp
                                        <flux:table.row :key="$item->id">
                                            <flux:table.cell>{{ $item->application?->displayName() ?? '—' }}</flux:table.cell>
                                            <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                            <flux:table.cell>{{ $this->volumeDisplayName($item) }}</flux:table.cell>
                                            <flux:table.cell align="end">
                                                <x-storage-size :item="$item" />
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <div class="flex flex-col gap-1">
                                                    <x-storage-type :item="$item" />
                                                    <flux:badge color="amber">{{ __('Stale') }}</flux:badge>
                                                    @if ($item->stale_since)
                                                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{-- blade-formatter-disable --}}{{ __('Stale since') }} {{ \App\Support\LocalTime::format($item->stale_since, 'M j, Y') }}{{-- blade-formatter-enable --}}</flux:text>
                                                    @endif
                                                </div>
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                @if ($canDismiss && $item->application)
                                                    <x-row-action danger icon="trash" wire:click="confirmDismissApplication({{ $item->application->id }})" data-test="application-dismiss">
                                                        {{ __('Dismiss') }}
                                                    </x-row-action>
                                                @endif
                                            </flux:table.cell>
                                        </flux:table.row>
                                    @endforeach
                                </flux:table.rows>
                            </flux:table>
                        </x-table-scroll>
                    </div>
                @endif
            </div>
        @endif
    </div>

    @if ($this->hostFact?->is_proxmox_guest && count($this->flaggedItems) > 0)
        <div class="mt-10">
            <div class="mb-3 flex flex-col items-start gap-2 sm:flex-row sm:items-center sm:justify-between">
                <flux:heading level="2">{{ __('Disk layout advisories') }}</flux:heading>
                <flux:badge color="amber" size="lg">{{-- blade-formatter-disable --}}{{ __('⚠') }} {{ count($this->flaggedItems) }} {{ Str::plural('item', count($this->flaggedItems)) }} on the {{ __('vzdump') }} disk{{-- blade-formatter-enable --}}</flux:badge>
            </div>

            @foreach ($this->flaggedItems as $flaggedItem)
                @php
                    $advisory = $this->diskLayoutAdvisories->firstWhere('storage_item_id', $flaggedItem->id);
                    $item = $flaggedItem;
                    $poolNames = $this->hostFact?->proxmox_storage_pools ?? [];
                    $lifecycleSteps = [\App\Enums\DiskLayoutAdvisoryStatus::DETECTED, \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED, \App\Enums\DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN, \App\Enums\DiskLayoutAdvisoryStatus::RESTORE_VERIFIED];
                    $currentStepIndex = array_search($advisory->status, $lifecycleSteps, true);
                @endphp

                <flux:card class="mb-4 overflow-hidden">
                    <div class="p-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0">
                                <flux:heading level="3" class="break-words">{{ $item->name }}</flux:heading>
                                <flux:text class="break-all">{{ $item->mount_path }}</flux:text>
                            </div>
                            <flux:badge :color="$advisory->status->badgeColor()" size="lg" class="shrink-0">
                                {{ $advisory->status->label() }}
                            </flux:badge>
                        </div>

                        @unless ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::STALE)
                            <div class="-mx-4 overflow-x-auto px-4 focus-visible:ring-2 focus-visible:ring-blue-500" data-test="advisory-stepper-scroll" tabindex="0" role="region" aria-label="{{ __('Advisory lifecycle') }}">
                                <div class="mt-4 flex min-w-max items-center gap-2 text-sm text-zinc-500">
                                    @foreach ($lifecycleSteps as $stepIndex => $step)
                                        @php $isDone = $currentStepIndex !== false && $currentStepIndex >= $stepIndex; @endphp
                                        <span :class="$isDone ? 'text-zinc-900 dark:text-white' : ''">
                                            @if ($isDone)
                                                <flux:icon.check-circle variant="mini" class="text-recovery-teal" />
                                            @else
                                                <flux:icon.circle variant="mini" class="text-zinc-300" />
                                            @endif
                                            {{ $step->label() }}
                                        </span>
                                        @if (!$loop->last)
                                            <flux:icon.arrow-right variant="mini" class="text-zinc-300" />
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                        @endunless

                        @if ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::STALE)
                            <flux:callout variant="warning" class="mt-4" icon="exclamation-triangle">
                                <flux:callout.heading>{{ __('This advisory has gone stale.') }}</flux:callout.heading>
                                <flux:callout.text>
                                    {{ __('The underlying classification or host facts may have changed. Re-check before re-running any scripts.') }}
                                </flux:callout.text>
                            </flux:callout>
                        @endif

                        @if ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::DETECTED)
                            <div class="mt-4 space-y-3">
                                <p class="text-sm text-zinc-600 dark:text-zinc-400">
                                    {{ __('This path is DERIVED/REGENERATABLE and shares a disk with the vzdump system disk. Generating a migration script will move it onto a dedicated disk excluded from backup.') }}
                                </p>

                                <div class="flex flex-wrap items-center gap-2">
                                    @if (count($poolNames) > 0)
                                        <flux:select wire:model="selectedPool.{{ $advisory->id }}" dusk="storage-pool-{{ $advisory->id }}" class="w-64">
                                            @foreach ($poolNames as $pool)
                                                <flux:select.option value="{{ $pool }}">{{ $pool }}
                                                </flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:button wire:click="generateScript({{ $advisory->id }})" variant="primary" data-test="generate-script-{{ $advisory->id }}">
                                            {{ __('Generate migration script') }}
                                        </flux:button>
                                    @else
                                        <flux:input wire:model.live="selectedPool.{{ $advisory->id }}" placeholder="{{ __('Enter the zfs or lvm pool name on which we can create new volume here') }}" class="w-64" data-test="storage-pool-input-{{ $advisory->id }}" />
                                        <flux:button wire:click="generateScript({{ $advisory->id }})" variant="primary" :disabled="($selectedPool[$advisory->id] ?? '') === ''" data-test="generate-script-{{ $advisory->id }}">
                                            {{ __('Generate migration script') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </div>
                        @endif

                        @if ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
                            <div class="mt-4 space-y-4">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if (count($poolNames) > 0)
                                        <flux:select wire:model="selectedPool.{{ $advisory->id }}" dusk="storage-pool-{{ $advisory->id }}" class="w-64">
                                            @foreach ($poolNames as $pool)
                                                <flux:select.option value="{{ $pool }}">{{ $pool }}
                                                </flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    @else
                                        <flux:input wire:model.live="selectedPool.{{ $advisory->id }}" placeholder="{{ __('Enter the zfs or lvm pool name on which we can create new volume here') }}" class="w-64" data-test="storage-pool-input-{{ $advisory->id }}" />
                                    @endif
                                    <flux:button wire:click="regenerateScript({{ $advisory->id }})" variant="outline" size="sm" :disabled="($selectedPool[$advisory->id] ?? '') === ''" data-test="regenerate-script-{{ $advisory->id }}">
                                        {{ __('Regenerate script') }}
                                    </flux:button>
                                </div>

                                {{-- Step 1: Host Script Card --}}
                                <flux:card class="p-4">
                                    <div class="mb-2 flex items-center justify-between">
                                        <flux:heading level="4" class="mb-0">
                                            {{ __('Host script — run on the Proxmox host (PVE)') }}
                                        </flux:heading>
                                        @if ($advisory->host_confirmed_at)
                                            <flux:badge color="emerald" size="sm">
                                                {{ __('Host step confirmed') }}
                                            </flux:badge>
                                        @endif
                                    </div>

                                    {{-- Host script preview --}}
                                    <div x-data="{
                                        copied: false,
                                        copy() {
                                            try {
                                                if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
                                                    navigator.clipboard.writeText(this.$refs.hostScript.innerText);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                } else {
                                                    const ta = document.createElement('textarea');
                                                    ta.value = this.$refs.hostScript.innerText;
                                                    document.body.appendChild(ta);
                                                    ta.select();
                                                    document.execCommand('copy');
                                                    document.body.removeChild(ta);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                }
                                            } catch (e) { this.copied = false; }
                                        }
                                    }" class="rounded-lg bg-zinc-900/10 p-4 dark:bg-zinc-900 mb-3">
                                        <pre x-ref="hostScript" class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre font-mono text-xs leading-relaxed text-zinc-800 dark:text-zinc-100">{{ $advisory->host_script_content ?? $advisory->script_content }}</pre>
                                    </div>

                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <flux:text class="text-xs text-zinc-500">{{-- blade-formatter-disable --}}{{ __('Generated') }}: {{ $advisory->generated_at?->diffForHumans() }}{{-- blade-formatter-enable --}}</flux:text>
                                        <div class="flex flex-wrap gap-2">
                                            <flux:button x-on:click="copy" variant="outline" size="sm" data-test="copy-host-script-{{ $advisory->id }}">
                                                <flux:icon.clipboard variant="mini" />
                                                <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'"></span>
                                            </flux:button>
                                            @if (!$advisory->host_confirmed_at)
                                                <flux:button wire:click="confirmHostRun({{ $advisory->id }})" variant="primary" size="sm" data-test="confirm-host-{{ $advisory->id }}">
                                                    {{ __('Host step done — continue to guest step') }}
                                                </flux:button>
                                            @endif
                                        </div>
                                    </div>
                                </flux:card>

                                {{-- Step 2: Guest Script Card --}}
                                <flux:card class="p-4" :class="$advisory->host_confirmed_at ? '' : 'opacity-50'">
                                    <div class="mb-2 flex items-center justify-between">
                                        <flux:heading level="4" class="mb-0">
                                            {{ __('Guest script — run inside the VM/LXC') }}
                                        </flux:heading>
                                    </div>

                                    @if (!$advisory->host_confirmed_at)
                                        <flux:callout variant="warning" class="mb-3" icon="exclamation-triangle">
                                            <flux:callout.heading>{{ __('Guest script locked') }}
                                            </flux:callout.heading>
                                            <flux:callout.text>
                                                {{ __('The guest script must not run before the host step — its mkfs target disk will not exist until the hypervisor script creates and attaches it. Confirm the host step first.') }}
                                            </flux:callout.text>
                                        </flux:callout>
                                    @endif

                                    {{-- Guest script preview --}}
                                    <div x-data="{
                                        copied: false,
                                        copy() {
                                            try {
                                                if (window.isSecureContext && typeof navigator.clipboard?.writeText === 'function') {
                                                    navigator.clipboard.writeText(this.$refs.guestScript.innerText);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                } else {
                                                    const ta = document.createElement('textarea');
                                                    ta.value = this.$refs.guestScript.innerText;
                                                    document.body.appendChild(ta);
                                                    ta.select();
                                                    document.execCommand('copy');
                                                    document.body.removeChild(ta);
                                                    this.copied = true;
                                                    setTimeout(() => this.copied = false, 2000);
                                                }
                                            } catch (e) { this.copied = false; }
                                        }
                                    }" class="rounded-lg bg-zinc-900/10 p-4 dark:bg-zinc-900 mb-3" :class="$advisory->host_confirmed_at ? '' : 'pointer-events-none'">
                                        <pre x-ref="guestScript" class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre font-mono text-xs leading-relaxed text-zinc-800 dark:text-zinc-100">{{ $advisory->guest_script_content }}</pre>
                                    </div>

                                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                        <flux:text class="text-xs text-zinc-500">{{-- blade-formatter-disable --}}{{ __('Generated') }}: {{ $advisory->generated_at?->diffForHumans() }}{{-- blade-formatter-enable --}}</flux:text>
                                        <div class="flex flex-wrap gap-2">
                                            <flux:button x-on:click="copy" variant="outline" size="sm" data-test="copy-guest-script-{{ $advisory->id }}" :disabled="! $advisory->host_confirmed_at">
                                                <flux:icon.clipboard variant="mini" />
                                                <span x-text="copied ? '{{ __('Copied') }}' : '{{ __('Copy') }}'"></span>
                                            </flux:button>
                                            @if ($advisory->host_confirmed_at)
                                                <flux:modal.trigger name="confirm-run-{{ $advisory->id }}">
                                                    <flux:button variant="primary" data-test="confirm-run-trigger-{{ $advisory->id }}">
                                                        <flux:icon.check variant="mini" />
                                                        {{ __('I\'ve run this') }}
                                                    </flux:button>
                                                </flux:modal.trigger>
                                            @endif
                                        </div>
                                    </div>
                                </flux:card>
                            </div>
                        @endif

                        @if ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN)
                            <div class="mt-4">
                                <flux:callout variant="success" icon="check-circle">
                                    <flux:callout.heading>{{ __('Marked as run') }}</flux:callout.heading>
                                    <flux:callout.text>
                                        {{ __('You confirmed running this migrations on') }}
                                        {{ \App\Support\LocalTime::format($advisory->confirmed_run_at) }}.
                                        {{ __('Actual restore-safety verification happens during Phase 8.') }}
                                    </flux:callout.text>
                                </flux:callout>

                                @if ($advisory->host_script_content || $advisory->guest_script_content)
                                    <div class="mt-4 space-y-4">
                                        <flux:card class="p-4">
                                            <flux:heading level="4" class="mb-2">
                                                {{ __('Host script — run on the Proxmox host (PVE)') }}</flux:heading>
                                            <pre class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->host_script_content }}</pre>
                                        </flux:card>
                                        <flux:card class="p-4">
                                            <flux:heading level="4" class="mb-2">
                                                {{ __('Guest script — run inside the VM/LXC') }}</flux:heading>
                                            <pre class="max-h-72 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->guest_script_content }}</pre>
                                        </flux:card>
                                    </div>
                                @elseif ($advisory->script_content)
                                    <pre class="mt-3 max-h-96 overflow-y-auto overflow-x-auto whitespace-pre rounded-lg bg-zinc-900/10 p-4 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ $advisory->script_content }}</pre>
                                @endif
                            </div>
                        @endif
                    </div>
                </flux:card>
            @endforeach

            @foreach ($this->diskLayoutAdvisories as $advisory)
                @if ($advisory->status === \App\Enums\DiskLayoutAdvisoryStatus::SCRIPT_GENERATED)
                    <flux:modal name="confirm-run-{{ $advisory->id }}" class="max-w-lg">
                        <form wire:submit="confirmRun({{ $advisory->id }})" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Run the migration scripts?') }}</flux:heading>
                                <flux:subheading>
                                    {{ __('Confirm you have manually run both the hypervisor script and the guest script for') }}
                                    {{ $advisory->storageItem->name }}.
                                    {{ __('This is an honest-system checkbox, not verification — Phase 8 will verify restore-safety.') }}
                                </flux:subheading>
                            </div>
                            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                                <flux:modal.close>
                                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>
                                <flux:button variant="primary" type="submit" data-test="confirm-run-{{ $advisory->id }}">
                                    {{ __('I\'ve run this') }}
                                </flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endif
            @endforeach
        </div>
    @endif

    <flux:modal name="confirm-server-delete" class="max-w-lg" wire:model="showDeleteServerModal" @close="closeDeleteServerModal">
        <form wire:submit="deleteServer" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this server?') }}</flux:heading>

                <flux:subheading>
                    {{ __('This removes the server and all Storvanta records for it — host facts, applications, storage items, classifications, plans, backup and restore records, verification runs, recovery scores, and advisories. The remote repository data is not deleted.') }}
                </flux:subheading>
            </div>

            <div class="space-y-3 text-sm">
                <div>
                    <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Repositories to be deleted') }}:</span>
                    <span data-test="server-delete-repository-count">{{ $this->repositoryCount }}</span>
                </div>
                <div>
                    <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Backup runs to be deleted') }}:</span>
                    <span data-test="server-delete-backup-count">{{ $this->backupCount }}</span>
                </div>
                <div>
                    <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Restore records to be deleted') }}:</span>
                    <span data-test="server-delete-restore-count">{{ $this->restoreCount }}</span>
                </div>
                <div class="p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                    <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                        {{ __('Deleting this server removes Storvanta\'s records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.') }}
                    </flux:text>
                </div>
            </div>

            <flux:button :href="route('recovery-kit.server', $server)" variant="filled" icon="arrow-down-tray">
                {{ __('Download recovery kit') }}
            </flux:button>

            <flux:input wire:model.live="deleteServerName" label="{{ __('Type the server name to confirm') }}" />

            <flux:checkbox wire:model.live="acknowledgeRemoteDeletion" :label="__('I understand the remote snapshots remain but become unreachable through Storvanta.')" data-test="acknowledge-remote-deletion" />

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit" data-test="confirm-delete-server" :disabled="!(trim($this->deleteServerName) === $this->server->name && $this->acknowledgeRemoteDeletion)">
                    {{ __('Delete server') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-accept-host-key" class="max-w-lg" wire:model="showAcceptHostKeyModal" @close="closeAcceptHostKeyModal">
        <form wire:submit="acceptHostKey" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Accept new host key?') }}</flux:heading>

                <flux:subheading class="mt-2">
                    {{ __('The server\'s SSH host key has changed since the last scan. This can happen after a server reinstall, OS upgrade, or SSH service regeneration.') }}
                </flux:subheading>

                @if ($server->host_key_fingerprint)
                    <div class="mt-4 p-3 rounded-lg bg-zinc-100 dark:bg-zinc-800">
                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                            {{ __('Current stored fingerprint:') }}</flux:text>
                        <flux:text class="font-mono text-sm break-all">{{ $server->host_key_fingerprint }}
                        </flux:text>
                    </div>
                @endif

                <flux:subheading class="mt-2 text-amber-600 dark:text-amber-400">
                    {{ __('Only proceed if you expect this change (e.g. you reinstalled the server). Accepting a changed key without verification could expose you to a man-in-the-middle attack.') }}
                </flux:subheading>
            </div>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit" loading="acceptHostKey" data-test="confirm-accept-host-key">
                    {{ __('Accept new host key') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-dismiss-application" class="max-w-lg" wire:model="confirmingDismissApplicationId" @close="$set('confirmingDismissApplicationId', null)">
        @php
            $dismissApp = $this->confirmingDismissApplicationId ? \App\Models\Application::find($this->confirmingDismissApplicationId) : null;
        @endphp
        @if ($dismissApp)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Dismiss this application?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to dismiss') }} <strong>{{ $dismissApp->displayName() }}</strong>.
                    </flux:subheading>

                    <div class="mt-4 p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                        <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                            {{ __('The application\'s storage history is kept but the application is hidden and excluded from future matching.') }}
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="application-dismiss-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="dismissApplication({{ $dismissApp->id }})" variant="danger" data-test="application-dismiss-confirm">
                        {{ __('Dismiss') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Exclude Stack Modal --}}
    <flux:modal name="confirm-exclude-stack" class="max-w-lg" wire:model="confirmingExcludeStackKey" @close="closeExcludeStackModal">
        @php
            [$excludeComposeProject, $excludeComposeWorkingDir] = $this->confirmingExcludeStackKey ? explode('|', $this->confirmingExcludeStackKey, 2) : [null, null];
            $excludeApps = $excludeComposeProject ? $this->server->applications()->where('compose_project', $excludeComposeProject)->where('compose_working_dir', $excludeComposeWorkingDir)->whereNull('archived_at')->get() : collect();
            $excludeServiceNames = $excludeApps->pluck('compose_service')->filter()->values()->all();
        @endphp
        @if ($excludeComposeProject)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Exclude this stack from backups?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to exclude') }} <strong>{{ $excludeComposeProject }}</strong>
                        @if ($excludeComposeWorkingDir !== '')
                            {{ __(' (') }}{{ $excludeComposeWorkingDir }}{{ __('') }}
                        @endif
                        {{ __(' from backups.') }}
                    </flux:subheading>

                    @if ($excludeServiceNames)
                        <div class="mt-3">
                            <flux:text class="text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ __('Affected services:') }}</flux:text>
                            <ul class="mt-1 list-disc list-inside text-sm text-zinc-600 dark:text-zinc-400">
                                @foreach ($excludeServiceNames as $service)
                                    <li>{{ $service }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="mt-4 p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                        <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                            {{ __('This will stop backing up the stack\'s storage items, compose files, and database dumps. The data remains on the server but will not be included in future backups.') }}
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="stack-exclude-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="excludeStack('{{ $excludeComposeProject }}', '{{ $excludeComposeWorkingDir }}')" variant="danger" data-test="stack-exclude-confirm">
                        {{ __('Exclude from backups') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Include Stack Modal --}}
    <flux:modal name="confirm-include-stack" class="max-w-lg" wire:model="confirmingIncludeStackKey" @close="closeIncludeStackModal">
        @php
            [$includeComposeProject, $includeComposeWorkingDir] = $this->confirmingIncludeStackKey ? explode('|', $this->confirmingIncludeStackKey, 2) : [null, null];
            $includeApps = $includeComposeProject ? $this->server->applications()->where('compose_project', $includeComposeProject)->where('compose_working_dir', $includeComposeWorkingDir)->whereNull('archived_at')->get() : collect();
            $includeServiceNames = $includeApps->pluck('compose_service')->filter()->values()->all();
        @endphp
        @if ($includeComposeProject)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Include this stack in backups?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to include') }} <strong>{{ $includeComposeProject }}</strong>
                        @if ($includeComposeWorkingDir !== '')
                            {{ __(' (') }}{{ $includeComposeWorkingDir }}{{ __('') }}
                        @endif
                        {{ __(' in backups.') }}
                    </flux:subheading>

                    @if ($includeServiceNames)
                        <div class="mt-3">
                            <flux:text class="text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ __('Affected services:') }}</flux:text>
                            <ul class="mt-1 list-disc list-inside text-sm text-zinc-600 dark:text-zinc-400">
                                @foreach ($includeServiceNames as $service)
                                    <li>{{ $service }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="mt-4 p-3 rounded-lg bg-emerald-50 dark:bg-emerald-950/40 ring-1 ring-emerald-200 dark:ring-emerald-900">
                        <flux:text class="text-sm text-emerald-700 dark:text-emerald-300">
                            {{ __('This will resume backing up the stack\'s storage items, compose files, and database dumps in future backups.') }}
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="stack-include-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="includeStack('{{ $includeComposeProject }}', '{{ $includeComposeWorkingDir }}')" variant="primary" data-test="stack-include-confirm">
                        {{ __('Include in backups') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Exclude Application Modal --}}
    <flux:modal name="confirm-exclude-application" class="max-w-lg" wire:model="confirmingExcludeApplicationId" @close="closeExcludeApplicationModal">
        @php
            $excludeApp = $this->confirmingExcludeApplicationId ? \App\Models\Application::find($this->confirmingExcludeApplicationId) : null;
        @endphp
        @if ($excludeApp)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Exclude this application from backups?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to exclude') }} <strong>{{ $excludeApp->displayName() }}</strong> {{ __('from backups.') }}
                    </flux:subheading>

                    @if ($excludeApp->compose_service)
                        <div class="mt-2">
                            <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                                {{ __('Compose service:') }} <code>{{ $excludeApp->compose_service }}</code>
                            </flux:text>
                        </div>
                    @endif

                    <div class="mt-4 p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                        <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                            {{ __('This will stop backing up the application\'s storage items, compose files, and database dumps. The data remains on the server but will not be included in future backups.') }}
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="application-exclude-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="excludeApplication({{ $excludeApp->id }})" variant="danger" data-test="application-exclude-confirm">
                        {{ __('Exclude from backups') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- Include Application Modal --}}
    <flux:modal name="confirm-include-application" class="max-w-lg" wire:model="confirmingIncludeApplicationId" @close="closeIncludeApplicationModal">
        @php
            $includeApp = $this->confirmingIncludeApplicationId ? \App\Models\Application::find($this->confirmingIncludeApplicationId) : null;
        @endphp
        @if ($includeApp)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Include this application in backups?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to include') }} <strong>{{ $includeApp->displayName() }}</strong> {{ __('in backups.') }}
                    </flux:subheading>

                    @if ($includeApp->compose_service)
                        <div class="mt-2">
                            <flux:text class="text-sm text-zinc-600 dark:text-zinc-400">
                                {{ __('Compose service:') }} <code>{{ $includeApp->compose_service }}</code>
                            </flux:text>
                        </div>
                    @endif

                    <div class="mt-4 p-3 rounded-lg bg-emerald-50 dark:bg-emerald-950/40 ring-1 ring-emerald-200 dark:ring-emerald-900">
                        <flux:text class="text-sm text-emerald-700 dark:text-emerald-300">
                            {{ __('This will resume backing up the application\'s storage items, compose files, and database dumps in future backups.') }}
                        </flux:text>
                    </div>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="application-include-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="includeApplication({{ $includeApp->id }})" variant="primary" data-test="application-include-confirm">
                        {{ __('Include in backups') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
