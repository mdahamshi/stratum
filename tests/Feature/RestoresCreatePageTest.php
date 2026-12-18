<?php

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\ComposeStack;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\ResticRepository;
use App\Services\Restore\ComposeBundleBuilder;
use App\Support\RestoreRelaunchCommandBuilder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Serialize an element's opening tag only.
 */
function restoreCreatePageOpeningTag(DOMElement $element): string
{
    $html = $element->ownerDocument->saveHTML($element);
    $end = strpos($html, '>');

    return $end === false ? $html : substr($html, 0, $end + 1);
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Home',
    ]);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);
    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => ['db_dumps' => [['status' => 'ok']]],
    ]);
    $this->actingAs($this->user);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('zero servers → No servers yet + Add your first server', function (): void {
    Server::query()->delete();

    Livewire::test('pages::restores.create')
        ->assertSee('No servers yet')
        ->assertSee('Add your first server');
});

test('server exists with no restorable backups → No restorable backups yet + View your servers', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Test']);

    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => null,
    ]);

    $this->backup->snapshot_id = null;
    $this->backup->save();

    $component = Livewire::test('pages::restores.create');

    $component->assertSee('No restorable backups yet')
        ->assertSee('View your servers')
        ->assertDontSee('Add your first server');
});

test('server with completed backup + snapshot_id → wizard renders', function (): void {
    $component = Livewire::test('pages::restores.create');

    $component->assertDontSee('No servers yet')
        ->assertDontSee('No restorable backups yet')
        ->assertDontSee('max-w-7xl');
});

test('page lists only restorable servers owned by the user', function (): void {
    $otherUser = User::factory()->create();
    $foreignServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign',
    ]);
    $foreignBackup = Backup::factory()->create([
        'server_id' => $foreignServer->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'zzz999',
    ]);

    $component = Livewire::test('pages::restores.create');

    // Owned restorable server surfaces as an option
    $component->assertSee('Home');

    // Foreign server (and its snapshot) must never surface as an option
    $this->assertStringNotContainsString('Foreign', $component->html());
    $this->assertStringNotContainsString('zzz999', $component->html());
});

test('selecting a server shows only completed backups with snapshots', function (): void {
    $failed = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::FAILED,
        'snapshot_id' => null,
    ]);
    $noSnapshot = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => null,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The restorable snapshot is offered; failed/snapshot-less backups are not
    $component->assertSee('abc123', escape: false)
        ->assertDontSee('#'.$failed->id, escape: false)
        ->assertDontSee('#'.$noSnapshot->id, escape: false);
});

test('component selection: database enabled only when the snapshot holds dumps', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    expect($component->get('backupHasDumps'))->toBeTrue()
        ->and($component->get('restoreDatabases'))->toBeTrue()
        ->and($component->get('restorePersistent'))->toBeTrue();

    $noDumpBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'no-dump-snap',
        'manifest' => [],
    ]);

    $component->set('backupId', $noDumpBackup->id);

    expect($component->get('backupHasDumps'))->toBeFalse()
        ->and($component->get('restoreDatabases'))->toBeFalse();

    $component->assertSee('This backup contains no database dumps');
});

test('cache component is shown but disabled by design', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $component->assertSee('Never backed up — excluded data is not a restore option')
        ->assertSee('restore-component-cache', escape: false)
        ->assertSeeHtml('disabled');
});

test('openConfirm validates and opens modal without creating a row', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm');

    expect($component->get('showConfirmModal'))->toBeTrue();

    // No row created at openConfirm (create-at-dispatch)
    expect(Restore::count())->toBe(0);

    Queue::assertNotPushed(RunRestoreJob::class);
});

test('openConfirm: expired selection errors and never stages', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->set('restoreDatabases', false)
        ->set('restorePersistent', false)
        ->call('openConfirm');

    $component->assertDispatched('toast', variant: 'error');

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

test('openConfirm: database selected but snapshot has no dumps errors', function (): void {
    Queue::fake();

    $noDumpBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'no-dump-snap',
        'manifest' => [],
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $noDumpBackup->id)
        ->set('restoreDatabases', true)
        ->set('restorePersistent', false)
        ->call('openConfirm')
        ->assertDispatched('toast', variant: 'error');

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

test('confirmRestore: creates row, stages target path and dispatches the job', function (): void {
    Queue::fake();

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->call('confirmRestore')
        ->assertDispatched('toast', text: 'Restore started — files land in a fresh folder, originals untouched', variant: 'success');

    $restore = Restore::where('backup_id', $this->backup->id)->firstOrFail();

    expect($restore->status)->toBe(RestoreStatus::QUEUED)
        ->and($restore->target_path)
        ->toBe("/var/tmp/stratum/restores/{$this->server->id}/{$this->backup->id}/{$restore->id}")
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue();

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $restore->id);

    // Assert audit log entry
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::RESTORE_CREATE->value,
        'resource_type' => 'App\Models\Restore',
        'resource_id' => $restore->id,
        'resource_label' => "Restore #{$restore->id} for {$this->server->name}",
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirmRestore: keeps the server selected after dispatch', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->call('confirmRestore');

    expect($component->get('showConfirmModal'))->toBeFalse()
        ->and($component->get('serverId'))->toBe($this->server->id)
        ->and($component->get('backupId'))->toBeNull();
});

test('confirmRestore: live history row renders spinner + QUEUED badge and polling is active', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->call('confirmRestore');

    // The history wrapper has wire:poll.3s because hasRunningRestore is now true
    $component->assertSee('wire:poll.3s', escape: false)
        ->assertSee('data-test="restore-history"', escape: false);

    // The QUEUED row renders the shared in-flight component (row variant)
    $component->assertSee('data-test="restore-history-row"', escape: false)
        ->assertSee('animate-spin', escape: false)
        ->assertSee('Queued', escape: false);
});

test('D6: an active restore blocks a second one on the same server', function (): void {
    Queue::fake();

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->assertDispatched('toast', text: 'A restore is already running for this server', variant: 'error');

    expect(Restore::where('status', RestoreStatus::QUEUED)->count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

/**
 * The reaper must be wired into the WIZARD's call sites, not just exercised
 * at the service level: deleting `StaleInFlightRestoreReaper::reap($server)`
 * from openConfirm() makes this test fail — the D6 guard still sees the stale
 * RUNNING row, refuses with "A restore is already running for this server",
 * the modal never opens, and confirmRestore() never dispatches.
 */
test('openConfirm reaps a stale RUNNING restore so re-dispatch is admitted', function (): void {
    Queue::fake();

    config([
        'restore.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    Carbon::setTestNow(Carbon::now());

    // A worker died mid-run: the row is still RUNNING but its heartbeat
    // (updated_at) went stale 5s ago, past the 2s reap threshold.
    $zombie = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now()->subSeconds(5),
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm');

    // The reap ran inside openConfirm() — the zombie is now terminal …
    expect($zombie->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($zombie->fresh()->error)->toBe('orphaned run — process died mid-run; auto-reaped');

    // … so the guard no longer refuses and the modal opens.
    expect($component->get('showConfirmModal'))->toBeTrue()
        ->and($component->get('serverHasActiveRestore'))->toBeFalse();

    $component->call('confirmRestore');

    // Re-dispatch was admitted: a fresh QUEUED row for the same server.
    $dispatched = Restore::query()
        ->where('backup_id', $this->backup->id)
        ->where('status', RestoreStatus::QUEUED)
        ->firstOrFail();

    expect($dispatched->id)->not->toBe($zombie->id);
    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $dispatched->id);
});

/**
 * The dispatch-moment reap is the second wizard call site, and it is what keeps
 * the partial unique index healable between the modal opening and the user
 * clicking confirm: the abandoned-row case lands here. Deleting the
 * `reap($server)` call from confirmRestore() makes this test fail — the stale
 * row survives, the guard refuses, and nothing is dispatched.
 */
test('confirmRestore reaps a stale QUEUED restore staged after the modal opened', function (): void {
    Queue::fake();

    config([
        'restore.reap_threshold_seconds' => 2,
        'backup.max_run_seconds' => 10,
    ]);
    Carbon::setTestNow(Carbon::now());

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm');

    expect($component->get('showConfirmModal'))->toBeTrue();

    // A stranded row appears while the modal is open: QUEUED, never picked up,
    // so its age is read off updated_at (5s > the 2s threshold).
    $stranded = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);
    $stranded->forceFill(['created_at' => now()->subSeconds(5), 'updated_at' => now()->subSeconds(5)])->saveQuietly();

    $component->call('confirmRestore');

    expect($stranded->fresh()->status)->toBe(RestoreStatus::FAILED)
        ->and($stranded->fresh()->error)->toBe('queued run never picked up — reaped');

    $dispatched = Restore::query()
        ->where('backup_id', $this->backup->id)
        ->where('status', RestoreStatus::QUEUED)
        ->firstOrFail();

    expect($dispatched->id)->not->toBe($stranded->id);
    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $dispatched->id);
});

test('closeConfirm: cancel closes modal without creating a row', function (): void {
    Queue::fake();

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->call('closeConfirm');

    expect(Restore::count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

test('recent restores list renders with status colors', function (): void {
    $failed = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::FAILED,
        'error' => 'Fatal: permission denied',
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->assertSee("#{$failed->id} · backup #{$this->backup->id}", escape: false)
        ->assertSee('Failed', escape: false)
        ->assertSee('Fatal: permission denied');
});

test("IDOR: non-owner passing another user's serverId gets empty results", function (): void {
    $otherUser = User::factory()->create();
    $foreignServer = Server::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Foreign',
    ]);
    $foreignBackup = Backup::factory()->create([
        'server_id' => $foreignServer->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'zzz999',
    ]);
    $foreignRestore = Restore::factory()->create([
        'server_id' => $foreignServer->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $this->actingAs($otherUser);
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $foreignServer->id);

    // Non-owner does not see foreign snapshot id, foreign restore id, or foreign target path/error text
    $component->assertDontSee('zzz999');
    $component->assertDontSee('#'.$foreignRestore->id);
    $component->assertDontSee('/mnt/restored-app-'); // foreign target path

    // Non-owner serverHasActiveRestore returns false
    $this->assertFalse($component->get('serverHasActiveRestore'));
    $this->assertFalse($component->get('recentRestores')->isNotEmpty());
    $this->assertFalse($component->get('backups')->isNotEmpty());

    // Owner still sees their data when using their own server
    $this->actingAs($this->user);
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('Home');
    $component->assertDontSee('Foreign');
    $component->assertDontSee('zzz999');
});

test('browse selection → created Restore row carries include_paths = selected paths', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse')
        // Simulate user browsing in FileBrowser modal and clicking "Apply"
        ->call('applyBrowseSelection', ['/data/file.txt', '/data/dir1']);

    expect($component->get('hasBrowseSelection'))->toBeTrue()
        ->and($component->get('selectedBrowsePaths'))->toBe(['/data/file.txt', '/data/dir1']);

    // Verify component checkboxes are disabled in browse mode
    $component->assertSee('Specific files selected via file browser')
        ->assertSee('2 paths selected');

    // Open confirm and confirm restore
    $component->call('openConfirm')
        ->call('confirmRestore')
        ->assertDispatched('toast', text: 'Restore started — files land in a fresh folder, originals untouched', variant: 'success');

    $restore = Restore::where('backup_id', $this->backup->id)->firstOrFail();

    expect($restore->status)->toBe(RestoreStatus::QUEUED)
        ->and($restore->include_paths)->toBe(['/data/file.txt', '/data/dir1'])
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue();

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $restore->id);
});

test('no browse selection → include_paths is null and component-preset flow unchanged', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm')
        ->call('confirmRestore')
        ->assertDispatched('toast', text: 'Restore started — files land in a fresh folder, originals untouched', variant: 'success');

    $restore = Restore::where('backup_id', $this->backup->id)->firstOrFail();

    expect($restore->status)->toBe(RestoreStatus::QUEUED)
        ->and($restore->include_paths)->toBeNull()
        ->and($restore->restore_databases)->toBeTrue()
        ->and($restore->restore_persistent)->toBeTrue();

    Queue::assertPushed(RunRestoreJob::class, fn (RunRestoreJob $job): bool => $job->restoreId === $restore->id);
});

test('confirmation modal renders browse selection count + sample paths + target preview + parent-chain note', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse')
        // Simulate user browsing in FileBrowser modal and clicking "Apply"
        ->call('applyBrowseSelection', ['/data/file.txt', '/data/dir1'])
        ->call('openConfirm');

    // Modal should show selection count
    $component->assertSee('2 paths')
        ->assertSee('/data/file.txt')
        ->assertSee('/data/dir1')
        ->assertSee('Parent folders of selected paths are included in the restored tree')
        ->assertSee('/var/tmp/stratum/restores');
});

test('browsing actions create zero rows (stateless browse)', function (): void {
    expect(Restore::count())->toBe(0);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse');

    expect(Restore::count())->toBe(0);

    // Simulate user browsing in FileBrowser modal and clicking "Apply"
    $component->call('applyBrowseSelection', ['/data/file.txt']);
    expect(Restore::count())->toBe(0);

    $component->call('openConfirm');
    expect(Restore::count())->toBe(0);

    $component->call('closeConfirm');
    expect(Restore::count())->toBe(0);
});

test('non-owner cannot open browse modal (403 via authorize)', function (): void {
    $otherUser = User::factory()->create();
    $this->actingAs($otherUser);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse');

    $component->assertForbidden();
    // 403 thrown before showBrowseModal is set, so it remains falsy (null/false)
    expect($component->get('showBrowseModal'))->toBeFalsy();
});

test('non-owner cannot apply browse selection (403 via authorize)', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse')
        // Simulate user browsing in FileBrowser modal and clicking "Apply"
        ->call('applyBrowseSelection', ['/data/file.txt']);

    // Verify selection was set before switching users
    expect($component->get('selectedBrowsePaths'))->toBe(['/data/file.txt']);

    $otherUser = User::factory()->create();
    $this->actingAs($otherUser);

    $component->call('applyBrowseSelection', ['/data/file.txt']);

    $component->assertForbidden();
    // After 403, the component state is not returned, but the selection
    // should not have been cleared on the server (no state mutation occurred)
});

/**
 * RED-FIRST: this test documents the bug where dispatching 'apply-selection'
 * from the FileBrowser child component fails because the parent binds the
 * listener as a bare method name in the template (@apply-selection="applyBrowseSelection").
 * In Livewire 4 a bare template listener receives zero arguments; the required
 * `array $paths` parameter cannot be resolved and the container throws
 * BindingResolutionException. The fix is to move the listener to a #[On]
 * attribute on the method and remove the template binding.
 */
test('dispatch apply-selection event from child → wizard picks up paths and closes modal', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse');

    expect($component->get('showBrowseModal'))->toBeTrue()
        ->and($component->get('selectedBrowsePaths'))->toBe([]);

    // Simulate the FileBrowser child dispatching 'apply-selection' with paths
    $component->dispatch('apply-selection', paths: ['/data/a.txt', '/data/b.txt']);

    // After fix: selection is applied and modal closes
    expect($component->get('selectedBrowsePaths'))->toBe(['/data/a.txt', '/data/b.txt'])
        ->and($component->get('showBrowseModal'))->toBeFalse()
        ->and($component->get('hasBrowseSelection'))->toBeTrue();
});

/**
 * RED-FIRST: forged over-cap dispatch must be refused at the wizard boundary too.
 * The FileBrowser already caps per-toggle, but a hostile client can forge the
 * 'apply-selection' event directly with 51+ paths. The wizard's applyBrowseSelection
 * has its own server-side cap check (config 'restore.browse_max_selected') that
 * must trigger via the event path as well.
 */
test('dispatch apply-selection with over-cap paths → wizard refuses, modal stays open, toast dispatched', function (): void {
    Config::set('restore.browse_max_selected', 50);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse');

    // Forge an event with 51 paths (over the 50 cap)
    $forged = array_map(fn (int $i): string => "/data/path-{$i}", range(1, 51));

    $component->dispatch('apply-selection', paths: $forged);

    // Selection unchanged, modal still open, error toast
    expect($component->get('selectedBrowsePaths'))->toBe([])
        ->and($component->get('showBrowseModal'))->toBeTrue();
    $component->assertDispatched('toast', variant: 'error', text: 'Selection limit of 50 paths reached.');
});

/**
 * Relaunch command section for COMPLETED restores.
 */
test('COMPLETED restore row shows Relaunch command section when applications have runtime_env', function (): void {
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1', 'ENV2=value2'],
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $application->id,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    // Create a plan with the storage item included
    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'included' => true,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    // Associate the backup with the plan
    $this->backup->update(['plan_id' => $plan->id]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Relaunch section should appear
    $component->assertSee('Relaunch command')
        ->assertSee('My Application (nginx:latest)')
        ->assertSee('docker run -d --name my-app-restored')
        ->assertSee("-e 'ENV1=value1'")
        ->assertSee("-e 'ENV2=value2'")
        ->assertSee("-v '/var/tmp/stratum/restores/1/1/1/data/config':'/etc/nginx'")
        ->assertSee('data-test="copy-relaunch-command"', escape: false);

    $html = $component->html();
    preg_match('/<button\\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*data-test="copy-relaunch-command"(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', $html, $matches);
    $copyButton = $matches[0] ?? '';
    expect($copyButton)->toContain('text-[var(--color-access-blue)]')
        ->and($copyButton)->not->toContain('text-blue-600');
});

test('COMPLETED restore row does NOT show -v flag for storage items excluded from the plan (included=false)', function (): void {
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    // Included storage item
    $includedStorageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $application->id,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    // Excluded storage item (cache)
    $excludedStorageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $application->id,
        'host_path' => '/data/cache',
        'mount_path' => '/var/cache/nginx',
    ]);

    // Create a plan with ONLY the included item
    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $includedStorageItem->id,
        'included' => true,
    ]);
    // Excluded item is in the plan but with included=false
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $excludedStorageItem->id,
        'included' => false,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    // Associate the backup with the plan
    $this->backup->update(['plan_id' => $plan->id]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Relaunch section should appear with ONLY the included item's mount
    $component->assertSee('Relaunch command')
        ->assertSee('My Application (nginx:latest)')
        ->assertSee('docker run -d --name my-app-restored')
        ->assertSee("-e 'ENV1=value1'")
        ->assertSee("-v '/var/tmp/stratum/restores/1/1/1/data/config':'/etc/nginx'")
        // The excluded item's mount should NOT appear
        ->assertDontSee('/var/cache/nginx')
        ->assertDontSee('/data/cache')
        ->assertSee('data-test="copy-relaunch-command"', escape: false);
});

test('COMPLETED restore row shows empty state when no applications have runtime_env', function (): void {
    // Application without image
    Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'no-image',
        'name' => 'No Image App',
        'image' => null,
        'runtime_env' => ['ENV1=value1'],
    ]);

    // Application with image but no runtime_env
    Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'no-env',
        'name' => 'No Env App',
        'image' => 'nginx:latest',
        'runtime_env' => [],
    ]);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/docker-compose.override.yml', '/.env']]]],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Empty state should appear
    $component->assertSee('No captured runtime env — run discovery first')
        ->assertDontSee('Relaunch command')
        ->assertDontSee('docker run');
});

test('QUEUED restore row does NOT show Relaunch command section', function (): void {
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Relaunch section should NOT appear
    $component->assertDontSee('Relaunch command')
        ->assertDontSee('docker run')
        ->assertDontSee('data-test="copy-relaunch-command"', escape: false);
});

test('FAILED restore row does NOT show Relaunch command section', function (): void {
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::FAILED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'error' => 'Something went wrong',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Relaunch section should NOT appear
    $component->assertDontSee('Relaunch command')
        ->assertDontSee('docker run')
        ->assertDontSee('data-test="copy-relaunch-command"', escape: false);
});

test('COMPLETED restore with restore_persistent=false and an app with runtime_env renders no docker run and no copy-relaunch-command', function (): void {
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $application->id,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'included' => true,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => false,
    ]);

    $this->backup->update(['plan_id' => $plan->id]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('docker run -d')
        ->assertDontSee('data-test="copy-relaunch-command"', escape: false);
});

test('COMPLETED restore with include_paths and two apps renders exactly one copy-relaunch-command for the matching app', function (): void {
    $appA = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'app-a',
        'name' => 'App A',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $appB = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'app-b',
        'name' => 'App B',
        'image' => 'redis:latest',
        'runtime_env' => ['ENV2=value2'],
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $appA->id,
        'host_path' => '/data/app',
        'mount_path' => '/var/www/app',
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $appB->id,
        'host_path' => '/data/other',
        'mount_path' => '/var/www/other',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => ['/data/app'],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $html = $component->html();
    expect(substr_count($html, 'data-test="copy-relaunch-command"'))->toBe(1);

    $component->assertSee('/data/app')
        ->assertDontSee('/data/other');
});

test('COMPLETED migration restore shows source app relaunch command and omits target app', function (): void {
    // Create source and target servers
    $source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
    ]);
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
    ]);

    // Create a backup on the source server
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'repository_id' => backup_repository_for($target, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);

    // Source application with runtime_env (the app being migrated)
    $sourceApp = Application::factory()->create([
        'server_id' => $source->id,
        'slug' => 'source-app',
        'name' => 'Source Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1', 'ENV2=value2'],
    ]);

    // Source storage item included in the backup plan
    $sourceStorageItem = StorageItem::factory()->create([
        'server_id' => $source->id,
        'application_id' => $sourceApp->id,
        'host_path' => '/data/source-config',
        'mount_path' => '/etc/nginx',
    ]);

    // Create a plan on the source server with the storage item included
    $plan = BackupPlan::factory()->create([
        'server_id' => $source->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $sourceStorageItem->id,
        'included' => true,
    ]);
    $backup->update(['plan_id' => $plan->id]);

    // Target application (unrelated, should NOT appear in relaunch commands)
    $targetApp = Application::factory()->create([
        'server_id' => $target->id,
        'slug' => 'target-app',
        'name' => 'Target Application',
        'image' => 'redis:latest',
        'runtime_env' => ['ENV3=value3'],
    ]);

    // Migration restore: server_id = source, target_server_id = target
    $restore = Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $source->id);

    // Should show the source app's relaunch command with copy button
    $component->assertSee('Relaunch command')
        ->assertSee('Source Application (nginx:latest)')
        ->assertSee('docker run -d --name source-app-restored')
        ->assertSee("-e 'ENV1=value1'")
        ->assertSee("-e 'ENV2=value2'")
        ->assertSee("-v '/var/tmp/stratum/restores/1/1/1/data/source-config':'/etc/nginx'")
        ->assertSee('data-test="copy-relaunch-command"', escape: false);

    // Should NOT show the target app's name
    $component->assertDontSee('Target Application')
        ->assertDontSee('redis:latest')
        ->assertDontSee('ENV3=value3');
});

test('COMPLETED restore: owner can download rewritten compose, non-owner gets 403, FAILED still shows error, dump failure surfaces', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum', 'backup.poll_interval_ms' => 1, 'backup.max_run_seconds' => 10, 'restore.browse_max_output_bytes' => 2097152]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n    environment:\n      FOO: bar\n    ports:\n      - '80:80'\n    networks:\n      - webnet\n";

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'host_path' => '/data/app',
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);
    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    // (c) FAILED restore row still renders its error text (pins the restored display)
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::FAILED,
        'target_path' => '/var/tmp/stratum/restores/1/1/2',
        'error' => 'boom failure',
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->assertSee('boom failure');

    // (a) owner + COMPLETED restore: stub dump
    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, ['dump_logs_by_path' => ['docker-compose.yml' => $composeYaml, '.env' => 'APP_KEY=base64:secret']]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->call('downloadCompose', $restore->id, 'myproject', 'docker-compose.yml');
    $component->assertFileDownloaded('myproject-docker-compose.yml');
    $download = $component->instance()->effects['download'] ?? ($component->effects['download'] ?? null);
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('/var/tmp/stratum/restores/1/1/1/data/app:/var/www')
        ->and($content)->not->toContain('APP_KEY=');

    $component->call('downloadEnv', $restore->id, 'myproject');
    $component->assertFileDownloaded('myproject.env');
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('APP_KEY=');

    // (b) non-owner: the action aborts 403
    $otherUser = User::factory()->create();
    $this->actingAs($otherUser);
    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadCompose', $restore->id, 'myproject', 'docker-compose.yml')
        ->assertStatus(403);
    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadEnv', $restore->id, 'myproject')
        ->assertStatus(403);

    // reset to owner
    $this->actingAs($this->user);

    // (d) dump failure surfaces: when the stubbed dump flow exits non-zero, the action produces an error
    $restore2 = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/3',
    ]);
    $executed2 = [];
    $servers2 = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed2, $servers2, ['dump_state_stopped' => '{"Running":false,"ExitCode":1}', 'dump_logs' => 'some error']));
    $this->expectException(Throwable::class);
    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadCompose', $restore2->id, 'myproject', 'docker-compose.yml');
});

/**
 * Compose downloads are rendered and served only when the restore actually
 * restored the compose staging directory.
 */
test('COMPLETED restore with restore_persistent=false renders no compose downloads', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => false,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('data-test="download-compose"', escape: false)
        ->assertDontSee('data-test="download-env"', escape: false);
});

test('COMPLETED restore with restore_persistent=true renders compose downloads', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="download-compose"', escape: false)
        ->assertSee('data-test="download-env"', escape: false);
});

test('COMPLETED restore with include_paths under /data/app renders no compose downloads', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => ['/data/app'],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('data-test="download-compose"', escape: false)
        ->assertDontSee('data-test="download-env"', escape: false);
});

test('COMPLETED restore with include_paths equal to the compose staging dir renders compose downloads', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    $composeStagingDir = config('backup.staging_dir')."/{$this->server->id}/{$this->backup->id}/compose";

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => [$composeStagingDir],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="download-compose"', escape: false)
        ->assertSee('data-test="download-env"', escape: false);
});

test('COMPLETED restore with include_paths under the compose staging dir renders compose downloads', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    $composeStagingDir = config('backup.staging_dir')."/{$this->server->id}/{$this->backup->id}/compose";

    // An include path that is a parent of the compose dir restores it too.
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => [dirname($composeStagingDir)],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="download-compose"', escape: false)
        ->assertSee('data-test="download-env"', escape: false);
});

test('COMPLETED restore with sibling include_paths .../compose2 does not match .../compose', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    $composeStagingDir = config('backup.staging_dir')."/{$this->server->id}/{$this->backup->id}/compose";

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => [$composeStagingDir.'2'],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('data-test="download-compose"', escape: false)
        ->assertDontSee('data-test="download-env"', escape: false);
});

test('downloadCompose/downloadEnv abort 403 when the compose dir was excluded', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum', 'backup.poll_interval_ms' => 1, 'backup.max_run_seconds' => 10, 'restore.browse_max_output_bytes' => 2097152]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n";

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    // Excluded: restore_persistent=false → compose dir not restored → 403
    $excluded = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => false,
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadCompose', $excluded->id, 'myproject', 'docker-compose.yml')
        ->assertStatus(403);
    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadEnv', $excluded->id, 'myproject')
        ->assertStatus(403);

    // Excluded: include_paths under /data/app → compose dir not restored → 403
    $excludedBrowse = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/2',
        'restore_persistent' => true,
        'include_paths' => ['/data/app'],
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->call('downloadCompose', $excludedBrowse->id, 'myproject', 'docker-compose.yml')
        ->assertStatus(403);

    // Included: include_paths equal to the compose staging dir → downloads succeed
    $composeStagingDir = config('backup.staging_dir')."/{$this->server->id}/{$this->backup->id}/compose";
    $included = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/3',
        'restore_persistent' => true,
        'include_paths' => [$composeStagingDir],
    ]);

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, ['dump_logs_by_path' => ['docker-compose.yml' => $composeYaml, '.env' => 'APP_KEY=base64:secret']]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->call('downloadCompose', $included->id, 'myproject', 'docker-compose.yml');
    $component->assertFileDownloaded('myproject-docker-compose.yml');
    $download = $component->instance()->effects['download'] ?? ($component->effects['download'] ?? null);
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('/data/app:/var/www');

    $component->call('downloadEnv', $included->id, 'myproject');
    $component->assertFileDownloaded('myproject.env');
    $effects = method_exists($component, 'payload') ? $component->payload()['effects'] ?? [] : ($component->effects ?? []);
    $content = $effects['download']['content'] ?? null;
    if (is_string($content)) {
        $content = base64_decode($content);
    }
    expect($content)->toContain('APP_KEY=');
});

/**
 * RESTORE IN-FLIGHT STICKY BAR TESTS (task-244)
 */
test('RUNNING restore → page renders sticky in-flight bar with server name', function (): void {
    Queue::fake();

    $runningRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="restore-in-flight-bar"', escape: false)
        ->assertSee('1 restore running for Home')
        ->assertSee('Running', escape: false);
});

test('no in-flight restore → sticky bar anchor is absent', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('data-test="restore-in-flight-bar"', escape: false);
});

test('dismiss lifecycle: dismissRestoreBar hides bar, and after restore terminalizes + new one starts, bar re-appears', function (): void {
    Queue::fake();

    // Create a RUNNING restore
    $runningRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Bar is initially visible
    $component->assertSee('data-test="restore-in-flight-bar"', escape: false);

    // Call dismiss action
    $component->call('dismissRestoreBar');

    // Bar is hidden after dismiss
    $component->assertDontSee('data-test="restore-in-flight-bar"', escape: false);

    // Terminalize the restore (set to COMPLETED)
    $runningRestore->update(['status' => RestoreStatus::COMPLETED, 'completed_at' => now()]);

    // Start a new restore
    $newRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    // Re-mount component to refresh state (simulates poll)
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Bar should re-appear for the new restore
    $component->assertSee('data-test="restore-in-flight-bar"', escape: false)
        ->assertSee('1 restore running for Home')
        ->assertSee('Running', escape: false);
});

/**
 * RED-FIRST: COMPLETED restore row renders Download compose as a Flux ghost button
 * with data-test="download-compose" and wire:click="downloadCompose(...)".
 * The current markup uses a bare <button> with only inline classes — no data-test,
 * no variant/size, and no hover feedback. This test must fail before the fix.
 */
test('COMPLETED restore row renders Download compose as Flux ghost button with data-test and wire:click', function (): void {
    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/docker-compose.override.yml', '/.env']]]],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The button should be a Flux ghost button (xs size) with data-test and wire:click
    // Flux compiles variant="ghost" size="xs" into CSS classes:
    // - h-6 text-xs (xs size)
    // - bg-transparent hover:bg-zinc-800/5 (ghost variant)
    // - data-flux-button marker
    expect(substr_count($component->html(), 'data-test="download-compose"'))->toBe(2);
    expect(substr_count($component->html(), 'data-test="download-env"'))->toBe(1);
    $component->assertSee('data-flux-button', escape: false)
        ->assertSee('h-6', escape: false)
        ->assertSee('text-xs', escape: false)
        ->assertSee('bg-transparent', escape: false);

    // The hint text should still render beside the button, unmodified
    $component->assertSee('Compose files are rewritten against the restored tree — bind and named volumes mount from the restored copy; volumes that were not restored mount empty. Relaunching is manual — no automatic deploy.');

    Restore::where('status', RestoreStatus::COMPLETED)->delete();
    $failedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::FAILED,
        'target_path' => '/var/tmp/stratum/restores/1/1/2',
        'error' => 'boom failure',
    ]);
    $failedComponent = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);
    $failedComponent->assertDontSee('data-test="download-compose"', escape: false)
        ->assertDontSee('data-test="download-env"', escape: false);
});

/**
 * RED-FIRST: history rows must carry stable wire:key identities so that
 * the wire:poll.3s morph never replaces an unchanged COMPLETED row's
 * element mid-click (eating the Download compose click).
 * One QUEUED and one COMPLETED restore for the selected server → the
 * in-flight row's wrapper and the completed row's div each have
 * wire:key="restore-<id>".
 */
test('history rows have stable wire:key per restore id (QUEUED wrapper + COMPLETED row)', function (): void {
    // Create a QUEUED restore (in-flight)
    $queuedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    // Create a COMPLETED restore
    $completedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/2',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // QUEUED row: the x-ops.in-flight component is wrapped in a div with wire:key
    $component->assertSee('wire:key="restore-'.$queuedRestore->id.'"', escape: false);

    // COMPLETED row: the row div itself has wire:key
    $component->assertSee('wire:key="restore-'.$completedRestore->id.'"', escape: false);
});

/**
 * R4: Round-2 fix for migration restore rendering in recentRestores
 *
 * Test 1: A completed migration restore with a SUCCEEDED deployment renders
 * that deploy_path (not target_path), hides the relaunch marker, and shows
 * the "deployed compose" wording (drive x-restore.compose-downloads from
 * the actual deploy state).
 */
test('COMPLETED migration restore with SUCCEEDED deployment renders deploy_path hides relaunch shows deployed compose wording', function (): void {
    // Create source and target servers
    $source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
    ]);
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
    ]);

    // Create a backup on the source server
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'repository_id' => backup_repository_for($target, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    // Migration restore: server_id = source, target_server_id = target
    $restore = Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'deploy_after_restore' => true,
    ]);

    // Create a SUCCEEDED project deployment (started_at not null)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'project' => 'myproject',
        'status' => DeploymentStatus::SUCCEEDED,
        'phase' => DeploymentPhase::START,
        'deploy_path' => '/opt/stratum/deploy/myproject',
        'started_at' => now()->subMinutes(5),
        'completed_at' => now(),
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $source->id);

    // Should render the deploy_path (not target_path)
    $component->assertSee('/opt/stratum/deploy/myproject')
        ->assertDontSee('/var/tmp/stratum/restores/1/1/1');

    // Should NOT show relaunch command section
    $component->assertDontSee('Relaunch command')
        ->assertDontSee('docker run')
        ->assertDontSee('data-test="copy-relaunch-command"', escape: false);

    // Should show the "deployed compose" wording (drive from actual deploy state)
    $component->assertSee('Named docker volumes are remapped, database dumps are imported, and data is moved to the deploy root.');
});

/**
 * R4: Test 2: A completed migration restore with zero project deployments
 * renders target_path, the relaunch marker, and the manual compose wording.
 */
test('COMPLETED migration restore with zero project deployments renders target_path relaunch marker manual compose wording', function (): void {
    // Create source and target servers
    $source = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Source Server',
    ]);
    $target = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Target Server',
    ]);

    // Create a backup on the source server
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $source->id,
        'repository_id' => backup_repository_for($target, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    // Source application with runtime_env (the app being migrated)
    $sourceApp = Application::factory()->create([
        'server_id' => $source->id,
        'slug' => 'source-app',
        'name' => 'Source Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1', 'ENV2=value2'],
    ]);

    // Source storage item included in the backup plan
    $sourceStorageItem = StorageItem::factory()->create([
        'server_id' => $source->id,
        'application_id' => $sourceApp->id,
        'host_path' => '/data/source-config',
        'mount_path' => '/etc/nginx',
    ]);

    // Create a plan on the source server with the storage item included
    $plan = BackupPlan::factory()->create([
        'server_id' => $source->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $sourceStorageItem->id,
        'included' => true,
    ]);
    $backup->update(['plan_id' => $plan->id]);

    // Migration restore: server_id = source, target_server_id = target
    // NO deploy_after_restore, NO deployments created
    $restore = Restore::factory()->create([
        'server_id' => $source->id,
        'backup_id' => $backup->id,
        'target_server_id' => $target->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $source->id);

    // Should render target_path (since no project deployment started)
    $component->assertSee('/var/tmp/stratum/restores/1/1/1');

    // Should show relaunch command section
    $component->assertSee('Relaunch command')
        ->assertSee('Source Application (nginx:latest)')
        ->assertSee('docker run -d --name source-app-restored')
        ->assertSee('data-test="copy-relaunch-command"', escape: false);

    // Should show the "manual compose" wording
    $component->assertSee('Compose files are rewritten against the restored tree — bind and named volumes mount from the restored copy; volumes that were not restored mount empty. Relaunching is manual — no automatic deploy.');
});

/**
 * R4: Test 3: A same-host completed restore (no target_server_id) keeps
 * its current rendering (target_path + relaunch).
 */
test('COMPLETED same-host restore keeps current rendering target_path relaunch manual compose wording', function (): void {
    // Use the default server from beforeEach (same-host, no target_server_id)
    $application = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'my-app',
        'name' => 'My Application',
        'image' => 'nginx:latest',
        'runtime_env' => ['ENV1=value1'],
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $application->id,
        'host_path' => '/data/config',
        'mount_path' => '/etc/nginx',
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'included' => true,
    ]);

    $this->backup->update([
        'plan_id' => $plan->id,
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    // Same-host restore: NO target_server_id
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => null,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'deploy_after_restore' => false,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // Should render target_path
    $component->assertSee('/var/tmp/stratum/restores/1/1/1');

    // Should show relaunch command section
    $component->assertSee('Relaunch command')
        ->assertSee('My Application (nginx:latest)')
        ->assertSee('docker run -d --name my-app-restored')
        ->assertSee('data-test="copy-relaunch-command"', escape: false);

    // Should show the "manual compose" wording
    $component->assertSee('Compose files are rewritten against the restored tree — bind and named volumes mount from the restored copy; volumes that were not restored mount empty. Relaunching is manual — no automatic deploy.');
});

/**
 * Test: restore page history header and in-flight row markup is legal HTML
 * - No flux:badge inside flux:text (div/p inside p)
 * - In-flight row variant renders slot in block container (div), not flux:text (p)
 * - Row root has no label= or badgeLabel= attributes
 */
test('restore page history header and in-flight row markup is legal', function (): void {
    // Create a QUEUED restore (in-flight row variant)
    $queuedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    // Create a COMPLETED restore (history header with badge)
    $completedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/2',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $xpath = tableDom($component->html());

    $history = $xpath->query('//*[@data-test="restore-history"]')->item(0);
    expect($history)->not->toBeNull('restore history not found');

    // No paragraph anywhere in the history may contain a block element. The old
    // markup nested the flux:badge div inside a flux:text paragraph.
    foreach ($xpath->query('.//p', $history) as $paragraph) {
        expect($xpath->query('.//div', $paragraph)->length)->toBe(0);
    }

    // The completed history header renders its label and coloured badge as siblings.
    $headerLabel = $xpath->query(
        './/span[contains(normalize-space(.), "#'.$completedRestore->id.' · backup #'.$this->backup->id.'")]',
        $history
    )->item(0);
    expect($headerLabel)->not->toBeNull('completed history header label missing');

    $headerBadge = $xpath->query(
        './/*[@data-flux-badge and contains(normalize-space(.), "Completed")]',
        $history
    )->item(0);
    expect($headerBadge)->not->toBeNull('completed history status badge missing');
    expect($headerBadge->getAttribute('class'))->toContain('text-teal-800');

    // The in-flight row root itself is the live region (data-test is forwarded to it).
    $inFlightRoot = $xpath->query('//*[@data-test="restore-history-row"]')->item(0);
    expect($inFlightRoot)->not->toBeNull('in-flight row not found');
    expect($inFlightRoot->getAttribute('role'))->toBe('status')
        ->and($inFlightRoot->getAttribute('aria-live'))->toBe('polite');

    $openingTag = restoreCreatePageOpeningTag($inFlightRoot);
    expect($openingTag)->not->toMatch('/(?:^|\s)label=/i')
        ->and($openingTag)->not->toMatch('/(?:^|\s)badgeLabel=/i');
    expect(substr_count($openingTag, 'class='))->toBe(1);

    // The slot content (target path) is rendered as text inside a block container.
    expect(preg_replace('/\s+/', ' ', $inFlightRoot->textContent))
        ->toContain('/var/tmp/stratum/restores/1/1/1');
    expect($xpath->query(
        './/div[contains(normalize-space(.), "/var/tmp/stratum/restores/1/1/1")]',
        $inFlightRoot
    )->length)->toBeGreaterThan(0);
});

test('RUNNING restore with progress renders ops-progress bar in row and sticky bar', function (): void {
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $xpath = tableDom($component->html());

    foreach (['restore-in-flight-bar', 'restore-history-row'] as $root) {
        $node = $xpath->query('//*[@data-test="'.$root.'"]')->item(0);
        expect($node)->not->toBeNull($root.' root not found');

        $html = $node->ownerDocument->saveHTML($node);
        expect($html)->toContain('data-test="ops-progress"');
        expect($html)->toContain('50%');
        expect($html)->toContain('1 KB');
        expect($html)->toContain('2 KB');
    }
});

test('COMPLETED restore renders no progress bar', function (): void {
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->assertDontSee('data-test="ops-progress"', escape: false);
});

test('RUNNING restore with null progress renders no progress bar', function (): void {
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => null,
        'progress_bytes_done' => null,
        'progress_total_bytes' => null,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->assertSee('data-test="restore-in-flight-bar"', escape: false)
        ->assertDontSee('data-test="ops-progress"', escape: false);
});

test('deep link via restore query selects server and renders highlighted row', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $response = $this->get(route('restores.create', ['restore' => $restore->id]));
    $response->assertOk()
        ->assertSeeHtml('data-test="restore-highlight-'.$restore->id.'"');

    $xpath = tableDom($response->getContent());
    $highlight = $xpath->query('//*[@data-test="restore-highlight-'.$restore->id.'"]')->item(0);
    expect($highlight)->not->toBeNull();
    $openingTag = restoreCreatePageOpeningTag($highlight);
    expect($openingTag)->toContain('ring-2')
        ->and($openingTag)->toContain('ring-access-blue')
        ->and($openingTag)->toContain('scrollIntoView');
});

test('deep link via restore query renders highlighted in-flight row for a running restore', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::RUNNING,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
    ]);

    $response = $this->get(route('restores.create', ['restore' => $restore->id]));
    $response->assertOk()
        ->assertSeeHtml('data-test="restore-highlight-'.$restore->id.'"');

    $xpath = tableDom($response->getContent());
    $highlight = $xpath->query('//*[@data-test="restore-highlight-'.$restore->id.'"]')->item(0);
    expect($highlight)->not->toBeNull();
    $openingTag = restoreCreatePageOpeningTag($highlight);
    expect($openingTag)->toContain('ring-2')
        ->and($openingTag)->toContain('ring-access-blue')
        ->and($openingTag)->toContain('scrollIntoView');
});

test('deep-linked restore older than latest 10 is still included', function (): void {
    $restores = [];
    for ($i = 0; $i < 11; $i++) {
        $restores[] = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
        ]);
    }
    $deep = $restores[0];

    $this->get(route('restores.create', ['restore' => $deep->id]))
        ->assertOk()
        ->assertSeeHtml('data-test="restore-highlight-'.$deep->id.'"');
});

test('foreign or unknown restore id changes neither serverId nor highlight', function (): void {
    $otherUser = User::factory()->create();
    $foreignServer = Server::factory()->create(['user_id' => $otherUser->id, 'name' => 'Foreign']);
    $foreignDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $foreignBackup = Backup::factory()->create([
        'server_id' => $foreignServer->id,
        'repository_id' => backup_repository_for($foreignServer, $foreignDestination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'zzz',
    ]);
    $foreignRestore = Restore::factory()->create([
        'server_id' => $foreignServer->id,
        'backup_id' => $foreignBackup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    foreach ([$foreignRestore->id, 999999] as $id) {
        // HTTP GET assertion (kept)
        $this->get(route('restores.create', ['restore' => $id]))
            ->assertOk()
            ->assertDontSeeHtml('restore-highlight-');

        // Deep-link through the query string must not populate state
        Livewire::withQueryParams(['restore' => $id])
            ->test('pages::restores.create')
            ->assertSet('serverId', null)
            ->assertSet('backupId', null)
            ->assertDontSeeHtml('restore-highlight-');
    }
});

test('policy-denied deep link leaves serverId and backupId null', function (): void {
    $otherUser = User::factory()->create();
    $foreignServer = Server::factory()->create(['user_id' => $otherUser->id, 'name' => 'ForeignTarget']);

    // A restore whose server + backup destination belong to the acting user,
    // but whose target_server_id belongs to another user: passes the resolver's
    // ownership query, fails RestorePolicy::view.
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
    $deniedRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'target_server_id' => $foreignServer->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    // HTTP GET assertion
    $this->get(route('restores.create', ['restore' => $deniedRestore->id]))
        ->assertOk()
        ->assertDontSeeHtml('restore-highlight-');

    // Deep-link through the query string must not populate state
    Livewire::withQueryParams(['restore' => $deniedRestore->id])
        ->test('pages::restores.create')
        ->assertSet('serverId', null)
        ->assertSet('backupId', null)
        ->assertDontSeeHtml('restore-highlight-');
});

test('the snapshot-browser modal is capped to the viewport width', function (): void {
    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openBrowse');

    $xpath = tableDom($component->html());
    $dialog = $xpath->query('//dialog[@data-modal="restore-browse"]')->item(0);

    expect($dialog)->not->toBeNull();

    $openingTag = restoreCreatePageOpeningTag($dialog);
    expect($openingTag)->toContain('w-[calc(100vw-2rem)]')
        ->and($openingTag)->toContain('max-w-4xl');
});

test('purged repository: completed backup before purge is not listed in backups', function (): void {
    $repository = $this->backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    // The existing backup was completed before the purge
    $this->backup->completed_at = Carbon::now()->subDays(2);
    $this->backup->save();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The purged backup should not appear in the backups dropdown
    $component->assertDontSee('#'.$this->backup->id, escape: false);
});

test('purged repository: completed backup after purge IS listed in backups', function (): void {
    $repository = $this->backup->repository;
    $repository->purged_at = Carbon::now()->subDay();
    $repository->save();

    // The existing backup was completed AFTER the purge
    $this->backup->completed_at = Carbon::now()->subHour();
    $this->backup->save();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The post-purge backup should appear in the backups dropdown
    $component->assertSee('#'.$this->backup->id, escape: false);
});

test('pruned backup is not offered in the restore picker', function (): void {
    $prunedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The pruned backup must not surface as a restore option
    $component->assertDontSee('#'.$prunedBackup->id, escape: false);
});

test('a later completed unpruned backup is still offered after a prune', function (): void {
    $prunedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-pruned',
        'pruned_at' => now(),
        'completed_at' => now()->subHours(2),
    ]);

    $unprunedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-unpruned',
        'pruned_at' => null,
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The pruned backup is excluded while the unpruned one is still offered
    $component->assertDontSee('#'.$prunedBackup->id, escape: false)
        ->assertSee('#'.$unprunedBackup->id, escape: false);
});

test('restore sticky bar keeps running restore progress when a higher-id queued restore exists', function (): void {
    Queue::fake();

    $runningRestore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->server->id,
        'status' => RestoreStatus::RUNNING,
        'progress_percent' => 80,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'started_at' => now()->subMinutes(10),
    ]);

    // higher-id QUEUED restore — must not replace the running row
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
        'progress_percent' => null,
        'started_at' => null,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    // The sticky bar must reflect the RUNNING restore, not the higher-id QUEUED one.
    expect(substr_count($component->html(), 'aria-valuenow="80"'))->toBeGreaterThanOrEqual(2)
        ->and($component->get('newestInFlightRestore')?->status)->toBe(RestoreStatus::RUNNING)
        ->and($component->get('newestInFlightRestore')?->progress_percent)->toBe(80.0);

    $component->call('$refresh');

    expect(substr_count($component->html(), 'aria-valuenow="80"'))->toBeGreaterThanOrEqual(2)
        ->and($component->get('newestInFlightRestore')?->status)->toBe(RestoreStatus::RUNNING)
        ->and($component->get('newestInFlightRestore')?->progress_percent)->toBe(80.0);
});

test('destination preview in confirmation modal renders break-all', function (): void {
    Queue::fake();

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('openConfirm');

    $component->assertSee('mt-3 rounded-lg bg-zinc-100 px-3 py-2 font-mono text-sm dark:bg-zinc-800 break-all', escape: false);
});

test('compose-downloads block renders stack label and download button carries raw project', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum', 'backup.poll_interval_ms' => 1, 'backup.max_run_seconds' => 10, 'restore.browse_max_output_bytes' => 2097152]);

    $composeYaml = 'services:
  web:
    image: nginx
';
    Storage::fake('local');
    Storage::disk('local')->put('backups/snap-restore-compose/docker-compose.yml', $composeYaml);

    $snapshotId = str_repeat('d', 64);
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => $snapshotId,
        'manifest' => [
            'snapshot' => ['snapshot_id' => $snapshotId, 'stored_bytes' => 1024],
            'compose_files' => [
                ['project' => 'z9q8w7e6', 'working_dir' => '/opt/app', 'files' => ['/opt/app/docker-compose.yml']],
            ],
        ],
    ]);

    config(['application_naming.words' => ['sunshine']]);
    Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'z9q8w7e6',
        'slug' => 'web-app',
        'image' => 'web-app:latest',
        'container_name' => 'z9q8w7e6-1',
        'compose_working_dir' => '/srv/web-app',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'target_server_id' => $this->server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/5',
        'deploy_after_restore' => false,
        'include_paths' => [app(ComposeBundleBuilder::class)->composeStagingDir($backup)],
    ]);

    $component = Livewire::test('pages::restores.create', ['server' => $this->server])
        ->set('serverId', $this->server->id)
        ->set('backupId', $backup->id);

    $component->assertSee('web-sunshine');
    $component->assertSee('downloadCompose', escape: false);
    $component->assertSee('z9q8w7e6', escape: false);
});

test('COMPLETED restore with restored compose directory renders download buttons with row-action', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="download-compose"', escape: false)
        ->assertSee('data-test="download-env"', escape: false);

    $xpath = tableDom($component->html());

    $composeButtons = $xpath->query('//*[@data-test="download-compose"]');
    expect($composeButtons->length)->toBeGreaterThan(0);
    foreach ($composeButtons as $button) {
        expect($button->getAttribute('class'))->toContain('row-action');
    }

    $envButton = $xpath->query('//*[@data-test="download-env"]')->item(0);
    expect($envButton)->not->toBeNull();
    expect($envButton->getAttribute('class'))->toContain('row-action');
});

test('completed restore with compose_warnings renders warning text in downloads block', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'compose_warnings' => [['project' => 'myproject', 'warnings' => ['duplicate .env ignored: /opt/app/.env']]],
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertSee('data-test="compose-warning"', escape: false)
        ->assertSee('duplicate .env ignored: /opt/app/.env');
});

test('restore with null compose_warnings renders no compose-warning lines', function (): void {
    config(['backup.staging_dir' => '/var/tmp/stratum']);

    $this->backup->update([
        'manifest' => ['compose_files' => [['project' => 'myproject', 'files' => ['/docker-compose.yml', '/.env']]]],
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $component->assertDontSee('data-test="compose-warning"', escape: false);
});

it('renders the backup created_at in the user timezone', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Home']);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);
    $repository = backup_repository_for($server, $destination);
    Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'manifest' => ['db_dumps' => [['status' => 'ok']]],
        'created_at' => Carbon::parse('2026-01-15 10:00:00', 'UTC'),
    ]);
    $this->actingAs($user);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $server->id);

    $component->assertSee('2026-01-15 12:00');
});

test('stacksInBackup groups sibling applications of one compose project into a single entry', function (): void {
    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => [
                '/srv/stack/db',
                '/srv/stack/web',
                '/srv/solo/data',
            ],
            'compose_files' => [
                [
                    'project' => 'mystack',
                    'working_dir' => '/srv/stack',
                    'files' => ['/srv/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $siblingA = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Web',
        'slug' => 'web',
        'name_override' => null,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $siblingA->id,
        'host_path' => '/srv/stack/web',
        'mount_path' => '/data',
    ]);

    $siblingB = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'DB',
        'slug' => 'db',
        'name_override' => null,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $siblingB->id,
        'host_path' => '/srv/stack/db',
        'mount_path' => '/var/lib/postgresql/data',
    ]);

    $siblingC = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Worker',
        'slug' => 'worker',
        'name_override' => null,
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => null,
    ]);

    $standalone = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Solo',
        'slug' => 'solo',
        'name_override' => null,
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $standalone->id,
        'host_path' => '/srv/solo/data',
        'mount_path' => '/data',
    ]);

    // Archived app in same stack - must be excluded.
    $archived = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Archived',
        'slug' => 'archived',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => now(),
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $archived->id,
        'host_path' => '/srv/stack/db',
        'mount_path' => '/data',
    ]);

    // Non-archived app but no data in this snapshot - must be excluded.
    $empty = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Empty',
        'slug' => 'empty',
        'compose_project' => 'emptyproj',
        'compose_working_dir' => '/srv/empty',
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $empty->id,
        'host_path' => '/srv/not-in-snapshot',
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $stacks = collect($component->get('stacksInBackup'));

    // Sibling rows sharing project+working_dir collapse into one entry.
    $mystack = $stacks->first(fn (array $stack): bool => in_array($siblingA->id, $stack['application_ids'], true));
    expect($mystack)->not->toBeNull();
    expect($mystack['application_ids'])->toEqualCanonicalizing([$siblingA->id, $siblingB->id, $siblingC->id]);
    // Union count: /srv/stack/db, /srv/stack/web, /srv/stack/docker-compose.yml
    expect($mystack['path_count'])->toBe(3);
    expect($mystack['handle'])->toBe(md5(ComposeStack::keyFor('mystack', '/srv/stack')));

    // Standalone null-project app stays its own entry.
    $solo = $stacks->first(fn (array $stack): bool => in_array($standalone->id, $stack['application_ids'], true));
    expect($solo)->not->toBeNull();
    expect($solo['application_ids'])->toBe([$standalone->id]);
    expect($solo['handle'])->toBe(md5('app-'.$standalone->id));

    // Only two entries total (stack + standalone). Archived and no-data excluded.
    expect($stacks)->toHaveCount(2);
    expect($stacks->pluck('application_ids')->flatten()->all())
        ->not->toContain($archived->id)
        ->not->toContain($empty->id);

    // Section renders with display names and path counts.
    $component->assertSee('Apps in this backup')
        ->assertSee('Solo')
        ->assertDontSee('Archived')
        ->assertDontSee('Empty');
});

test('applyStackToggle picks a stack and fills the selection with its union of paths', function (): void {
    // Rationale: reworked from task-1278 single-pick (applyStackSelection/selectedStackHandle) to toggle semantics (applyStackToggle/pickedStackHandles).
    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => ['/srv/stack/db', '/srv/stack/web'],
            'compose_files' => [
                [
                    'project' => 'mystack',
                    'working_dir' => '/srv/stack',
                    'files' => ['/srv/stack/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'mystack',
                    'status' => 'ok',
                    'dump_path' => '/var/lib/stratum/db-dumps/db.sql.gz',
                ],
            ],
        ],
    ]);

    $web = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Web',
        'slug' => 'web',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $web->id,
        'host_path' => '/srv/stack/web',
        'mount_path' => '/data',
    ]);

    $db = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'DB',
        'slug' => 'db',
        'compose_project' => 'mystack',
        'compose_working_dir' => '/srv/stack',
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $db->id,
        'host_path' => '/srv/stack/db',
        'mount_path' => '/var/lib/postgresql/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $stacks = collect($component->get('stacksInBackup'));
    $stack = $stacks->first(fn (array $s): bool => in_array($web->id, $s['application_ids'], true));
    expect($stack)->not->toBeNull();

    $component->call('applyStackToggle', $stack['handle']);

    expect($component->get('selectedBrowsePaths'))->toBe([
        '/srv/stack/db',
        '/srv/stack/docker-compose.yml',
        '/srv/stack/web',
        '/var/lib/stratum/db-dumps/db.sql.gz',
    ])
        ->and($component->get('hasBrowseSelection'))->toBeTrue()
        ->and($component->get('showBrowseModal'))->toBeFalse()
        ->and($component->get('pickedStackHandles'))->toBe([$stack['handle']]);

    $component->assertSee('1 stack')
        ->assertSee('4 paths selected')
        ->assertSee('Specific files selected via file browser');
});

test('toggling a second stack unions both stacks\' paths into the selection', function (): void {
    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => ['/srv/one/data', '/srv/two/data', '/srv/two/extra'],
            'compose_files' => [],
            'db_dumps' => [],
        ],
    ]);

    $one = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'One',
        'slug' => 'one',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $one->id,
        'host_path' => '/srv/one/data',
        'mount_path' => '/data',
    ]);

    $two = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Two',
        'slug' => 'two',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $two->id,
        'host_path' => '/srv/two/data',
        'mount_path' => '/data',
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $two->id,
        'host_path' => '/srv/two/extra',
        'mount_path' => '/extra',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $stacks = collect($component->get('stacksInBackup'));
    $oneHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$one->id])['handle'];
    $twoHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$two->id])['handle'];

    $component->call('applyStackToggle', $oneHandle)
        ->call('applyStackToggle', $twoHandle);

    expect($component->get('pickedStackHandles'))->toBe([$oneHandle, $twoHandle])
        ->and($component->get('selectedBrowsePaths'))->toBe([
            '/srv/one/data',
            '/srv/two/data',
            '/srv/two/extra',
        ]);
});

test('untoggling a stack removes its paths from the selection', function (): void {
    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => ['/srv/one/data', '/srv/two/data'],
            'compose_files' => [],
            'db_dumps' => [],
        ],
    ]);

    $one = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'One',
        'slug' => 'one',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $one->id,
        'host_path' => '/srv/one/data',
        'mount_path' => '/data',
    ]);

    $two = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Two',
        'slug' => 'two',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $two->id,
        'host_path' => '/srv/two/data',
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $stacks = collect($component->get('stacksInBackup'));
    $oneHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$one->id])['handle'];
    $twoHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$two->id])['handle'];

    $component->call('applyStackToggle', $oneHandle)
        ->call('applyStackToggle', $twoHandle)
        ->call('applyStackToggle', $oneHandle);

    expect($component->get('pickedStackHandles'))->toBe([$twoHandle])
        ->and($component->get('selectedBrowsePaths'))->toBe(['/srv/two/data'])
        ->and($component->get('hasBrowseSelection'))->toBeTrue();
});

test('a toggle whose union would exceed the cap toasts the limit and changes nothing', function (): void {
    // Rationale: reworked from single-pick over-cap to toggle semantics; union of picked+new exceeds cap so state must not change.
    config()->set('restore.browse_max_selected', 2);

    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => ['/srv/one/a', '/srv/one/b', '/srv/two/c'],
            'compose_files' => [],
            'db_dumps' => [],
        ],
    ]);

    $one = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'One',
        'slug' => 'one',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    foreach (['/srv/one/a', '/srv/one/b'] as $path) {
        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $one->id,
            'host_path' => $path,
            'mount_path' => $path,
        ]);
    }

    $two = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Two',
        'slug' => 'two',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $two->id,
        'host_path' => '/srv/two/c',
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id);

    $stacks = collect($component->get('stacksInBackup'));
    $oneHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$one->id])['handle'];
    $twoHandle = $stacks->first(fn (array $s): bool => $s['application_ids'] === [$two->id])['handle'];

    $component->call('applyStackToggle', $oneHandle);
    expect($component->get('pickedStackHandles'))->toBe([$oneHandle]);

    $component->call('applyStackToggle', $twoHandle);

    $component->assertDispatched('toast', text: 'Selection limit of 2 paths reached.', variant: 'error');
    expect($component->get('pickedStackHandles'))->toBe([$oneHandle])
        ->and($component->get('selectedBrowsePaths'))->toBe(['/srv/one/a', '/srv/one/b'])
        ->and($component->get('hasBrowseSelection'))->toBeTrue();
});

test('an unknown handle toasts an error and manual browse selection clears picked stacks', function (): void {
    // Rationale: reworked from single-pick unknown-handle case to also assert manual browse clears pickedStackHandles (mutual exclusivity).
    $this->backup->update([
        'manifest' => [
            'snapshot_paths' => ['/srv/myapp/data'],
            'compose_files' => [],
            'db_dumps' => [],
        ],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'My App',
        'slug' => 'my-app',
        'compose_project' => null,
        'compose_working_dir' => null,
        'archived_at' => null,
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'host_path' => '/srv/myapp/data',
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->set('backupId', $this->backup->id)
        ->call('applyStackToggle', 'not-a-real-handle');

    $component->assertDispatched('toast', variant: 'error');
    expect($component->get('selectedBrowsePaths'))->toBe([])
        ->and($component->get('pickedStackHandles'))->toBe([])
        ->and($component->get('hasBrowseSelection'))->toBeFalse();

    $handle = collect($component->get('stacksInBackup'))->first()['handle'];
    $component->call('applyStackToggle', $handle);
    expect($component->get('pickedStackHandles'))->toBe([$handle]);

    $component->call('applyBrowseSelection', ['/manual/path']);
    expect($component->get('pickedStackHandles'))->toBe([])
        ->and($component->get('selectedBrowsePaths'))->toBe(['/manual/path'])
        ->and($component->get('hasBrowseSelection'))->toBeTrue();
});

test('stackRelaunchEntriesFor returns one entry per covered stack with label, command, files', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [[
                'project' => 'proj1',
                'working_dir' => '/w',
                'files' => ['/w/docker-compose.yml', '/w/.env'],
                'status' => 'ok',
            ]],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/5/12',
        'restore_persistent' => true,
        'include_paths' => [app(ComposeBundleBuilder::class)->composeStagingDir($this->backup)],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'proj1',
        'compose_working_dir' => '/w',
        'image' => 'nginx:latest',
        'runtime_env' => ['X=1'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'host_path' => app(ComposeBundleBuilder::class)->composeStagingDir($this->backup),
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $entries = $component->instance()->stackRelaunchEntriesFor($restore);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];
    $expectedLabel = $component->instance()->composeProjectLabelsFor($restore)['proj1'] ?? 'unknown-compose-project';

    expect($entry['project'])->toBe('proj1')
        ->and($entry['files'])->toBe(['docker-compose.yml'])
        ->and($entry['has_env'])->toBeTrue()
        ->and($entry['command'])->toBe(app(RestoreRelaunchCommandBuilder::class)->buildStackCommand('proj1', ['docker-compose.yml'], true))
        ->and($entry['label'])->toBe($expectedLabel);
});

test('stackRelaunchEntriesFor excludes stacks with no covered application and non-restore_persistent restores', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [[
                'project' => 'proj1',
                'working_dir' => '/w',
                'files' => ['/w/docker-compose.yml'],
                'status' => 'ok',
            ]],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/5/12',
        'restore_persistent' => true,
        'include_paths' => [app(ComposeBundleBuilder::class)->composeStagingDir($this->backup)],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'proj1',
        'compose_working_dir' => '/w',
        'image' => 'nginx:latest',
        'runtime_env' => ['X=1'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'host_path' => null,
        'mount_path' => '/data',
    ]);

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    expect($component->instance()->stackRelaunchEntriesFor($restore))->toBe([]);

    $nonPersistent = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/5/13',
        'restore_persistent' => false,
    ]);

    expect($component->instance()->stackRelaunchEntriesFor($nonPersistent))->toBe([]);
});

test('stack relaunch renders one compose command per covered stack and hides that stack’s per-app commands', function (): void {
    $stagingDir = app(ComposeBundleBuilder::class)->composeStagingDir($this->backup);

    $this->backup->update([
        'manifest' => [
            'compose_files' => [[
                'project' => 'proj1',
                'working_dir' => '/w',
                'files' => ['/w/docker-compose.yml', '/w/.env'],
                'status' => 'ok',
            ]],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => [$stagingDir],
    ]);

    foreach (['stack-one', 'stack-two'] as $slug) {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'slug' => $slug,
            'name' => $slug,
            'compose_project' => 'proj1',
            'compose_working_dir' => '/w',
            'image' => 'nginx:latest',
            'runtime_env' => ['X=1'],
        ]);
        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'host_path' => $stagingDir.'/'.$slug,
            'mount_path' => '/data',
        ]);
    }

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id);

    $html = $component->html();

    expect(substr_count($html, 'data-test="copy-stack-relaunch-command"'))->toBe(1)
        ->and($html)->not->toContain('docker run -d --name')
        ->toContain('Download the compose files below into one directory on the server, then run this command from that directory.')
        ->toContain('docker compose -p proj1-restored');
});

test('standalone app keeps its per-app docker run alongside a covered stack', function (): void {
    $stagingDir = app(ComposeBundleBuilder::class)->composeStagingDir($this->backup);

    $this->backup->update([
        'manifest' => [
            'compose_files' => [[
                'project' => 'proj1',
                'working_dir' => '/w',
                'files' => ['/w/docker-compose.yml', '/w/.env'],
                'status' => 'ok',
            ]],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => [$stagingDir, '/data/standalone'],
    ]);

    $stackApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'stack-app',
        'name' => 'Stack App',
        'compose_project' => 'proj1',
        'compose_working_dir' => '/w',
        'image' => 'nginx:latest',
        'runtime_env' => ['X=1'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $stackApp->id,
        'host_path' => $stagingDir.'/stack',
        'mount_path' => '/data',
    ]);

    $standaloneApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'standalone',
        'name' => 'Standalone',
        'compose_project' => null,
        'compose_working_dir' => null,
        'image' => 'nginx:latest',
        'runtime_env' => ['X=1'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $standaloneApp->id,
        'host_path' => '/data/standalone',
        'mount_path' => '/data',
    ]);

    $html = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->html();

    expect(substr_count($html, 'data-test="copy-stack-relaunch-command"'))->toBe(1)
        ->and(substr_count($html, 'data-test="copy-relaunch-command"'))->toBe(1)
        ->and($html)->toContain('docker run -d --name standalone-restored');
});

test('stack member without a covered compose bundle keeps its per-app docker run', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [[
                'project' => 'proj1',
                'working_dir' => '/w',
                'files' => ['/w/docker-compose.yml', '/w/.env'],
                'status' => 'ok',
            ]],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'restore_persistent' => true,
        'include_paths' => ['/data/stack'],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'stack-app',
        'name' => 'Stack App',
        'compose_project' => 'proj1',
        'compose_working_dir' => '/w',
        'image' => 'nginx:latest',
        'runtime_env' => ['X=1'],
    ]);
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'host_path' => '/data/stack',
        'mount_path' => '/data',
    ]);

    $html = Livewire::test('pages::restores.create')
        ->set('serverId', $this->server->id)
        ->html();

    expect(substr_count($html, 'data-test="copy-stack-relaunch-command"'))->toBe(0)
        ->and(substr_count($html, 'data-test="copy-relaunch-command"'))->toBe(1)
        ->and($html)->toContain('docker run -d --name stack-app-restored');
});
