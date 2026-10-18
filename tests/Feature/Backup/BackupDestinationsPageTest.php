<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunDeleter;
use App\Services\Backup\DestinationCheckResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Feature tests for the Backup Destinations page (pages::backups.destinations).
 */
it('renders the destinations page with empty state', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->assertSee('No backup destinations yet')
        ->assertSee('Add your first destination');
});

it('creates a destination with correct fields', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Test S3 Destination')
        ->set('driver', 's3')
        ->set('bucket', 'my-bucket')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repository', 'rest:https://s3.amazonaws.com/my-bucket')
        ->set('repositoryPassword', 'repo-pass')
        ->call('store')
        ->assertSet('showCreateModal', false);

    $destination = BackupDestination::first();

    expect($destination)->not->toBeNull()
        ->and($destination->user_id)->toBe($user->id)
        ->and($destination->name)->toBe('Test S3 Destination')
        ->and($destination->driver)->toBe('s3')
        ->and($destination->bucket)->toBe('my-bucket')
        ->and($destination->region)->toBe('us-east-1')
        ->and($destination->access_key)->toBe('AKIA123')
        ->and($destination->secret_key)->toBe('secret123')
        ->and($destination->repository)->toBe('rest:https://s3.amazonaws.com/my-bucket')
        ->and($destination->repository_password)->toBe('repo-pass');

    // Audit log assertion for create
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_CREATE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Test S3 Destination',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('edits a destination and updates fields', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Original Name',
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'original-bucket',
        'region' => 'us-east-1',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSet('name', 'Original Name')
        ->assertSet('driver', 's3')
        ->assertSet('bucket', 'original-bucket')
        ->set('name', 'Updated Name')
        ->set('bucket', 'updated-bucket')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('Updated Name')
        ->and($destination->bucket)->toBe('updated-bucket');

    // Audit log assertion for update
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_UPDATE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Updated Name',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('keeps stored credentials when all fields left blank on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', '')
        ->set('secretKey', '')
        ->set('repositoryPassword', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('OLD_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET')
        ->and($destination->repository_password)->toBe('OLD_REPO_PASS');
});

it('rotates only the filled credential on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', '')
        ->set('repositoryPassword', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET')
        ->and($destination->repository_password)->toBe('OLD_REPO_PASS');
});

it('overwrites all three credentials when all fields are filled on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', 'NEW_SECRET')
        ->set('repositoryPassword', 'NEW_REPO_PASS')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('NEW_SECRET')
        ->and($destination->repository_password)->toBe('NEW_REPO_PASS');
});

it('submitting all three fields blank leaves stored credentials byte-identical', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'KEY123',
        'secret_key' => 'SECRET456',
        'repository_password' => 'REPO_PASS789',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', '')
        ->set('secretKey', '')
        ->set('repositoryPassword', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('KEY123')
        ->and($destination->secret_key)->toBe('SECRET456')
        ->and($destination->repository_password)->toBe('REPO_PASS789');
});

it('rotates only accessKey when only accessKey is filled', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'ROTATED_KEY')
        ->set('secretKey', '')
        ->set('repositoryPassword', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('ROTATED_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET')
        ->and($destination->repository_password)->toBe('OLD_REPO_PASS');
});

it('triggers connection test auto-run when a credential is changed on save', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Media Box', 'connection_status' => ServerConnectionStatus::CONNECTED]);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
        'repository_password' => 'OLD_REPO_PASS',
    ]);

    // Mock the connection tester to return a successful result
    $calls = [];
    bindProbeTester(
        DestinationCheckResult::uninitialized(),
        $calls
    );

    $component = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination);

    // Fill only accessKey - should trigger connection test auto-run on save
    $component->set('accessKey', 'NEW_KEY')
        ->call('update');

    // The test should have auto-run the connection test and set the result
    $component->assertSee('Connected — repository will be initialized on first backup');

    // Verify the tester was called with the probe destination (which includes the new key)
    expect($calls)->toHaveCount(1);
    expect($calls[0]['destination']->access_key)->toBe('NEW_KEY');

    $destination->refresh();
    expect($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET')
        ->and($destination->repository_password)->toBe('OLD_REPO_PASS');
});

it('deletes a destination', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'To Delete',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull();

    // Audit log assertion for delete
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'To Delete',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('blocks deleting a destination that backup runs reference', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Archive In Use',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Media Box',
    ]);

    // The row the toast is expected to name carries a server name of its own, so
    // the assertion below can fail: with every row on one server it would pass
    // for any of them and prove nothing.
    $newest = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Proxmox Primary',
    ]);

    $queued = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Queued Host',
    ]);

    foreach ([5, 4, 3] as $daysAgo) {
        Backup::factory()->create([
            'destination_id' => $destination->id,
            'server_id' => $server->id,
            'started_at' => now()->subDays($daysAgo),
        ]);
    }

    // Newest *started* run, a full two days clear of the ones above.
    Backup::factory()->create([
        'destination_id' => $destination->id,
        'server_id' => $newest->id,
        'started_at' => now()->subDay(),
    ]);

    // A QUEUED row: NULL started_at, and the highest id of the five, so any
    // ordering that lets NULLs to the top (Postgres does, on a DESC) names it.
    Backup::factory()->create([
        'destination_id' => $destination->id,
        'server_id' => $queued->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        // The count and the most-recent summary both belong in the toast.
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                // The count as a phrase, not a bare digit — '3' also matches
                // inside '13'.
                && str_contains($text, '5 backup run(s) reference it')
                // The summary must name the most recent *started* run.
                && str_contains($text, 'Proxmox Primary')
                // A run that never started is not the most recent one.
                && ! str_contains($text, 'Queued Host');
        })
        // The confirm modal stays open: nothing was deleted, so the user is
        // still looking at the thing they asked to delete.
        ->assertSet('showDeleteModal', true)
        ->assertSet('deletingDestination.id', $destination->id);

    // The whole point: the destination and its history both survive.
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::where('destination_id', $destination->id)->count())->toBe(5);

    // A blocked delete is audited as FAILURE, and never as the SUCCESS the
    // real delete writes.
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Archive In Use',
        'result' => AuditResult::FAILURE->value,
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_id' => $destination->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('scopes destinations to the acting user', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    BackupDestination::factory()->count(3)->create(['user_id' => $user->id]);
    BackupDestination::factory()->count(2)->create(['user_id' => $otherUser->id]);

    $component = Livewire::test('pages::backups.destinations');

    // The destinations collection should only contain user's destinations
    $destinations = $component->get('destinations');
    expect($destinations)->toHaveCount(3);
    $destinations->each(fn ($d) => expect($d->user_id)->toBe($user->id));
});

it('denies edit on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $otherDestination)
        ->assertForbidden();
});

it('denies delete on another user destination', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Other User Destination',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $otherDestination)
        ->assertForbidden();
});

it('renders create button with data-test attribute', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->assertSeeHtml('data-test="create-destination"');
});

it('renders edit and delete buttons with data-test attributes', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    Livewire::test('pages::backups.destinations')
        ->assertSeeHtml("data-test=\"edit-destination-{$destination->id}\"")
        ->assertSeeHtml("data-test=\"delete-destination-{$destination->id}\"");
});

it('creates a destination with default retention values', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Retention Destination')
        ->set('driver', 's3')
        ->set('bucket', 'retention-bucket')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'repo-pass')
        ->call('store')
        ->assertSet('showCreateModal', false);

    $destination = BackupDestination::first();
    expect($destination->keep_daily)->toBe(7)
        ->and($destination->keep_weekly)->toBe(4)
        ->and($destination->keep_monthly)->toBe(12);
});

it('creates a destination with custom retention values', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Custom Retention Destination')
        ->set('driver', 's3')
        ->set('bucket', 'retention-bucket')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'repo-pass')
        ->set('keep_daily', 14)
        ->set('keep_weekly', 6)
        ->set('keep_monthly', 10)
        ->call('store')
        ->assertSet('showCreateModal', false);

    $destination = BackupDestination::first();
    expect($destination->keep_daily)->toBe(14)
        ->and($destination->keep_weekly)->toBe(6)
        ->and($destination->keep_monthly)->toBe(10);
});

it('validates retention values on create', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Bad Retention')
        ->set('driver', 's3')
        ->set('bucket', 'bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('repositoryPassword', 'repo-pass')
        ->set('keep_daily', -1)
        ->set('keep_weekly', 53) // > max weekly retention
        ->set('keep_monthly', 'abc')
        ->call('store')
        ->assertHasErrors(['keep_daily', 'keep_weekly', 'keep_monthly']);

    expect(BackupDestination::count())->toBe(0);
});

it('loads retention values into the edit modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Editable Destination',
        'driver' => 's3',
        'bucket' => 'bucket',
        'region' => 'us-east-1',
        'access_key' => 'AKIA123',
        'secret_key' => 'secret123',
        'repository_password' => 'pass',
        'keep_daily' => 3,
        'keep_weekly' => 2,
        'keep_monthly' => 5,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSet('keep_daily', 3)
        ->assertSet('keep_weekly', 2)
        ->assertSet('keep_monthly', 5);
});

it('updates retention values via edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Retention Edit',
        'driver' => 's3',
        'bucket' => 'bucket',
        'region' => 'us-east-1',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('keep_daily', 21)
        ->set('keep_weekly', 8)
        ->set('keep_monthly', 11)
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->keep_daily)->toBe(21)
        ->and($destination->keep_weekly)->toBe(8)
        ->and($destination->keep_monthly)->toBe(11);
});

it('shows failed badge in history when backup has failed status', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    // Create a backup destination for the backup to belong to
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    // Seed a FAILED backup row
    Backup::factory()->create([
        'destination_id' => $destination->id,
        'status' => BackupStatus::FAILED,
    ]);

    // Activate the history tab via Livewire state
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSeeInOrder([
        'Failed',
        $destination->name,
    ]);
});

it('shows a queued backup in history before any worker has started it', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    // The row the dispatch site writes: QUEUED, no started_at, no completed_at.
    Backup::factory()->create([
        'destination_id' => $destination->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSeeInOrder([
        'Queued',
        $destination->name,
    ]);
});

it('persists repository changes on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'repository' => 'rest:old-repo.example.com/path',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Updated Name')
        ->set('repository', 'rest:new-repo.example.com/path')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->repository)->toBe('rest:new-repo.example.com/path');
});

it('resets repositoryPassword on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    // Simulate having a repositoryPassword value from previous interaction
    Livewire::test('pages::backups.destinations')
        ->set('repositoryPassword', 'temporary-value')
        ->call('edit', $destination)
        ->assertSet('repositoryPassword', '');
});

it('deletes a completed run and its restores', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'destination_id' => $destination->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123def456',
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ]);

    Restore::factory()->count(2)->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    expect(Backup::find($backup->id))->not->toBeNull()
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(2);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->call('confirmDeleteRun', $backup)
        ->assertSet('showDeleteRunModal', true)
        ->assertSee('abc123def456')
        ->assertSee('2')
        ->call('deleteRun')
        ->assertSet('showDeleteRunModal', false)
        ->assertDispatched('toast-show', fn ($name, $params) => ($params['dataset']['variant'] ?? null) === 'success');

    expect(Backup::find($backup->id))->toBeNull()
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(0);

    // Audit log assertion
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::BACKUP_RUN->value,
        'resource_type' => Backup::class,
        'resource_id' => $backup->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('refuses to delete an in-flight run', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination1 = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server1 = Server::factory()->create(['user_id' => $user->id]);

    $destination2 = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server2 = Server::factory()->create(['user_id' => $user->id]);

    $queuedBackup = Backup::factory()->create([
        'destination_id' => $destination1->id,
        'server_id' => $server1->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runningBackup = Backup::factory()->create([
        'destination_id' => $destination2->id,
        'server_id' => $server2->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'completed_at' => null,
    ]);

    // QUEUED run: no delete button rendered
    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSeeHtml("data-test=\"delete-run-{$queuedBackup->id}\"");

    // RUNNING run: no delete button rendered
    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSeeHtml("data-test=\"delete-run-{$runningBackup->id}\"");

    // Service also refuses if called directly
    $deleter = app(BackupRunDeleter::class);

    try {
        $deleter->delete($queuedBackup);
    } catch (RuntimeException $e) {
        // Expected
    }
    expect(Backup::find($queuedBackup->id))->not->toBeNull();

    try {
        $deleter->delete($runningBackup);
    } catch (RuntimeException $e) {
        // Expected
    }
    expect(Backup::find($runningBackup->id))->not->toBeNull();
});

it('renders the note and restore count in the delete run modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id, 'name' => 'Test Dest']);
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);

    $backup = Backup::factory()->create([
        'destination_id' => $destination->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123def456789',
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ]);

    Restore::factory()->count(3)->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->call('confirmDeleteRun', $backup);

    $component->assertSee('Test Server')
        ->assertSee('Test Dest')
        ->assertSee('abc123def456')
        ->assertSee('3')
        ->assertSee("Deleting a run removes Stratum's record only. The snapshot in the remote repository is untouched.");
});

it('forbids deleting a run on another user server', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);

    $backup = Backup::factory()->create([
        'destination_id' => $otherDestination->id,
        'server_id' => $otherServer->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->call('confirmDeleteRun', $backup)
        ->assertForbidden();
});
