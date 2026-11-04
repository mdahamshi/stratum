<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupDriver;
use App\Enums\BackupStatus;
use App\Enums\DestinationCheckStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Http\Requests\StoreBackupDestinationRequest;
use App\Jobs\PurgeBackupRepositoryJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Rules\RetentionSetNotAllZero;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunCanceler;
use App\Services\Backup\BackupRunDeleter;
use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\DestinationConnectionTester;
use App\Support\ByteSize;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Backup Destinations')] class extends Component {
    use WithPagination;

    /**
     * Deep-linkable so other pages can send a user straight to Run History
     * (e.g. the plans page's FAILED-last-run callout) instead of to Destinations.
     */
    #[Url(as: 'tab', history: true)]
    public $activeTab = 'destinations';

    #[Url(as: 'backup', history: true)]
    public ?int $backupId = null;

    public $search = '';

    public $perPage = 10;

    public $historySearch = '';

    public $historyPerPage = 15;

    public $repoSearch = '';

    public $repoDestinationFilter = '';

    public $repoPerPage = 10;

    public $revealedRepositoryId = null;

    public $revealedPassword = null;

    public $showRevealPasswordModal = false;

    public $showDeleteRepositoryModal = false;

    #[Locked]
    public $deletingRepository = null;

    public $consentDeleteRepository = false;

    public $deleteOutcome = 'hide';

    public $showPurgeRepositoryModal = false;

    #[Locked]
    public ?BackupRepository $purgingRepository = null;

    public $purgePathConfirmation = '';

    public $repositoryBackupCountForDelete = 0;

    public $repositoryRestoreCountForDelete = 0;

    public ?BackupRepository $editingRetentionRepository = null;

    public int $keepDaily = 7;

    public int $keepWeekly = 4;

    public int $keepMonthly = 12;

    public bool $showRetentionModal = false;

    // Destination form state
    public $showCreateModal = false;

    public $showEditModal = false;

    public $showDeleteModal = false;

    #[Locked]
    public $editingDestination = null;

    public $deletingDestination = null;

    public $backupCountForDelete = 0;

    public $restoreCountForDelete = 0;

    public int $repositoryCountForDelete = 0;

    public $hasInFlightBackups = false;

    /** @var list<string> */
    public $serversWithPreferredDestination = [];

    public $consentDeleteDestination = false;

    public $showDeleteRunModal = false;

    public $deletingBackup = null;

    public $showCancelRunModal = false;

    public $cancelingBackup = null;

    public $name = '';

    public $driver = BackupDriver::S3->value;

    public $endpoint = '';

    public $bucket = '';

    public $region = '';

    public $accessKey = '';

    public $secretKey = '';

    public $path_prefix = '';

    public $keep_daily = 7;

    public $keep_weekly = 4;

    public $keep_monthly = 12;

    public $expandedBackupId = null;

    // Connection-test state. The verdict is deliberately ephemeral: it reports
    // on the values currently sitting in the form, so it is form feedback and
    // never an attribute of the destination.
    public $testServerId = '';

    public $testStatus = null;

    public $testMessage = null;

    public $testPhase = null;

    public $testElapsedMs = null;

    protected function rules(): array
    {
        return new StoreBackupDestinationRequest()->rules();
    }

    protected function validationAttributes(): array
    {
        return array_merge(
            new StoreBackupDestinationRequest()->attributes(),
            // The form holds the credentials as camelCase properties, so their
            // error copy has to be keyed the same way or the message leaks the
            // property name ("The accessKey field is required.").
            [
                'accessKey' => 'access key',
                'secretKey' => 'secret key',
            ],
        );
    }

    /**
     * Per-driver rules for the create and edit forms, keyed by this component's
     * camelCase property names.
     *
     * Mirrors StoreBackupDestinationRequest::destinationRules(), which is where
     * the required matrix comes from: it is derived from the fields
     * ResticRepository::build() actually reads. Only the credentials differ on
     * Per-field blank=keep semantics (Q3 — no all-or-nothing gate). On edit, each
     * field shows placeholder "Leave blank to keep current" and is nullable: blank
     * means keep that one stored credential, filled means rotate it. On create,
     * the fields stay required as today. `formRules()` uses the per-field matrix:
     * create => required, edit => nullable. `update()` only writes the
     * `access_key` / `secret_key` / `repository_password` keys whose submitted
     * value is non-blank.
     *
     * @return array<string, mixed>
     */
    private function formRules(): array
    {
        return StoreBackupDestinationRequest::livewireRules($this->driver, $this->editingDestination === null);
    }

    #[Computed]
    public function drivers(): array
    {
        return BackupDriver::cases();
    }

    /**
     * The only servers the probe may run from: the authenticated user's own
     * hosts that are currently CONNECTED.
     *
     * The action resolves its server out of this same collection rather than
     * querying on `testServerId`, so a hand-crafted id naming another user's
     * host — or a host of this user's that has since gone FAILED — simply is
     * not there and no probe is attempted.
     */
    #[Computed]
    public function connectedServers(): Collection
    {
        return Server::query()->where('user_id', Auth::id())->where('connection_status', ServerConnectionStatus::CONNECTED)->orderBy('name')->get()->each(fn(Server $server) => $this->authorize('view', $server));
    }

    #[Computed]
    public function destinations()
    {
        $query = BackupDestination::query()->where('user_id', Auth::id())->when($this->search, fn($q) => $q->where('name', 'like', "%{$this->search}%"))->orderBy('name');

        return $query->paginate($this->perPage);
    }

    #[Computed]
    public function hasInFlightBackupHistory(): bool
    {
        return Backup::query()
            ->whereHas('repository.destination', fn($q) => $q->where('user_id', Auth::id()))
            ->whereIn('status', [BackupStatus::QUEUED->value, BackupStatus::RUNNING->value])
            ->exists();
    }

    #[Computed]
    public function backupHistory()
    {
        $query = Backup::query()
            ->whereHas('repository.destination', fn($q) => $q->where('user_id', Auth::id()))
            ->with(['server.applications', 'repository.destination', 'plan', 'triggeredBy'])
            ->when($this->historySearch, function ($q) {
                $q->where(function ($query) {
                    $query
                        ->whereHas('server', fn($sq) => $sq->where('name', 'like', "%{$this->historySearch}%"))
                        ->orWhereHas('repository.destination', fn($dq) => $dq->where('name', 'like', "%{$this->historySearch}%"))
                        ->orWhere('snapshot_id', 'like', "%{$this->historySearch}%")
                        ->orWhereRaw('CAST(id AS TEXT) LIKE ?', ['%' . $this->historySearch . '%']);
                });
            })
            // A QUEUED row has NULL started_at and Postgres orders NULLs FIRST
            // on a DESC sort, so a run that never started would sort as most recent.
            ->orderByRaw('started_at desc nulls last, id desc');

        return $query->paginate($this->historyPerPage);
    }

    #[Computed]
    public function repositories()
    {
        $query = BackupRepository::query()
            ->with(['server', 'destination'])
            ->whereHas('server', fn($q) => $q->where('user_id', Auth::id()))
            ->when($this->repoSearch, function ($q) {
                $q->where(function ($query) {
                    $query->whereHas('server', fn($sq) => $sq->where('name', 'like', "%{$this->repoSearch}%"))->orWhere('path', 'like', "%{$this->repoSearch}%");
                });
            })
            ->when($this->repoDestinationFilter, fn($q) => $q->where('backup_destination_id', $this->repoDestinationFilter));

        return $query->orderBy('id')->paginate($this->repoPerPage);
    }

    #[Computed]
    public function hasAnyRepositories(): bool
    {
        return BackupRepository::query()->whereHas('server', fn($q) => $q->where('user_id', Auth::id()))->exists();
    }

    #[Computed]
    public function revealedRepository(): ?BackupRepository
    {
        return $this->revealedRepositoryId === null ? null : BackupRepository::query()->with('server')->whereHas('server', fn($q) => $q->where('user_id', Auth::id()))->find($this->revealedRepositoryId);
    }

    public function clearRepoFilters(): void
    {
        $this->repoSearch = '';
        $this->repoDestinationFilter = '';
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorize('create', BackupDestination::class);
        $this->resetForm();
        $this->showCreateModal = true;
    }

    public function store(AuditLogger $audit): void
    {
        $this->authorize('create', BackupDestination::class);

        $this->path_prefix = trim((string) $this->path_prefix, '/');

        $validated = $this->validate($this->formRules());

        $destination = BackupDestination::create([
            'user_id' => Auth::id(),
            'name' => $validated['name'],
            'driver' => $validated['driver'],
            'endpoint' => $validated['endpoint'] ?? null,
            'bucket' => $validated['bucket'] ?? null,
            'region' => $validated['region'] ?? null,
            'access_key' => $validated['accessKey'] ?? null,
            'secret_key' => $validated['secretKey'] ?? null,
            'path_prefix' => $validated['path_prefix'] ?? null,
            'keep_daily' => $validated['keep_daily'] ?? 7,
            'keep_weekly' => $validated['keep_weekly'] ?? 4,
            'keep_monthly' => $validated['keep_monthly'] ?? 12,
        ]);

        $audit->record(AuditAction::DESTINATION_CREATE, AuditResult::SUCCESS, BackupDestination::class, $destination->id, $destination->name);

        Flux::toast(text: __('Backup destination created'), variant: 'success');
        $this->showCreateModal = false;
        $this->resetForm();
    }

    public function edit(BackupDestination $destination): void
    {
        $this->authorize('update', $destination);
        $this->editingDestination = $destination;
        $this->name = $destination->name;
        $this->driver = $destination->driver;
        $this->endpoint = $destination->endpoint ?? '';
        $this->bucket = $destination->bucket ?? '';
        $this->region = $destination->region ?? '';
        $this->accessKey = '';
        $this->secretKey = '';
        $this->path_prefix = $destination->path_prefix ?? '';
        $this->keep_daily = $destination->keep_daily ?? 7;
        $this->keep_weekly = $destination->keep_weekly ?? 4;
        $this->keep_monthly = $destination->keep_monthly ?? 12;
        $this->resetConnectionTest();
        $this->showEditModal = true;
    }

    public function update(AuditLogger $audit, DestinationConnectionTester $tester): void
    {
        $this->authorize('update', $this->editingDestination);

        $this->path_prefix = trim((string) $this->path_prefix, '/');

        $validated = $this->validate($this->formRules());

        $updateData = [
            'name' => $validated['name'],
            'driver' => $validated['driver'],
            'endpoint' => $validated['endpoint'] ?? null,
            'bucket' => $validated['bucket'] ?? null,
            'region' => $validated['region'] ?? null,
            'keep_daily' => $validated['keep_daily'] ?? 7,
            'keep_weekly' => $validated['keep_weekly'] ?? 4,
            'keep_monthly' => $validated['keep_monthly'] ?? 12,
        ];

        // Per-field blank=keep: only write credentials if non-blank
        if (($validated['accessKey'] ?? '') !== '') {
            $updateData['access_key'] = $validated['accessKey'] ?? null;
        }
        if (($validated['secretKey'] ?? '') !== '') {
            $updateData['secret_key'] = $validated['secretKey'] ?? null;
        }

        $this->editingDestination->update($updateData);

        // Auto-run connection test if any credential was changed
        $changedCredentials = [];
        if (($validated['accessKey'] ?? '') !== '') {
            $changedCredentials[] = 'access_key';
        }
        if (($validated['secretKey'] ?? '') !== '') {
            $changedCredentials[] = 'secret_key';
        }

        $autoRanTest = false;
        if (!empty($changedCredentials) && $this->connectedServers->isNotEmpty()) {
            $serverIds = $this->editingDestination->repositories()->pluck('server_id');

            $server = $this->connectedServers->first(fn(Server $server) => $serverIds->contains($server->id));

            if ($server !== null) {
                $this->testServerId = $server->id;
                $this->testConnection($tester);
                $autoRanTest = true;
            }
        }

        $audit->record(AuditAction::DESTINATION_UPDATE, AuditResult::SUCCESS, BackupDestination::class, $this->editingDestination->id, $this->editingDestination->name);

        Flux::toast(text: __('Backup destination updated'), variant: 'success');

        // If we auto-ran a connection test, keep the modal open so the user
        // can see the result inline. Otherwise close and reset as usual.
        if (!$autoRanTest) {
            $this->showEditModal = false;
            $this->resetForm();
        }
    }

    public function confirmDelete(BackupDestination $destination): void
    {
        $this->authorize('delete', $destination);
        $this->deletingDestination = $destination;

        $counts = $destination->backupRestoreCounts();
        $this->backupCountForDelete = $counts['backups'];
        $this->restoreCountForDelete = $counts['restores'];
        $this->repositoryCountForDelete = BackupRepository::where('backup_destination_id', $destination->id)->count();
        $this->hasInFlightBackups = $destination
            ->backups()
            ->whereIn('status', [BackupStatus::QUEUED->value, BackupStatus::RUNNING->value])
            ->exists();
        $this->serversWithPreferredDestination = Server::query()->where('user_id', Auth::id())->where('preferred_backup_destination_id', $destination->id)->pluck('name')->all();

        $this->consentDeleteDestination = false;
        $this->showDeleteModal = true;
    }

    /**
     * Delete a backup destination.
     *
     * If the destination has no backup runs, it is deleted immediately (legacy
     * flow). If it has runs, the modal presents the backup-run count, the total
     * restore records that will cascade, and the explicit note that only
     * Storvanta's records are removed — nothing in the remote repository is
     * deleted. The user must tick a consent checkbox before the submit button
     * enables.
     *
     * The delete refuses (toast, no deletion) when:
     *  - any server has this destination as preferred_backup_destination_id
     *    (the toast names those servers so the user can re-point them first), or
     *  - any in-flight backup (QUEUED or RUNNING) references the destination.
     *
     * Re-validation: at submit time we re-query both conditions fresh from the
     * database, because a backup could start or a server could be re-pointed
     * between opening the modal and clicking Delete. If either check now blocks,
     * we audit-log FAILURE with the same context keys, show the existing danger
     * toasts, and return with the modal open.
     *
     * Backstop: the DB::transaction is wrapped in a try/catch for RuntimeException.
     * BackupRunDeleter throws RuntimeException for in-flight backups; if one
     * sneaks through the pre-check (race), we catch it, audit-log FAILURE with
     * {'blocked_by_in_flight': true}, show the in-flight toast, and return with
     * the modal open. Anything that is not a RuntimeException still bubbles.
     *
     * Otherwise, inside one DB::transaction: every backup of the destination is
     * deleted through BackupRunDeleter::delete() (which cascades its restores),
     * then the destination itself is deleted, and the action is audit-logged
     * with the deleted backup and restore counts.
     */
    public function delete(AuditLogger $audit): void
    {
        $destination = $this->deletingDestination;

        $this->authorize('delete', $destination);

        // Re-validate: fresh query for servers that now have this destination as preferred
        $serversWithPreferredDestination = Server::query()->where('user_id', Auth::id())->where('preferred_backup_destination_id', $destination->id)->pluck('name')->all();

        if ($serversWithPreferredDestination !== []) {
            $serverNames = implode(', ', $serversWithPreferredDestination);

            $audit->record(AuditAction::DESTINATION_DELETE, AuditResult::FAILURE, BackupDestination::class, $destination->id, $destination->name, ['blocked_by_servers' => $serversWithPreferredDestination]);

            Flux::toast(
                variant: 'danger',
                text: __('This destination cannot be deleted: it is the preferred backup destination for server(s) :names. Re-point them first.', [
                    'names' => $serverNames,
                ]),
            );

            return;
        }

        // Re-validate: fresh query for in-flight backups (QUEUED or RUNNING)
        $hasInFlightBackups = $destination
            ->backups()
            ->whereIn('status', [BackupStatus::QUEUED->value, BackupStatus::RUNNING->value])
            ->exists();

        if ($hasInFlightBackups) {
            $audit->record(AuditAction::DESTINATION_DELETE, AuditResult::FAILURE, BackupDestination::class, $destination->id, $destination->name, ['blocked_by_in_flight' => true]);

            Flux::toast(variant: 'danger', text: __('This destination cannot be deleted: it has in-flight backup run(s) (QUEUED or RUNNING). Wait for them to complete or delete those runs first.'));

            return;
        }

        // Re-validate: fresh query for in-flight restores (QUEUED or RUNNING) on backups of this destination
        $hasInFlightRestores = Restore::whereHas('backup.repository', fn($q) => $q->where('backup_destination_id', $destination->id))
            ->whereIn('status', [RestoreStatus::QUEUED->value, RestoreStatus::RUNNING->value])
            ->exists();

        if ($hasInFlightRestores) {
            $audit->record(AuditAction::DESTINATION_DELETE, AuditResult::FAILURE, BackupDestination::class, $destination->id, $destination->name, ['blocked_by_in_flight_restore' => true]);

            Flux::toast(variant: 'danger', text: __('This destination cannot be deleted: it has in-flight restore(s) (QUEUED or RUNNING). Wait for them to finish or delete those restores first.'));

            return;
        }

        if (($this->backupCountForDelete > 0 || $this->repositoryCountForDelete > 0) && !$this->consentDeleteDestination) {
            Flux::toast(variant: 'danger', text: __('You must confirm that you understand this action deletes Storvanta records only.'));

            return;
        }

        try {
            DB::transaction(function () use ($destination, $audit): void {
                $backupIds = $destination->backups()->pluck('backups.id')->all();

                foreach ($backupIds as $backupId) {
                    $backup = Backup::find($backupId);
                    if ($backup) {
                        $deleter = app(BackupRunDeleter::class);
                        // Destination deletion is record-only: the remote snapshot is untouched.
                        $deleter->deleteRecordOnly($backup);
                    }
                }

                $deletedBackupCount = $this->backupCountForDelete;
                $deletedRestoreCount = $this->restoreCountForDelete;

                $destination->delete();

                $audit->record(AuditAction::DESTINATION_DELETE, AuditResult::SUCCESS, BackupDestination::class, $destination->id, $destination->name, [
                    'deleted_repository_count' => $this->repositoryCountForDelete,
                    'deleted_backup_count' => $deletedBackupCount,
                    'deleted_restore_count' => $deletedRestoreCount,
                ]);
            });
        } catch (RuntimeException $e) {
            $audit->record(AuditAction::DESTINATION_DELETE, AuditResult::FAILURE, BackupDestination::class, $destination->id, $destination->name, ['blocked_by_in_flight' => true]);

            Flux::toast(variant: 'danger', text: __('This destination cannot be deleted: it has in-flight backup run(s) (QUEUED or RUNNING). Wait for them to complete or delete those runs first.'));

            return;
        }

        Flux::toast(text: __('Backup destination deleted'), variant: 'success');
        $this->showDeleteModal = false;
        $this->deletingDestination = null;
        $this->backupCountForDelete = 0;
        $this->restoreCountForDelete = 0;
        $this->repositoryCountForDelete = 0;
        $this->hasInFlightBackups = false;
        $this->serversWithPreferredDestination = [];
        $this->consentDeleteDestination = false;
    }

    public function confirmDeleteRun(Backup $backup): void
    {
        $this->authorize('delete', $backup);
        $this->deletingBackup = $backup;
        $this->showDeleteRunModal = true;
    }

    public function deleteRun(AuditLogger $audit): void
    {
        $backup = $this->deletingBackup;

        $this->authorize('delete', $backup);

        $deleter = app(BackupRunDeleter::class);

        try {
            $deleter->delete($backup);
        } catch (RuntimeException $e) {
            $audit->record(AuditAction::BACKUP_RUN, AuditResult::FAILURE, Backup::class, $backup->id, "Backup run #{$backup->id}", ['error' => $e->getMessage(), 'snapshot_id' => $backup->snapshot_id]);

            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        Flux::toast(text: __('Backup run deleted'), variant: 'success');
        $this->showDeleteRunModal = false;
        $this->deletingBackup = null;
    }

    public function closeDeleteRunModal(): void
    {
        $this->showDeleteRunModal = false;
        $this->deletingBackup = null;
    }

    public function confirmCancelRun(Backup $backup): void
    {
        $this->authorize('delete', $backup);
        $this->cancelingBackup = $backup;
        $this->showCancelRunModal = true;
    }

    public function cancelRun(AuditLogger $audit): void
    {
        $backup = $this->cancelingBackup;

        $this->authorize('delete', $backup);

        // Re-validate: fresh query to ensure the run is still cancelable at submit time
        $freshBackup = Backup::whereKey($backup->getKey())->first();

        if ($freshBackup === null || !in_array($freshBackup->status, [BackupStatus::QUEUED, BackupStatus::RUNNING], true)) {
            Flux::toast(text: __('The run is no longer queued'), variant: 'warning');
            $this->showCancelRunModal = false;
            $this->cancelingBackup = null;

            return;
        }

        $canceler = app(BackupRunCanceler::class);
        $canceler->cancel($freshBackup);

        Flux::toast(text: __('Backup run canceled'), variant: 'success');
        $this->showCancelRunModal = false;
        $this->cancelingBackup = null;
    }

    public function closeCancelRunModal(): void
    {
        $this->showCancelRunModal = false;
        $this->cancelingBackup = null;
    }

    /**
     * Probe the destination currently described by this form, synchronously.
     *
     * The build, the `restic cat config` call and the interpretation of its
     * output all belong to DestinationConnectionTester (GF-26a); this only
     * hands it a transient destination plus the chosen server and renders the
     * verdict. Nothing is queued and nothing is persisted: on a create the
     * destination does not exist yet, and on an edit the stored row is not this
     * form's business — the probe must not write before the user saves.
     */
    public function testConnection(DestinationConnectionTester $tester): void
    {
        if ($this->editingDestination instanceof BackupDestination) {
            $this->authorize('update', $this->editingDestination);
        }

        $server = $this->connectedServers->firstWhere('id', (int) $this->testServerId);
        // No server chosen, or one outside this user's connected set: the
        // dropdown disables the button, so this is the fail-closed backstop.
        if (!$server instanceof Server) {
            return;
        }

        $repository = $this->editingDestination?->repositories()->where('server_id', $server->id)->first();

        if ($repository === null) {
            $this->testStatus = DestinationCheckStatus::FAILED->value;
            $this->testMessage = __('Save this destination and assign it to the server before testing its repository.');
            $this->testPhase = null;
            $this->testElapsedMs = null;

            return;
        }

        $result = $tester->test($server, $this->probeDestination(), $repository);

        $this->testStatus = $result->status->value;
        $this->testMessage = $result->status === DestinationCheckStatus::FAILED ? $result->message() : null;
        $this->testPhase = $result->phase?->name;
        $this->testElapsedMs = $result->elapsedMs;
    }

    /**
     * The verdict belongs to the host that produced it, so a different choice
     * must not keep displaying the previous server's result.
     */
    public function updatedTestServerId(): void
    {
        $this->testStatus = null;
        $this->testMessage = null;
        $this->testPhase = null;
        $this->testElapsedMs = null;
    }

    /**
     * The three verdicts as the user reads them. Only FAILED carries a reason;
     * the two successful outcomes are facts about the repository, not prose.
     */
    #[Computed]
    public function testResultMessage(): ?string
    {
        $status = DestinationCheckStatus::tryFrom((string) $this->testStatus);

        if ($status === null) {
            return null;
        }

        return DestinationCheckResult::verdictMessage($status, $this->testMessage, $this->testPhase, $this->testElapsedMs);
    }

    public function updatedRepoSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRepoDestinationFilter(): void
    {
        $this->resetPage();
    }

    public function updatedRepoPerPage(): void
    {
        $this->resetPage();
    }

    public function revealPassword(BackupRepository $repository, AuditLogger $audit): void
    {
        $this->authorize('view', $repository);

        $this->revealedRepositoryId = $repository->id;
        $this->revealedPassword = $repository->repository_password;
        $this->showRevealPasswordModal = true;

        $audit->record(AuditAction::REPOSITORY_PASSWORD_REVEAL, AuditResult::SUCCESS, BackupRepository::class, $repository->id, $repository->path);
    }

    public function reveal(BackupRepository $repository, AuditLogger $audit): void
    {
        $this->revealPassword($repository, $audit);
    }

    public function revealRepositoryPassword(BackupRepository $repository, AuditLogger $audit): void
    {
        $this->revealPassword($repository, $audit);
    }

    public function revealRepository(BackupRepository $repository, AuditLogger $audit): void
    {
        $this->revealPassword($repository, $audit);
    }

    public function closeRevealPasswordModal(): void
    {
        $this->showRevealPasswordModal = false;
        $this->revealedRepositoryId = null;
        $this->revealedPassword = null;
    }

    public function testRepository(BackupRepository $repository, DestinationConnectionTester $tester): void
    {
        $this->authorize('update', $repository);

        if ($repository->server->connection_status !== ServerConnectionStatus::CONNECTED) {
            Flux::toast(variant: 'danger', text: __('The repository server is not connected; reconnect the server before testing.'));

            return;
        }

        $result = $tester->test($repository->server, $repository->destination, $repository);
        $repository->recordCheck($result->status);

        Flux::toast(variant: $result->status === DestinationCheckStatus::FAILED ? 'danger' : 'success', text: DestinationCheckResult::verdictMessage($result->status, $result->message(), $result->phase?->name, $result->elapsedMs));
    }

    public function testRepo(BackupRepository $repository, DestinationConnectionTester $tester): void
    {
        $this->testRepository($repository, $tester);
    }

    public function editRetention(BackupRepository $repository): void
    {
        $this->authorize('update', $repository);

        $this->editingRetentionRepository = $repository;
        $this->keepDaily = $repository->keep_daily;
        $this->keepWeekly = $repository->keep_weekly;
        $this->keepMonthly = $repository->keep_monthly;
        $this->showRetentionModal = true;
    }

    public function closeRetentionModal(): void
    {
        $this->showRetentionModal = false;
        $this->editingRetentionRepository = null;
        $this->keepDaily = 7;
        $this->keepWeekly = 4;
        $this->keepMonthly = 12;
    }

    public function saveRetention(AuditLogger $audit): void
    {
        $repository = $this->editingRetentionRepository;

        if (!$repository instanceof BackupRepository) {
            return;
        }

        $this->authorize('update', $repository);

        $validated = $this->validate([
            'keepDaily' => ['required', 'integer', 'min:0', 'max:366', new RetentionSetNotAllZero('keepDaily', 'keepWeekly', 'keepMonthly')],
            'keepWeekly' => ['required', 'integer', 'min:0', 'max:52'],
            'keepMonthly' => ['required', 'integer', 'min:0', 'max:12'],
        ]);

        $before = [
            'keep_daily' => $repository->keep_daily,
            'keep_weekly' => $repository->keep_weekly,
            'keep_monthly' => $repository->keep_monthly,
        ];

        $repository->update([
            'keep_daily' => $validated['keepDaily'],
            'keep_weekly' => $validated['keepWeekly'],
            'keep_monthly' => $validated['keepMonthly'],
        ]);

        $audit->record(
            AuditAction::REPOSITORY_RETENTION_UPDATE,
            AuditResult::SUCCESS,
            BackupRepository::class,
            $repository->id,
            $repository->path,
            [
                'before' => $before,
                'after' => [
                    'keep_daily' => $validated['keepDaily'],
                    'keep_weekly' => $validated['keepWeekly'],
                    'keep_monthly' => $validated['keepMonthly'],
                ],
            ],
            Auth::id(),
        );

        Flux::toast(text: __('Repository retention updated'), variant: 'success');
        $this->closeRetentionModal();
    }

    public function confirmPurgeRepository(BackupRepository $repository): void
    {
        $this->authorize('update', $repository);

        $this->purgingRepository = $repository;
        $this->purgePathConfirmation = '';
        $this->showPurgeRepositoryModal = true;
    }

    public function confirmPurge(BackupRepository $repository): void
    {
        $this->confirmPurgeRepository($repository);
    }

    public function closePurgeRepositoryModal(): void
    {
        $this->showPurgeRepositoryModal = false;
        $this->purgingRepository = null;
        $this->purgePathConfirmation = '';
    }

    public function purgeRepository(): void
    {
        $repository = $this->purgingRepository;

        if (!$repository instanceof BackupRepository) {
            return;
        }

        $this->authorize('update', $repository);

        if ($this->purgePathConfirmation !== $repository->path) {
            Flux::toast(variant: 'danger', text: __('The typed path does not match the repository path.'));

            return;
        }

        $refusal = $repository->purgeRefusal();

        if ($refusal !== null) {
            Flux::toast(variant: 'danger', text: $refusal);

            return;
        }

        PurgeBackupRepositoryJob::dispatch($repository->id, Auth::id());

        Flux::toast(text: __('Repository purge queued'), variant: 'success');

        $this->showPurgeRepositoryModal = false;
        $this->purgingRepository = null;
        $this->purgePathConfirmation = '';
    }

    public function purge(?BackupRepository $repository = null): void
    {
        if ($repository instanceof BackupRepository) {
            $this->confirmPurgeRepository($repository);
        } else {
            $this->purgeRepository();
        }
    }

    public function confirmDeleteRepository(BackupRepository $repository): void
    {
        $this->authorize('delete', $repository);

        $this->deletingRepository = $repository;
        $counts = $repository->backupRestoreCounts();
        $this->repositoryBackupCountForDelete = $counts['backups'];
        $this->repositoryRestoreCountForDelete = $counts['restores'];
        $this->consentDeleteRepository = false;
        $this->resetDeleteOutcome();
        $this->showDeleteRepositoryModal = true;
    }

    public function confirmDeleteRepo(BackupRepository $repository): void
    {
        $this->confirmDeleteRepository($repository);
    }

    public function closeDeleteRepositoryModal(): void
    {
        $this->showDeleteRepositoryModal = false;
        $this->deletingRepository = null;
        $this->repositoryBackupCountForDelete = 0;
        $this->repositoryRestoreCountForDelete = 0;
        $this->consentDeleteRepository = false;
        $this->resetDeleteOutcome();
    }

    protected function resetDeleteOutcome(): void
    {
        $this->deleteOutcome = 'hide';
    }

    protected function isPermanentDelete(): bool
    {
        return $this->deleteOutcome === 'forget';
    }

    public function deleteRepository(AuditLogger $audit): void
    {
        $repository = $this->deletingRepository;

        if (!$repository instanceof BackupRepository) {
            return;
        }

        $this->authorize('delete', $repository);

        if ($repository->isPreferredForServer()) {
            Flux::toast(variant: 'danger', text: __('This repository cannot be deleted: it is the preferred backup repository for this server.'));

            return;
        }

        if (!$this->consentDeleteRepository) {
            Flux::toast(variant: 'danger', text: __('You must confirm that you understand this deletes Storvanta records only.'));

            return;
        }

        if ($repository->hasInFlightRestore()) {
            Flux::toast(variant: 'danger', text: __('Cannot delete the repository while a restore is queued or running. Wait for it to finish or delete the restore first.'));

            return;
        }

        if ($repository->hasInFlightBackup()) {
            Flux::toast(variant: 'danger', text: __('Cannot delete the repository while a backup is queued or running. Wait for it to finish or delete the backup first.'));

            return;
        }

        $counts = $repository->backupRestoreCounts();
        $deletedBackupCount = $counts['backups'];
        $deletedRestoreCount = $counts['restores'];

        try {
            DB::transaction(function () use ($repository): void {
                foreach ($repository->backups()->get() as $backup) {
                    app(BackupRunDeleter::class)->deleteRecordOnly($backup);
                }

                if ($this->isPermanentDelete()) {
                    $repository->forceDelete();
                } else {
                    $repository->delete();
                }
            });
        } catch (RuntimeException $e) {
            $audit->record(AuditAction::REPOSITORY_DELETE, AuditResult::FAILURE, BackupRepository::class, $repository->id, $repository->path, ['blocked_by_in_flight' => true], Auth::id());

            Flux::toast(variant: 'danger', text: __('Cannot delete the repository while a backup is queued or running. Wait for it to finish or delete the backup first.'));

            return;
        }

        $audit->record(
            AuditAction::REPOSITORY_DELETE,
            AuditResult::SUCCESS,
            BackupRepository::class,
            $repository->id,
            $repository->path,
            [
                'deleted_backup_count' => $deletedBackupCount,
                'deleted_restore_count' => $deletedRestoreCount,
            ],
            Auth::id(),
        );

        if ($this->isPermanentDelete()) {
            Flux::toast(text: __('Repository forgotten permanently'), variant: 'success');
        } else {
            Flux::toast(text: __('Repository deleted'), variant: 'success');
        }
        $this->showDeleteRepositoryModal = false;
        $this->deletingRepository = null;
        $this->repositoryBackupCountForDelete = 0;
        $this->repositoryRestoreCountForDelete = 0;
        $this->consentDeleteRepository = false;
        $this->resetDeleteOutcome();
    }

    public function deleteRepo(AuditLogger $audit): void
    {
        $this->deleteRepository($audit);
    }

    public function setActiveTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetPage();
    }

    public function toggleDetails(int $backupId): void
    {
        $this->expandedBackupId = $this->expandedBackupId === $backupId ? null : $backupId;
    }

    public function mount(): void
    {
        if ($this->backupId === null) {
            return;
        }

        $backup = Backup::query()->whereHas('repository.destination', fn($q) => $q->where('user_id', Auth::id()))->whereKey($this->backupId)->first();

        if (!$backup instanceof Backup) {
            // Unknown or foreign id: ignore and leave the default destinations tab.
            $this->activeTab = 'destinations';
            $this->backupId = null;

            return;
        }

        $this->activeTab = 'history';
        $this->expandedBackupId = $this->backupId;

        // Compute the page that contains this backup under the history query's
        // ordering (started_at desc nulls last, id desc) and historyPerPage.
        $orderedIds = Backup::query()->whereHas('repository.destination', fn($q) => $q->where('user_id', Auth::id()))->orderByRaw('started_at desc nulls last, id desc')->pluck('id')->all();

        $index = array_search($this->backupId, $orderedIds, true);

        if ($index === false) {
            $this->setPage(1);

            return;
        }

        $perPage = max(1, (int) $this->historyPerPage);
        $page = (int) floor($index / $perPage) + 1;

        $this->setPage($page);
    }

    public function closeCreateModal(): void
    {
        $this->showCreateModal = false;
        $this->resetForm();
    }

    public function closeEditModal(): void
    {
        $this->showEditModal = false;
        $this->resetForm();
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deletingDestination = null;
        $this->backupCountForDelete = 0;
        $this->restoreCountForDelete = 0;
        $this->repositoryCountForDelete = 0;
        $this->hasInFlightBackups = false;
        $this->serversWithPreferredDestination = [];
        $this->consentDeleteDestination = false;
    }

    private function resetForm(): void
    {
        $this->name = '';
        $this->driver = BackupDriver::S3->value;
        $this->endpoint = '';
        $this->bucket = '';
        $this->region = '';
        $this->accessKey = '';
        $this->secretKey = '';
        $this->path_prefix = '';
        $this->keep_daily = 7;
        $this->keep_weekly = 4;
        $this->keep_monthly = 12;
        $this->editingDestination = null;
        $this->resetConnectionTest();
        $this->resetValidation();
    }

    /**
     * A destination model for the probe: the typed form values, never a write.
     *
     * Credentials are the interesting part. On create there is nothing stored
     * yet, so the typed values are all there is — which is why a blank field
     * stays blank here and surfaces as the tester's own failure. On edit a blank
     * field means "unchanged", and the stored value (decrypted by the cast) is
     * the honest answer to give the probe. A typed value always wins, so
     * retyping a key tests the new key rather than the saved one.
     */
    private function probeDestination(): BackupDestination
    {
        $saved = $this->editingDestination;

        return new BackupDestination([
            'name' => $this->name,
            'driver' => $this->driver,
            'endpoint' => $this->endpoint !== '' ? $this->endpoint : null,
            'bucket' => $this->bucket !== '' ? $this->bucket : null,
            'region' => $this->region !== '' ? $this->region : null,
            'access_key' => $this->probeCredential($this->accessKey, $saved?->access_key),
            'secret_key' => $this->probeCredential($this->secretKey, $saved?->secret_key),
            'path_prefix' => $this->path_prefix !== '' ? $this->path_prefix : null,
        ]);
    }

    private function probeCredential(string $typed, ?string $stored): ?string
    {
        return $typed !== '' ? $typed : $stored;
    }

    private function resetConnectionTest(): void
    {
        $this->testServerId = '';
        $this->testStatus = null;
        $this->testMessage = null;
        $this->testPhase = null;
        $this->testElapsedMs = null;
    }

    public function getManifestSize(Backup $backup): string
    {
        if (!$backup->manifest || !isset($backup->manifest['snapshot'])) {
            return '—';
        }

        $snapshot = $backup->manifest['snapshot'];

        if (isset($snapshot['total_bytes'])) {
            return ByteSize::from($snapshot['total_bytes'])->toNullableHuman();
        }

        if (isset($snapshot['bytes_added'])) {
            return ByteSize::from($snapshot['bytes_added'])->toNullableHuman();
        }

        return '—';
    }

    public function getDbDumpStatus(Backup $backup): array
    {
        if (!$backup->manifest || !isset($backup->manifest['db_dumps'])) {
            return [];
        }

        return $backup->manifest['db_dumps'];
    }

    public function dbDumpApplicationLabel(\App\Models\Backup $backup, array $dump): string
    {
        $container = $dump['container_name'] ?? ($dump['container'] ?? ($dump['slug'] ?? null));

        $application = $backup->server?->applications?->firstWhere('container_name', $container);

        return $application?->name ?? 'unknown-application';
    }

    public function composeStackLabel(\App\Models\Backup $backup, array $entry): string
    {
        $server = $backup->server;

        if ($server === null) {
            return 'unknown-compose-project';
        }

        $server->loadMissing('applications');

        $applications = $server->applications;

        if (!($applications instanceof \Illuminate\Support\Collection) || $applications->isEmpty()) {
            return 'unknown-compose-project';
        }

        $labels = \App\Services\StorageDiscovery\ApplicationNaming::projectLabels($server->getKey(), \App\Services\StorageDiscovery\ApplicationNaming::factsFor($applications));

        return $labels[$entry['project'] ?? 'unknown'] ?? 'unknown-compose-project';
    }

    public function getComposeFiles(Backup $backup): array
    {
        if (!$backup->manifest || !isset($backup->manifest['compose_files'])) {
            return [];
        }

        return $backup->manifest['compose_files'];
    }

    public function getDbDumpStatusColor(string $status): string
    {
        return match ($status) {
            'ok' => 'green',
            'verified' => 'teal',
            'skipped' => 'amber',
            'failed' => 'red',
            default => 'gray',
        };
    }
};
?>

<section class="w-full">
    <div class="flex flex-col gap-3 items-start sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Backups') }}</flux:heading>
            <flux:subheading>{{ __('Manage backup destinations and view run history') }}</flux:subheading>
        </div>
        @if ($activeTab === 'destinations')
            <flux:button variant="primary" wire:click="create" data-test="create-destination" icon="plus">
                {{ __('Add Destination') }}
            </flux:button>
        @endif
    </div>

    {{-- Tab Navigation --}}
    <div class="mb-6 border-b border-zinc-200 dark:border-zinc-700">
        <nav class="-mb-px flex space-x-8" aria-label="Tabs" role="tablist">
            <button wire:click="setActiveTab('destinations')" role="tab" aria-selected="{{ $activeTab === 'destinations' ? 'true' : 'false' }}" class="{{ $activeTab === 'destinations' ? 'border-access-blue text-access-blue' : 'border-transparent text-zinc-500 hover:text-zinc-700 hover:border-zinc-300 dark:hover:text-zinc-300 dark:hover:border-zinc-600' }} py-4 px-1 border-b-2 font-medium text-sm" data-test="tab-destinations">
                {{ __('Destinations') }}
            </button>
            <button wire:click="setActiveTab('history')" role="tab" aria-selected="{{ $activeTab === 'history' ? 'true' : 'false' }}" class="{{ $activeTab === 'history' ? 'border-access-blue text-access-blue' : 'border-transparent text-zinc-500 hover:text-zinc-700 hover:border-zinc-300 dark:hover:text-zinc-300 dark:hover:border-zinc-600' }} py-4 px-1 border-b-2 font-medium text-sm" data-test="tab-history">
                {{ __('Run History') }}
            </button>
            <button wire:click="setActiveTab('repositories')" role="tab" aria-selected="{{ $activeTab === 'repositories' ? 'true' : 'false' }}" class="{{ $activeTab === 'repositories' ? 'border-access-blue text-access-blue' : 'border-transparent text-zinc-500 hover:text-zinc-700 hover:border-zinc-300 dark:hover:text-zinc-300 dark:hover:border-zinc-600' }} py-4 px-1 border-b-2 font-medium text-sm" data-test="tab-repositories">
                {{ __('Repositories') }}
            </button>
        </nav>
    </div>

    {{-- Destinations Panel --}}
    @if ($activeTab === 'destinations')
        <div class="mb-4">
            <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ __('Search destinations...') }}" icon="magnifying-glass" class="max-w-md" />
        </div>

        @if ($this->destinations->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />
                <flux:heading level="2" class="mt-4">{{ __('No backup destinations yet') }}</flux:heading>
                <flux:text class="mt-2 max-w-sm">
                    {{ __('Add a destination to store your backups. Supports S3, B2, R2, Wasabi, MinIO, and Hetzner.') }}
                </flux:text>
                <flux:button variant="primary" wire:click="create" class="mt-6" data-test="create-first-destination" icon="plus">
                    {{ __('Add your first destination') }}
                </flux:button>
            </div>
        @else
            <x-table-scroll :label="__('Backup destinations')">
                <flux:table class="min-w-[56rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Name') }}</flux:table.column>
                        <flux:table.column>{{ __('Driver') }}</flux:table.column>
                        <flux:table.column>{{ __('Endpoint') }}</flux:table.column>
                        <flux:table.column>{{ __('Bucket') }}</flux:table.column>
                        <flux:table.column>{{ __('Region') }}</flux:table.column>
                        <flux:table.column>{{ __('Repositories') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->destinations as $destination)
                            <flux:table.row :key="$destination->id">
                                <flux:table.cell>{{ $destination->name }}</flux:table.cell>
                                <flux:table.cell>
                                    @php
                                        $destinationDriverDefinition = \App\Services\Backup\Drivers\DriverRegistry::for($destination->getDriverEnum());
                                    @endphp
                                    <flux:badge :color="$destinationDriverDefinition->badgeColor() ?? 'slate'">
                                        {{ $destinationDriverDefinition->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $destination->endpoint ?? '—' }}
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $destination->bucket ?? '—' }}
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $destination->region ?? '—' }}
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span data-test="destination-repositories-{{ $destination->id }}">{{ $destination->repositories()->count() }}</span>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="flex items-center gap-2 justify-end">
                                        <flux:button size="sm" variant="outline" icon="pencil-square" class="row-action" wire:click="edit({{ $destination->id }})" data-test="edit-destination-{{ $destination->id }}">
                                            {{ __('Edit') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="trash" class="row-action-danger" wire:click="confirmDelete({{ $destination->id }})" data-test="delete-destination-{{ $destination->id }}">
                                            {{ __('Delete') }}
                                        </flux:button>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>

            {{ $this->destinations->links() }}
        @endif

        {{-- Create Modal --}}
        <flux:modal name="create-destination" wire:model="showCreateModal" @close="closeCreateModal" class="max-w-2xl">
            <form wire:submit="store" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Add Backup Destination') }}</flux:heading>
                    <flux:subheading>{{ __('Configure a new S3-compatible backup destination') }}</flux:subheading>
                </div>

                @include('pages.backups.partials.destination-form', [
                    'drivers' => $this->drivers,
                    'editingDestination' => null,
                ])

                @include('pages.backups.partials.destination-test-connection')

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" loading="store" data-test="confirm-create-destination">
                        {{ __('Create destination') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Edit Modal --}}
        <flux:modal name="edit-destination" wire:model="showEditModal" @close="closeEditModal" class="max-w-2xl">
            <form wire:submit="update" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Edit Backup Destination') }}</flux:heading>
                    <flux:subheading>{{ __('Update destination configuration') }}</flux:subheading>
                </div>

                @include('pages.backups.partials.destination-form', [
                    'drivers' => $this->drivers,
                    'editingDestination' => $this->editingDestination,
                ])

                <div data-test="edit-pinned-location-note" class="p-3 rounded-lg bg-zinc-50 dark:bg-zinc-900/40 ring-1 ring-zinc-200 dark:ring-zinc-700">
                    <flux:text class="text-sm text-zinc-600 dark:text-zinc-300">
                        {{ __('Existing repositories keep their pinned location, path (<prefix>/server-<id>), and retention values. Changing the account defaults here — including path_prefix — affects only repositories created afterward.') }}
                    </flux:text>
                </div>

                @include('pages.backups.partials.destination-test-connection')

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="primary" type="submit" loading="update" data-test="confirm-update-destination">
                        {{ __('Save changes') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Delete Modal --}}
        <flux:modal name="delete-destination" wire:model="showDeleteModal" @close="closeDeleteModal" class="max-w-md">
            <form wire:submit="delete" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete destination?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Are you sure you want to delete') }}
                        <strong>{{ $deletingDestination?->name ?? '' }}</strong>?
                        {{ __('This action cannot be undone.') }}
                    </flux:subheading>
                </div>

                @if ($repositoryCountForDelete > 0)
                    <div class="space-y-3 text-sm">
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Repositories to be deleted') }}:
                            </span>
                            <span data-test="destination-delete-repository-count">{{ $repositoryCountForDelete }}</span>
                        </div>
                    </div>
                @endif

                @if ($backupCountForDelete > 0 || $repositoryCountForDelete > 0)
                    <div class="space-y-3 text-sm">
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Backup runs to be deleted') }}:
                            </span>
                            <span>{{ $backupCountForDelete }}</span>
                        </div>
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Restore records to be deleted') }}:
                            </span>
                            <span>{{ $restoreCountForDelete }}</span>
                        </div>
                        <div class="p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                            <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                                {{ __('Deleting this destination removes Storvanta\'s records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.') }}
                            </flux:text>
                        </div>

                        <flux:button :href="route('recovery-kit.destination', $deletingDestination)" variant="filled" icon="arrow-down-tray">
                            {{ __('Download recovery kit') }}
                        </flux:button>

                        <flux:checkbox wire:model.live="consentDeleteDestination" :label="__('I understand the remote snapshots remain but become unreachable through Storvanta.')" data-test="consent-delete-destination" />
                    </div>
                @endif

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="submit" :loading="false" wire:target="delete" data-test="confirm-delete-destination" :disabled="($backupCountForDelete > 0 || $repositoryCountForDelete > 0) && !$consentDeleteDestination">
                        <span wire:loading wire:target="delete" class="absolute inset-0 flex items-center justify-center">
                            <flux:icon.loading class="size-4" />
                        </span>
                        <span wire:loading.remove>{{ __('Delete') }}</span>
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    {{-- Repositories Panel --}}
    @if ($activeTab === 'repositories')
        <div class="mb-4 flex flex-wrap items-center gap-4">
            <flux:input wire:model.live.debounce.300ms="repoSearch" placeholder="{{ __('Search repositories...') }}" icon="magnifying-glass" class="max-w-md" aria-label="Search repositories" />
            <flux:select wire:model="repoDestinationFilter" class="w-48" aria-label="Filter repositories by destination">
                <flux:select.option value="">{{ __('All destinations') }}</flux:select.option>
                @foreach (\App\Models\BackupDestination::query()->where('user_id', Auth::id())->orderBy('name')->get() as $dest)
                    <flux:select.option value="{{ $dest->id }}">{{ $dest->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="repoPerPage" class="w-32" aria-label="Repositories per page">
                <flux:select.option value="10">10 per page</flux:select.option>
                <flux:select.option value="25">25 per page</flux:select.option>
                <flux:select.option value="50">50 per page</flux:select.option>
            </flux:select>
        </div>

        @if ($this->repositories->isEmpty())
            @if (!$this->hasAnyRepositories())
                <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                    <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />
                    <flux:heading level="2" class="mt-4">{{ __('No repositories yet') }}</flux:heading>
                    <flux:text class="mt-2 max-w-sm">
                        {{ __('Assign a backup destination to a server; its repository is created automatically.') }}
                    </flux:text>
                    <flux:button variant="primary" href="{{ route('servers.index') }}" class="mt-6" data-test="manage-servers">
                        {{ __('Manage servers') }}
                    </flux:button>
                </div>
            @else
                <div data-test="no-repository-matches" class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                    <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />
                    <flux:heading level="2" class="mt-4">{{ __('No repositories match these filters') }}</flux:heading>
                    <flux:text class="mt-2 max-w-sm">
                        {{ __('Try a different search or clear the filters.') }}
                    </flux:text>
                    <flux:button variant="primary" wire:click="clearRepoFilters" class="mt-6" data-test="clear-repository-filters">
                        {{ __('Clear filters') }}
                    </flux:button>
                </div>
            @endif
        @else
            <p class="mb-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Scroll sideways to see all columns.') }}</p>
            <x-table-scroll data-test="repositories-table-scroll" :label="__('Repositories')">
                <flux:table class="min-w-[56rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Server') }}</flux:table.column>
                        <flux:table.column>{{ __('Repository') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column>{{ __('Last backup') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column>{{ __('Retention') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->repositories as $repository)
                            @php
                                $latestBackup = $repository->backups()->where('status', \App\Enums\BackupStatus::COMPLETED)->whereNull('pruned_at')->latest('completed_at')->first();
                            @endphp
                            <flux:table.row :key="$repository->id">
                                <flux:table.cell>{{ $repository->server?->name ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs">{{ $repository->path }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex items-center gap-2">
                                        @if ($repository->status() === 'purged')
                                            <flux:badge color="gray">{{ __('Purged') }}</flux:badge>
                                        @elseif ($repository->status() === 'error')
                                            <flux:badge color="red">{{ __('Error') }}</flux:badge>
                                        @elseif ($repository->status() === 'initialized')
                                            <flux:badge color="teal">{{ __('Initialized') }}</flux:badge>
                                        @else
                                            <flux:badge color="gray">{{ __('Not initialized') }}</flux:badge>
                                        @endif
                                        @if ($repository->server?->preferred_backup_destination_id === null)
                                        @elseif ($repository->isPreferredForServer())
                                            <flux:badge color="blue">{{ __('Preferred') }}</flux:badge>
                                        @else
                                            <flux:badge color="gray">{{ __('Historical') }}</flux:badge>
                                        @endif
                                    </div>
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($latestBackup?->completed_at)
                                        <span title="{{ $latestBackup->completed_at->toDateTimeString() }}">{{ $latestBackup->completed_at->diffForHumans() }}</span>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @if ($repository->status() === 'purged')
                                        <span class="font-mono text-sm">—</span>
                                    @else
                                        <span class="font-mono text-sm">{{ \App\Support\ByteSize::from($latestBackup?->manifest['snapshot']['stored_bytes'] ?? null)->toNullableHuman() }}</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>
                                    {{ $repository->keep_daily }} {{ __('daily') }} / {{ $repository->keep_weekly }} {{ __('weekly') }} / {{ $repository->keep_monthly }} {{ __('monthly') }}
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <div class="flex items-center gap-2 justify-end">
                                        <flux:button size="sm" variant="outline" icon="check-circle" class="row-action" wire:click="testRepository({{ $repository->id }})" data-test="test-repository-{{ $repository->id }}">
                                            {{ __('Test') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="cog" class="row-action" wire:click="editRetention({{ $repository->id }})" data-test="retention-repository-{{ $repository->id }}">
                                            {{ __('Edit retention') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="eye" class="row-action" wire:click="revealPassword({{ $repository->id }})" data-test="reveal-repository-{{ $repository->id }}">
                                            {{ __('Reveal') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="arrow-down-tray" class="row-action" href="{{ route('recovery-kit.destination', $repository->destination) }}" data-test="recovery-kit-{{ $repository->id }}">
                                            {{ __('Recovery kit') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="trash" class="row-action-danger" wire:click="confirmPurgeRepository({{ $repository->id }})" data-test="purge-repository-{{ $repository->id }}">
                                            {{ __('Purge repository') }}
                                        </flux:button>
                                        <flux:button size="sm" variant="outline" icon="x-circle" class="row-action-danger" wire:click="confirmDeleteRepository({{ $repository->id }})" data-test="delete-repository-{{ $repository->id }}">
                                            {{ __('Delete records') }}
                                        </flux:button>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>

            {{ $this->repositories->links() }}
        @endif

        {{-- Reveal Password Modal --}}
        <flux:modal name="reveal-repository-password" wire:model="showRevealPasswordModal" @close="closeRevealPasswordModal" class="max-w-md" x-data="{ copied: false }">
            <div class="space-y-4">
                <flux:heading size="lg">{{ __('Repository password') }}</flux:heading>
                @include('pages.backups.partials.repository-identity', [
                    'repository' => $this->revealedRepository,
                    'testPrefix' => 'reveal-repository',
                ])
                <div class="rounded-lg bg-zinc-100 dark:bg-zinc-800 px-4 py-3">
                    <span class="font-mono text-sm break-all">{{ $revealedPassword }}</span>
                </div>
                <div class="flex justify-end">
                    <flux:button variant="filled" x-on:click="navigator.clipboard.writeText(@js($revealedPassword)); copied = true; setTimeout(() => copied = false, 2000)" data-test="copy-repository-password">
                        <span x-show="!copied">{{ __('Copy') }}</span>
                        <span x-show="copied">{{ __('Copied') }}</span>
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- Retention Repository Modal --}}
        <flux:modal name="retention-repository" wire:model="showRetentionModal" @close="closeRetentionModal" class="max-w-md">
            <form wire:submit="saveRetention" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Edit retention') }}</flux:heading>
                    <flux:subheading class="font-mono text-xs break-all">{{ $editingRetentionRepository?->path }}</flux:subheading>
                </div>
                <div class="space-y-4">
                    <flux:input type="number" wire:model="keepDaily" label="{{ __('Keep daily') }}" min="0" max="366" />
                    <flux:input type="number" wire:model="keepWeekly" label="{{ __('Keep weekly') }}" min="0" max="52" />
                    <flux:input type="number" wire:model="keepMonthly" label="{{ __('Keep monthly') }}" min="0" max="12" />
                </div>
                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" data-test="confirm-retention-repository">
                        {{ __('Save') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Purge Repository Modal --}}
        <flux:modal name="purge-repository" wire:model="showPurgeRepositoryModal" @close="closePurgeRepositoryModal" class="max-w-md">
            <form wire:submit="purgeRepository" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Purge repository?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('This permanently deletes every snapshot in this repository and reclaims space. Past backup and restore records are kept, but their snapshots can no longer be restored. This cannot be undone.') }}
                    </flux:subheading>
                </div>
                <div class="space-y-1">
                    <div class="font-mono text-xs break-all">{{ $purgingRepository?->path }}</div>
                    <div class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Backup records referencing this repository') }}: <span data-test="purge-repository-backup-count">{{ $purgingRepository?->backups()->count() }}</span></div>
                </div>
                <flux:field>
                    <flux:label>{{ __('Type the repository path to confirm') }}</flux:label>
                    <flux:input wire:model.live="purgePathConfirmation" placeholder="{{ $purgingRepository?->path }}" />
                </flux:field>
                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" type="submit" :loading="false" wire:target="purgeRepository" data-test="confirm-purge-repository" :disabled="$purgePathConfirmation !== $purgingRepository?->path">
                        <span wire:loading wire:target="purgeRepository" class="absolute inset-0 flex items-center justify-center">
                            <flux:icon.loading class="size-4" />
                        </span>
                        <span wire:loading.remove>{{ __('Purge') }}</span>
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Delete Repository Modal --}}
        <flux:modal name="delete-repository" wire:model="showDeleteRepositoryModal" @close="closeDeleteRepositoryModal" class="max-w-md">
            <form wire:submit="deleteRepository" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete repository?') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Deleting this repository hides the record only. Its path and password are retained, so the server can be re-assigned to the same repository. The restic repository and its snapshots remain in your storage account; Purge is the way to destroy the remote snapshots.') }}
                    </flux:subheading>
                    <p class="text-sm text-zinc-600 dark:text-zinc-300">
                        {{ __('Choose “Forget permanently” to hard-delete the Storvanta record instead; the restic repository and its snapshots remain in storage and must be removed manually or via the recovery kit.') }}
                    </p>
                </div>
                @include('pages.backups.partials.repository-identity', [
                    'repository' => $deletingRepository,
                    'testPrefix' => 'delete-repository',
                ])
                @if ($repositoryBackupCountForDelete > 0 || $repositoryRestoreCountForDelete > 0)
                    <div class="space-y-3 text-sm">
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Backup runs to be deleted') }}:</span>
                            <span data-test="delete-repository-backup-count">{{ $repositoryBackupCountForDelete }}</span>
                        </div>
                        <div>
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Restore records to be deleted') }}:</span>
                            <span data-test="delete-repository-restore-count">{{ $repositoryRestoreCountForDelete }}</span>
                        </div>
                    </div>
                @endif
                @if ($deletingRepository !== null && $deletingRepository->isPreferredForServer())
                    <div class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/50 dark:text-red-300 break-words" data-test="preferred-repository-note">
                        {{ __('This repository is the preferred backup repository for server :server and cannot be deleted (repository path: :path).', ['server' => $deletingRepository->server->name, 'path' => $deletingRepository->path]) }}
                    </div>
                @endif
                <div class="space-y-2">
                    <label class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                        <input type="radio" wire:model.live="deleteOutcome" value="hide" class="h-4 w-4 border-zinc-300 text-blue-600 focus:ring-blue-500" data-test="delete-outcome-hide">
                        {{ __('Hide (tombstone) — default') }}
                    </label>
                    <label class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                        <input type="radio" wire:model.live="deleteOutcome" value="forget" class="h-4 w-4 border-zinc-300 text-blue-600 focus:ring-blue-500" data-test="delete-outcome-forget">
                        {{ __('Forget permanently') }}
                    </label>
                </div>
                <flux:checkbox wire:model.live="consentDeleteRepository" :label="__('I understand this deletes Storvanta records only and cannot be undone.')" data-test="consent-delete-repository" />
                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" type="submit" :loading="false" wire:target="deleteRepository" data-test="confirm-delete-repository" :disabled="$deletingRepository !== null && $deletingRepository->isPreferredForServer() || !$consentDeleteRepository">
                        <span wire:loading wire:target="deleteRepository" class="absolute inset-0 flex items-center justify-center">
                            <flux:icon.loading class="size-4" />
                        </span>
                        <span wire:loading.remove>{{ __('Delete') }}</span>
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    {{-- Run History Panel --}}
    @if ($activeTab === 'history')
        <div class="mb-4 flex flex-wrap items-center gap-4">
            <flux:input wire:model.live.debounce.300ms="historySearch" placeholder="{{ __('Search history...') }}" icon="magnifying-glass" class="max-w-md" />
            <flux:select wire:model="historyPerPage" class="w-32">
                <flux:select.option value="10">10 per page</flux:select.option>
                <flux:select.option value="25">25 per page</flux:select.option>
                <flux:select.option value="50">50 per page</flux:select.option>
            </flux:select>
        </div>

        @if ($this->backupHistory->isEmpty())
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.clock variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />
                <flux:heading level="2" class="mt-4">{{ __('No backup runs yet') }}</flux:heading>
                <flux:text class="mt-2 max-w-sm">
                    {{ __('Run a backup to see history here.') }}
                </flux:text>
            </div>
        @else
            <x-table-scroll :label="__('Backup run history')" :poll="$activeTab === 'history' && $this->hasInFlightBackupHistory">
                <flux:table class="min-w-[68rem] lg:min-w-full">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Backup ID') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column>{{ __('Server') }}</flux:table.column>
                        <flux:table.column>{{ __('Repository') }}</flux:table.column>
                        <flux:table.column>{{ __('Plan') }}</flux:table.column>
                        <flux:table.column>{{ __('Size') }}</flux:table.column>
                        <flux:table.column>{{ __('Started') }}</flux:table.column>
                        <flux:table.column>{{ __('Completed') }}</flux:table.column>
                        <flux:table.column>{{ __('Snapshot ID') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Details') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->backupHistory as $backup)
                            <flux:table.row :key="$backup->id" class="cursor-pointer" wire:click="toggleDetails({{ $backup->id }})" {!! $expandedBackupId === $backup->id ? 'data-test="backup-row-' . $backup->id . '"' : '' !!}>
                                <flux:table.cell><span class="font-mono text-xs">#{{ $backup->id }}</span></flux:table.cell>
                                <flux:table.cell>
                                    <div class="flex items-center gap-2">
                                        <flux:badge :color="$backup->status->badgeColor()">
                                            {{ $backup->status->label() }}
                                        </flux:badge>
                                        @if ($backup->trigger !== null)
                                            <flux:badge size="sm" color="zinc">
                                                {{ \App\Enums\BackupTrigger::labels()[$backup->trigger->value] ?? $backup->trigger->label() }}
                                            </flux:badge>
                                        @endif
                                    </div>
                                    @if ($backup->status === \App\Enums\BackupStatus::QUEUED || $backup->status === \App\Enums\BackupStatus::RUNNING)
                                        <div data-test="backup-progress-{{ $backup->id }}" class="mt-2 space-y-1">
                                            @if ($backup->phase !== null)
                                                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $backup->phase?->label() }}</div>
                                            @endif
                                            @if ($backup->progress_percent !== null)
                                                <x-ops.progress-line :percent="$backup->progress_percent" :bytes-done="$backup->progress_bytes_done" :bytes-total="$backup->progress_total_bytes" size="text-xs" />
                                            @endif
                                        </div>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $backup->server?->name ?? '—' }}</flux:table.cell>
                                <flux:table.cell><span class="font-mono text-xs">{{ $backup->repository?->path ?? '—' }}</span></flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                        {{ $backup->plan?->id ? 'Plan #' . $backup->plan->id : '—' }}
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <span class="font-mono text-sm">{{ $this->getManifestSize($backup) }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs" title="{{ $backup->started_at?->diffForHumans() }}">{{ $backup->started_at?->toDateTimeString() ?? '—' }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs" title="{{ $backup->completed_at?->diffForHumans() }}">{{ $backup->completed_at?->toDateTimeString() ?? '—' }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span class="font-mono text-xs">
                                        {{ $backup->snapshot_id ? substr($backup->snapshot_id, 0, 12) . '...' : '—' }}
                                    </span>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{-- `.stop` so the button is the only handler that fires: without
                                          it the click would also bubble to the row-level wire:click
                                          above and toggleDetails would run twice, collapsing the row. --}}
                                    <flux:button size="sm" variant="outline" icon="chevron-down" class="row-action" wire:click.stop="toggleDetails({{ $backup->id }})" data-test="toggle-details-{{ $backup->id }}">
                                        {{ __('Details') }}
                                    </flux:button>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @php
                                        $isQueued = $backup->status === \App\Enums\BackupStatus::QUEUED;
                                        $isInFlight = $isQueued || $backup->status === \App\Enums\BackupStatus::RUNNING;
                                    @endphp
                                    @if ($isQueued || $backup->status === \App\Enums\BackupStatus::RUNNING)
                                        <flux:button size="sm" variant="outline" icon="x-circle" class="row-action" wire:click.stop="confirmCancelRun({{ $backup->id }})" data-test="cancel-run-{{ $backup->id }}">
                                            {{ __('Cancel') }}
                                        </flux:button>
                                    @elseif (!$isInFlight)
                                        <flux:button size="sm" variant="outline" icon="trash" class="row-action-danger" wire:click.stop="confirmDeleteRun({{ $backup->id }})" data-test="delete-run-{{ $backup->id }}">
                                            {{ __('Delete') }}
                                        </flux:button>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>

                            {{-- Expandable Details Row. wire:show takes a client-side JS
                                 expression (Livewire 4 evaluates it in the Alpine scope), so it
                                 has to read the reactive property off $wire — a bare
                                 $expandedBackupId is not in scope and throws, hiding the row. --}}
                            <tr wire:show="$wire.expandedBackupId === {{ $backup->id }}" class="bg-zinc-50 dark:bg-zinc-800/50" {!! $expandedBackupId === $backup->id ? 'data-test="backup-expanded-' . $backup->id . '"' : '' !!}>
                                <td colspan="11" class="px-4 py-4">
                                    <div class="space-y-4 dark:text-zinc-300">
                                        @php
                                            $dbDumps = $this->getDbDumpStatus($backup);
                                            $composeFiles = $this->getComposeFiles($backup);
                                            $hasManifestSnapshot = $backup->manifest && isset($backup->manifest['snapshot']);
                                            $isFailed = $backup->status === \App\Enums\BackupStatus::FAILED;
                                            $error = $isFailed && $backup->manifest ? $backup->manifest['error'] ?? null : null;
                                            $hasError = is_string($error) && trim($error) !== '';
                                        @endphp

                                        {{-- A FAILED run always gets a failure section — the error tail
                                             (`manifest['error']`, already trimmed via tailErrorOutput) or
                                             an explicit placeholder when nothing was captured. Never hide
                                             behind the snapshot gate: restic emits no snapshot summary on
                                             failure, which used to leave FAILED rows with "No details". --}}
                                        @if ($isFailed)
                                            <div class="p-4 rounded-lg bg-red-50 dark:bg-red-950/40 ring-1 ring-red-200 dark:ring-red-900">
                                                <flux:text class="text-xs font-medium text-red-600 dark:text-red-400 mb-1">
                                                    {{ __('Failure') }}</flux:text>
                                                <div class="font-mono text-sm text-red-600 dark:text-red-400 max-h-24 overflow-auto break-all">
                                                    @if ($hasError)
                                                        {{ $error }}
                                                    @else
                                                        {{ __('Run failed — no error output was captured.') }}
                                                    @endif
                                                </div>
                                            </div>
                                        @endif

                                        {{-- A run that never reached the backup engine (e.g. QUEUED)
                                             has neither a snapshot block nor db_dumps, which used to
                                             expand into an empty box. --}}
                                        @if (!$hasManifestSnapshot && empty($dbDumps) && !$isFailed)
                                            <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                                                {{ __('No details recorded for this run') }}
                                            </flux:text>
                                        @endif

                                        {{-- Manifest Summary --}}
                                        @if ($hasManifestSnapshot)
                                            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 p-4 rounded-lg bg-white dark:bg-zinc-900 ring-1 ring-zinc-200 dark:ring-zinc-700">
                                                <div>
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Snapshot ID') }}</flux:text>
                                                    @if ($backup->manifest['snapshot']['snapshot_id'])
                                                        <div class="font-mono text-sm break-all" title="{{ $backup->manifest['snapshot']['snapshot_id'] }}">
                                                            {{ substr($backup->manifest['snapshot']['snapshot_id'], 0, 12) . '...' }}
                                                            <flux:button variant="outline" size="sm" x-data="{ copied: false }" x-on:click="navigator.clipboard.writeText(@js($backup->manifest['snapshot']['snapshot_id'])); copied = true" data-test="copy-snapshot-id-{{ $backup->id }}" data-full-id="{{ $backup->manifest['snapshot']['snapshot_id'] }}" title="{{ __('Click to copy') }}">
                                                                <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                                                                <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
                                                            </flux:button>
                                                        </div>
                                                    @else
                                                        <div class="font-mono text-sm break-all">—</div>
                                                    @endif
                                                </div>
                                                <div>
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Files New') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        {{ number_format($backup->manifest['snapshot']['files_new'] ?? 0) }}
                                                    </div>
                                                </div>
                                                <div>
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Bytes Added') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        {{ ByteSize::from($backup->manifest['snapshot']['bytes_added'] ?? 0)->toNullableHuman() }}
                                                    </div>
                                                </div>
                                                <div>
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Total Files') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        {{ number_format($backup->manifest['snapshot']['total_files'] ?? 0) }}
                                                    </div>
                                                </div>
                                                <div class="md:col-span-2">
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Scanned') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        {{ ByteSize::from($backup->manifest['snapshot']['total_bytes'] ?? 0)->toNullableHuman() }}
                                                    </div>
                                                </div>
                                                <div>
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Stored (snapshot)') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        @if (isset($backup->manifest['snapshot']['stored_bytes']))
                                                            {{ ByteSize::from($backup->manifest['snapshot']['stored_bytes'])->toNullableHuman() }}
                                                        @else
                                                            —
                                                        @endif
                                                    </div>
                                                </div>
                                                <div class="md:col-span-2">
                                                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                                                        {{ __('Trigger') }}</flux:text>
                                                    <div class="font-mono text-sm">
                                                        @if ($backup->trigger === null)
                                                            —
                                                        @elseif ($backup->trigger === \App\Enums\BackupTrigger::MANUAL)
                                                            Manual — by {{ $backup->triggeredBy?->name ?? '—' }}
                                                        @else
                                                            {{ \App\Enums\BackupTrigger::labels()[$backup->trigger->value] ?? $backup->trigger->label() }}
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        @endif

                                        {{-- DB Dumps --}}
                                        @if (!empty($dbDumps))
                                            <div>
                                                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400 mb-2">
                                                    {{ __('Database Dumps') }}</flux:heading>
                                                <x-table-scroll variant="nested" :label="__('Database dumps')">
                                                    <table class="w-full text-sm min-w-[40rem]">
                                                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                                                            <tr>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Application') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Engine') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Status') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Reason') }}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            @foreach ($dbDumps as $dump)
                                                                <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                                                    <td class="px-4 py-2 font-mono">
                                                                        {{ $this->dbDumpApplicationLabel($backup, $dump) }}
                                                                    </td>
                                                                    <td class="px-4 py-2 font-mono">
                                                                        {{ $dump['engine'] ?? '—' }}</td>
                                                                    <td class="px-4 py-2">
                                                                        <flux:badge :color="$this->getDbDumpStatusColor($dump['status'] ?? 'failed')">
                                                                            {{ ucfirst($dump['status'] ?? 'failed') }}
                                                                        </flux:badge>
                                                                    </td>
                                                                    <td class="px-4 py-2 text-zinc-600 dark:text-zinc-400">
                                                                        {{ $dump['reason'] ?? '—' }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </x-table-scroll>
                                            </div>
                                        @endif

                                        {{-- Compose Files --}}
                                        @if (!empty($composeFiles))
                                            <div>
                                                <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400 mb-2">
                                                    {{ __('Compose Files') }}</flux:heading>
                                                <x-table-scroll variant="nested" :label="__('Compose files')">
                                                    <table class="w-full text-sm min-w-[40rem]">
                                                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                                                            <tr>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Stack') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Files') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Status') }}</th>
                                                                <th class="px-4 py-2 text-left font-medium">
                                                                    {{ __('Reason') }}</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            @foreach ($composeFiles as $entry)
                                                                <tr class="border-t border-zinc-200 dark:border-zinc-700">
                                                                    <td class="px-4 py-2 font-mono">
                                                                        {{ $this->composeStackLabel($backup, $entry) }}
                                                                    </td>
                                                                    <td class="px-4 py-2 font-mono">
                                                                        {{ collect($entry['files'] ?? [])->map(fn($f) => basename($f))->implode(', ') ?:'—' }}</td>
                                                                    <td class="px-4 py-2">
                                                                        <flux:badge :color="$this->getDbDumpStatusColor($entry['status'] ?? 'failed')">
                                                                            {{ ucfirst($entry['status'] ?? 'failed') }}
                                                                        </flux:badge>
                                                                    </td>
                                                                    <td class="px-4 py-2 text-zinc-600 dark:text-zinc-400">
                                                                        {{ $entry['reason'] ?? '—' }}</td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </x-table-scroll>
                                            </div>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </x-table-scroll>

            {{ $this->backupHistory->links() }}
        @endif
    @endif

    {{-- Delete Run Modal --}}
    <flux:modal name="delete-run" wire:model="showDeleteRunModal" @close="closeDeleteRunModal" class="max-w-md">
        <form wire:submit="deleteRun" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this run and its snapshot?') }}</flux:heading>
                <flux:subheading>
                    {{ __('This cannot be undone.') }}
                </flux:subheading>
            </div>

            @if ($deletingBackup)
                <div class="space-y-3 text-sm">
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Server') }}: </span>
                        <span>{{ $deletingBackup->server?->name ?? '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Repository path') }}: </span>
                        <span class="font-mono text-xs break-all">{{ $deletingBackup->repository?->path ?? '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Snapshot ID') }}: </span>
                        <span class="font-mono">{{ $deletingBackup->snapshot_id ? substr($deletingBackup->snapshot_id, 0, 12) : '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Started') }}: </span>
                        <span title="{{ $deletingBackup->started_at?->toDateTimeString() }}">{{ $deletingBackup->started_at?->diffForHumans() ?? '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Restore records to be deleted') }}:
                        </span>
                        <span>{{ $deletingBackup->restores()->count() }}</span>
                    </div>
                </div>
                @if ($deletingBackup?->snapshot_id !== null)
                    <div class="p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                        <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                            {{ __('Deleting this run forgets its snapshot from the repository and deletes its restore records. Other runs are unaffected. Space is reclaimed by the next scheduled prune.') }}
                        </flux:text>
                    </div>
                @else
                    <div class="p-3 rounded-lg bg-amber-50 dark:bg-amber-950/40 ring-1 ring-amber-200 dark:ring-amber-900">
                        <flux:text class="text-sm text-amber-700 dark:text-amber-300">
                            {{ __('This run has no snapshot. Only its record and restore records are deleted.') }}
                        </flux:text>
                    </div>
                @endif
            @endif

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit" loading="deleteRun" data-test="confirm-delete-run">
                    {{ $deletingBackup?->snapshot_id !== null ? __('Delete run and snapshot') : __('Delete run') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Cancel Run Modal --}}
    <flux:modal name="cancel-run" wire:model="showCancelRunModal" @close="closeCancelRunModal" class="max-w-md">
        <form wire:submit="cancelRun" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Cancel backup run?') }}</flux:heading>
                <flux:subheading>
                    {{ __('Canceling frees this server and destination for a new backup immediately. If the run\'s job is still pending on the queue, it will be discarded.') }}
                </flux:subheading>
            </div>

            @if ($cancelingBackup)
                <div class="space-y-3 text-sm">
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Server') }}: </span>
                        <span>{{ $cancelingBackup->server?->name ?? '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Destination') }}: </span>
                        <span>{{ $cancelingBackup->repository?->destination?->name ?? '—' }}</span>
                    </div>
                    <div>
                        <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('Plan') }}: </span>
                        <span>{{ $cancelingBackup->plan?->id ? 'Plan #' . $cancelingBackup->plan->id : '—' }}</span>
                    </div>
                </div>
            @endif

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" loading="cancelRun" data-test="confirm-cancel-run">
                    {{ __('Cancel run') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
