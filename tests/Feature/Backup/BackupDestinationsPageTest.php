<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunDeleter;
use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\ResticWrapper;
use Carbon\Carbon;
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
        ->set('path_prefix', 'acme/backups')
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
        ->and($destination->path_prefix)->toBe('acme/backups');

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
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', '')
        ->set('secretKey', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('OLD_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET');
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
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET');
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
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', 'NEW_SECRET')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('New Name')
        ->and($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('NEW_SECRET');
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
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', '')
        ->set('secretKey', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('KEY123')
        ->and($destination->secret_key)->toBe('SECRET456');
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
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'New Name')
        ->set('accessKey', 'ROTATED_KEY')
        ->set('secretKey', '')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('ROTATED_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET');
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
    ]);
    backup_repository_for($server, $destination);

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
        ->and($destination->secret_key)->toBe('OLD_SECRET');
});

it('auto-runs the connection test against the first connected server with a repository for the destination', function (): void {
    $user = User::factory()->create();
    $alpha = Server::factory()->for($user)->create(['name' => 'Alpha Box', 'connection_status' => ServerConnectionStatus::CONNECTED]);
    $beta = Server::factory()->for($user)->create(['name' => 'Beta Box', 'connection_status' => ServerConnectionStatus::CONNECTED]);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
    ]);
    backup_repository_for($beta, $destination);

    $calls = [];
    bindProbeTester(
        DestinationCheckResult::uninitialized(),
        $calls
    );

    $component = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination);

    $component->set('accessKey', 'NEW_KEY')
        ->call('update');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['server']->name)->toBe('Beta Box');

    $component->assertSee('Connected — repository will be initialized on first backup')
        ->assertSet('showEditModal', true);
});

it('skips the auto-run probe and closes the edit modal when no connected server has a repository for the destination', function (): void {
    $user = User::factory()->create();
    Server::factory()->for($user)->create(['name' => 'Solo Box', 'connection_status' => ServerConnectionStatus::CONNECTED]);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
    ]);

    $calls = [];
    bindProbeTester(
        DestinationCheckResult::uninitialized(),
        $calls
    );

    $component = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination);

    $component->set('accessKey', 'NEW_KEY')
        ->call('update')
        ->assertSet('showEditModal', false);

    expect($calls)->toBe([]);

    $component->assertDontSee('Failed:');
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

it('blocks deleting a destination that has in-flight backup runs', function (): void {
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
            'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
            'server_id' => $server->id,
            'started_at' => now()->subDays($daysAgo),
        ]);
    }

    // Newest *started* run, a full two days clear of the ones above.
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $newest->id,
        'started_at' => now()->subDay(),
    ]);

    // A QUEUED row: NULL started_at, and the highest id of the five, so any
    // ordering that lets NULLs to the top (Postgres does, on a DESC) names it.
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $queued->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        // The toast must name the in-flight run as the blocker.
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'in-flight backup run')
                && str_contains($text, 'QUEUED or RUNNING');
        })
        // The confirm modal stays open: nothing was deleted, so the user is
        // still looking at the thing they asked to delete.
        ->assertSet('showDeleteModal', true)
        ->assertSet('deletingDestination.id', $destination->id);

    // The whole point: the destination and its history both survive.
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(5);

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
        ->set('keep_daily', -1)
        ->set('keep_weekly', 53) // > max weekly retention
        ->set('keep_monthly', 'abc')
        ->call('store')
        ->assertHasErrors(['keep_daily', 'keep_weekly', 'keep_monthly']);

    expect(BackupDestination::count())->toBe(0);
});

it('rejects an all-zero retention set on create', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Bad Retention')
        ->set('driver', 's3')
        ->set('bucket', 'bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('keep_daily', 0)
        ->set('keep_weekly', 0)
        ->set('keep_monthly', 0)
        ->call('store')
        ->assertHasErrors(['keep_daily']);

    expect(BackupDestination::count())->toBe(0);
});

it('rejects an all-zero retention set on edit', function (): void {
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
        ->set('keep_daily', 0)
        ->set('keep_weekly', 0)
        ->set('keep_monthly', 0)
        ->call('update')
        ->assertHasErrors(['keep_daily']);

    $destination->refresh();
    expect($destination->keep_daily)->toBe(7)
        ->and($destination->keep_weekly)->toBe(4)
        ->and($destination->keep_monthly)->toBe(12);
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

    $server = Server::factory()->create(['user_id' => $destination->user_id]);
    $repository = backup_repository_for($server, $destination);

    // Seed a FAILED backup row
    Backup::factory()->create([
        'repository_id' => $repository->id,
        'status' => BackupStatus::FAILED,
    ]);

    // Activate the history tab via Livewire state
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSee('Failed')->assertSee($repository->path);
});

it('shows a queued backup in history before any worker has started it', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $server = Server::factory()->create(['user_id' => $destination->user_id]);
    $repository = backup_repository_for($server, $destination);

    // The row the dispatch site writes: QUEUED, no started_at, no completed_at.
    Backup::factory()->create([
        'repository_id' => $repository->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSee('Queued')->assertSee($repository->path);
});

it('renders scanned, stored, and trigger info in run history', function (): void {
    $user = User::factory()->create(['name' => 'Ada Operator']);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    // Oldest first so the history list (started_at desc, id desc) renders:
    // legacy, manual, scheduled.
    $scheduled = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'trigger' => BackupTrigger::SCHEDULED,
        'started_at' => now()->subHours(3),
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => 'scheduled-snapshot',
                'total_bytes' => 10485760,
                'stored_bytes' => 5242880,
            ],
        ],
    ]);

    $manual = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'trigger' => BackupTrigger::MANUAL,
        'triggered_by' => $user->id,
        'started_at' => now()->subHours(2),
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => 'manual-snapshot',
                'total_bytes' => 2097152,
                'stored_bytes' => 1048576,
            ],
        ],
    ]);

    // Legacy row: null trigger and no stored_bytes in the manifest.
    $legacy = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'trigger' => null,
        'started_at' => now()->subHour(),
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => 'legacy-snapshot',
                'total_bytes' => 1048576,
            ],
        ],
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    // The row list shows a pill beside the status for each trigger label.
    $component->assertSeeInOrder(['Manual', 'Scheduled']);

    // Open manual row's panel
    $component->call('toggleDetails', $manual->id)
        ->assertSee('Scanned')
        ->assertSee('2 MB')
        ->assertSee('Stored (snapshot)')
        ->assertSee('1 MB')
        ->assertSee('Trigger')
        ->assertSee('Manual — by Ada Operator');

    // Open scheduled row's panel
    $component->call('toggleDetails', $scheduled->id)
        ->assertSee('Scanned')
        ->assertSee('10 MB')
        ->assertSee('Stored (snapshot)')
        ->assertSee('5 MB')
        ->assertSee('Trigger')
        ->assertSee('Scheduled');

    // Open legacy row's panel
    $component->call('toggleDetails', $legacy->id)
        ->assertSee('Stored (snapshot)')
        ->assertSee('Trigger');

    // Isolate the legacy panel's details section from the HTML
    $html = $component->html();

    // Find the expanded row for the legacy backup (wire:show="$wire.expandedBackupId === {$legacy->id}")
    // The attribute value in HTML has escaped quotes: wire:show="\$wire.expandedBackupId === 3"
    preg_match(
        '/<tr\b[^>]*wire:show=\\"\\$wire\.expandedBackupId === '.$legacy->id.'\\"[^>]*>.*?<\/tr>/s',
        $html,
        $panelMatches
    );

    $legacyPanelHtml = $panelMatches[0] ?? '';

    // Legacy row: stored_bytes is not set, so Stored (snapshot) value must be exactly em dash (—)
    // Capture the div.font-mono.text-sm immediately after the "Stored (snapshot)" label
    // Blade @if/@else generates <!--[if BLOCK]><![endif]--> comments, so strip them out
    preg_match(
        '/Stored \(snapshot\)<\/p>.*?<div class="font-mono text-sm">(.*?)<\/div>/s',
        $legacyPanelHtml,
        $storedMatches
    );
    $storedValue = trim(preg_replace('/<!--\[if (BLOCK|ENDBLOCK)\]><!\[endif\]-->/', '', $storedMatches[1] ?? ''));
    expect($storedValue)->toBe('—');

    // Legacy row: trigger is null, so Trigger value must be exactly em dash (—)
    // Capture the div.font-mono.text-sm immediately after the "Trigger" label
    preg_match(
        '/Trigger<\/p>.*?<div class="font-mono text-sm">(.*?)<\/div>/s',
        $legacyPanelHtml,
        $triggerMatches
    );
    $triggerValue = trim(preg_replace('/<!--\[if (BLOCK|ENDBLOCK)\]><!\[endif\]-->/', '', $triggerMatches[1] ?? ''));
    expect($triggerValue)->toBe('—');

    // Legacy row renders no trigger pill beside its status badge.
    preg_match(
        '/<tr\b[^>]*?\bwire:click="toggleDetails\\('.$legacy->id.'\\)"[^>]*>.*?<\/tr>/s',
        $component->html(),
        $matches
    );
    expect(str_contains($matches[0] ?? '', '>Scheduled<') || str_contains($matches[0] ?? '', '>Manual<'))->toBeFalse();
});

it('persists repository changes on edit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Destination',
        'driver' => 's3',
        'path_prefix' => 'old-repo/path',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Updated Name')
        ->set('path_prefix', 'new-repo/path')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->path_prefix)->toBe('old-repo/path');
});

it('the account form has no repository password field', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertDontSee('repository-password')
        ->assertDontSee(__('Repository Password'));
});

it('deletes a completed run and its restores', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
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

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('forgetSnapshot')->once();
    app()->instance(ResticWrapper::class, $wrapper);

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
        'repository_id' => backup_repository_for($server1, $destination1)->id,
        'server_id' => $server1->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $runningBackup = Backup::factory()->create([
        'repository_id' => backup_repository_for($server2, $destination2)->id,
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

    $repositoryServer = Server::factory()->create(['user_id' => $destination->user_id]);
    $repository = backup_repository_for($repositoryServer, $destination);

    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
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
        ->assertSee($repository->path)
        ->assertSee('abc123def456')
        ->assertSee('3')
        ->assertSee('Deleting this run forgets its snapshot from the repository and deletes its restore records. Other runs are unaffected. Space is reclaimed by the next scheduled prune.');
});

it('forbids deleting a run on another user server', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $this->actingAs($user);

    $otherDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for($otherServer, $otherDestination)->id,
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

it('deletes a destination with runs and restores after consent', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With History',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    // Two completed backups
    $backup1 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDays(2),
        'completed_at' => now()->subDays(2)->addMinutes(30),
    ]);

    $backup2 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap2',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    // One restore on the first backup
    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup1->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    expect(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(2)
        ->and(Restore::whereIn('backup_id', [$backup1->id, $backup2->id])->count())->toBe(1);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->assertSee('2') // backup count
        ->assertSee('1') // restore count
        ->assertSee("Deleting this destination removes Storvanta's records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.")
        ->assertSee('I understand the remote snapshots remain but become unreachable through Storvanta.')
        ->assertSeeHtml('data-test="consent-delete-destination"')
        ->assertSeeHtml('data-flux-checkbox')
        // Consent checkbox must be ticked before submit enables
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull()
        ->and(Backup::whereIn('id', [$backup1->id, $backup2->id])->count())->toBe(0)
        ->and(Restore::whereIn('backup_id', [$backup1->id, $backup2->id])->count())->toBe(0);

    // Audit log with counts
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Destination With History',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('refuses deleting a destination when a server has it as preferred backup destination', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Preferred Destination',
    ]);

    $server1 = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Web Server',
    ]);

    $server2 = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'DB Server',
    ]);

    // Server1 has this destination as preferred
    $server1->update(['preferred_backup_destination_id' => $destination->id]);

    // Add a completed backup so the destination has history
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server1->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'preferred backup destination for server')
                && str_contains($text, 'Web Server')
                && ! str_contains($text, 'DB Server');
        })
        ->assertSet('showDeleteModal', true);

    // Destination and history survive
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(1);

    // Audit log as FAILURE
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Preferred Destination',
        'result' => AuditResult::FAILURE->value,
    ]);
});

it('refuses deleting a destination with in-flight backup runs', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'In-Flight Destination',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Active Server',
    ]);

    // Completed backup (should not block on its own)
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    // QUEUED backup - this should block
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'in-flight backup run')
                && str_contains($text, 'QUEUED or RUNNING');
        })
        ->assertSet('showDeleteModal', true);

    // Nothing deleted
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(2);

    // Audit log as FAILURE
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'In-Flight Destination',
        'result' => AuditResult::FAILURE->value,
    ]);
});

it('deletes a run-free destination with the unchanged flow (no consent checkbox)', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Empty Destination',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->assertDontSee("Deleting a destination removes Storvanta's records only")
        ->assertDontSeeHtml('data-test="consent-delete-destination"')
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull();

    // Audit log with zero counts
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Empty Destination',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('renders backup count, restore count, and note in the delete modal for a destination with runs', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With Runs',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    $backup1 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $backup2 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap2',
        'started_at' => now()->subHours(2),
        'completed_at' => now()->subHours(2)->addMinutes(30),
    ]);

    Restore::factory()->count(3)->create([
        'server_id' => $server->id,
        'backup_id' => $backup1->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    Restore::factory()->count(2)->create([
        'server_id' => $server->id,
        'backup_id' => $backup2->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    // Modal shows both counts and the note
    $component->assertSee('2') // backup count
        ->assertSee('5') // total restore count (3 + 2)
        ->assertSee("Deleting this destination removes Storvanta's records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.")
        ->assertSee('I understand the remote snapshots remain but become unreachable through Storvanta.')
        ->assertSeeHtml('data-test="consent-delete-destination"')
        ->assertSeeHtml('data-flux-checkbox');
});

it('renders consent checkbox with wire:model.live binding for reactivity', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With Runs',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    // The consent checkbox must use wire:model.live for reactivity
    // so ticking it commits the state and re-renders the disabled button
    $component->assertSeeHtml('wire:model.live="consentDeleteDestination"')
        ->assertSeeHtml('data-flux-checkbox');
});

it('searches run history by backup id', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Searchable Server',
    ]);

    $repository = backup_repository_for($server, $destination);

    $backup1 = Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'alpha-snapshot',
        'started_at' => now()->subHours(2),
        'completed_at' => now()->subHours(2)->addMinutes(30),
    ]);

    $backup2 = Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'beta-snapshot',
        'started_at' => now()->subHour(),
        'completed_at' => now()->subHour()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->set('historySearch', (string) $backup1->id);

    $component
        ->assertSee('#'.$backup1->id)
        ->assertDontSee('#'.$backup2->id);

    // Existing search branches survive: a server-name match still returns rows.
    $component
        ->set('historySearch', 'Searchable Server')
        ->assertSee('#'.$backup1->id)
        ->assertSee('#'.$backup2->id);
});

it('re-enables delete button when consent checkbox is ticked and disables when unticked', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With Runs',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    // Initially consent is false, button should be disabled
    $component->assertSeeHtml('data-test="confirm-delete-destination" disabled');

    // Tick the consent checkbox - button should be enabled (no disabled attribute)
    $component->set('consentDeleteDestination', true)
        ->assertDontSeeHtml('data-test="confirm-delete-destination" disabled');

    // Untick the consent checkbox - button should be disabled again
    $component->set('consentDeleteDestination', false)
        ->assertSeeHtml('data-test="confirm-delete-destination" disabled');
});

it('refuses delete when a QUEUED backup appears after confirmDelete but before delete', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Race Destination',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    // A completed backup exists at confirmDelete time (should not block on its own)
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true);

    // Between confirmDelete and delete, a QUEUED backup is created for this destination
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // The delete should now refuse because of the fresh in-flight check
    $component->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'in-flight backup run')
                && str_contains($text, 'QUEUED or RUNNING');
        })
        ->assertSet('showDeleteModal', true)
        ->assertSet('deletingDestination.id', $destination->id);

    // Destination and all backups survive
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(2);

    // Audit log as FAILURE with blocked_by_in_flight context
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Race Destination',
        'result' => AuditResult::FAILURE->value,
    ]);
});

it('refuses delete when a server is re-pointed to the destination after confirmDelete', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Re-pointed Destination',
    ]);

    $server1 = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Web Server',
    ]);

    $server2 = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'DB Server',
    ]);

    // At confirmDelete time, no server has this as preferred
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server1->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true);

    // Between confirmDelete and delete, server2 is updated to prefer this destination
    $server2->update(['preferred_backup_destination_id' => $destination->id]);

    // The delete should now refuse because of the fresh preferred-servers check
    $component->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'preferred backup destination for server')
                && str_contains($text, 'DB Server')
                && ! str_contains($text, 'Web Server');
        })
        ->assertSet('showDeleteModal', true)
        ->assertSet('deletingDestination.id', $destination->id);

    // Destination and history survive
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(1);

    // Audit log as FAILURE with blocked_by_servers context
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Re-pointed Destination',
        'result' => AuditResult::FAILURE->value,
    ]);
});

it('purge submit carries no loading indicator while typed path is unmatched', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
        'path' => '/data/repo/path',
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $repository)
        ->assertSet('showPurgeRepositoryModal', true)
        ->assertSeeHtml('data-test="confirm-purge-repository" disabled');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="confirm-purge-repository"[^>]*>.*?<\/button>/s', $html, $matches);
    expect($matches[0] ?? '')->not->toContain('data-flux-loading-indicator');
});

it('destination delete submit carries no loading indicator while records exist and consent unchecked', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With Runs',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->assertSeeHtml('data-test="confirm-delete-destination" disabled');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="confirm-delete-destination"[^>]*>.*?<\/button>/s', $html, $matches);
    expect($matches[0] ?? '')->not->toContain('data-flux-loading-indicator');
});

it('deletes destination on happy path and exercises RuntimeException catch backstop', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Happy Path Destination',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Test Server',
    ]);

    $backup1 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDays(2),
        'completed_at' => now()->subDays(2)->addMinutes(30),
    ]);

    $backup2 = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap2',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup1->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    expect(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(2)
        ->and(Restore::whereIn('backup_id', [$backup1->id, $backup2->id])->count())->toBe(1);

    // Mock BackupRunDeleter to throw RuntimeException to exercise the catch backstop
    $mockDeleter = Mockery::mock(BackupRunDeleter::class);
    $mockDeleter->shouldReceive('deleteRecordOnly')
        ->once()
        ->with(Mockery::type(Backup::class))
        ->andThrow(new RuntimeException('Cannot delete an in-flight backup run.'));
    $this->instance(BackupRunDeleter::class, $mockDeleter);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'in-flight backup run')
                && str_contains($text, 'QUEUED or RUNNING');
        })
        ->assertSet('showDeleteModal', true)
        ->assertSet('deletingDestination.id', $destination->id);

    // Nothing deleted due to the caught RuntimeException
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(2)
        ->and(Restore::whereIn('backup_id', [$backup1->id, $backup2->id])->count())->toBe(1);

    // Audit log as FAILURE with blocked_by_in_flight context from catch backstop
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'Happy Path Destination',
        'result' => AuditResult::FAILURE->value,
    ]);

    // No SUCCESS audit log
    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_id' => $destination->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('renders a running backup progress in run history', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'status' => BackupStatus::RUNNING,
        'phase' => BackupPhase::BACKING_UP,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'started_at' => now()->subMinutes(1),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('data-test="backup-progress-'.$backup->id.'"', false)
        ->assertSee('Backing up')
        ->assertSee('50%')
        ->assertSee('1 KB')
        ->assertSee('2 KB')
        ->assertSee('wire:poll.3s', false);
});

it('renders no progress block for a completed backup in run history', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'phase' => BackupPhase::BACKING_UP,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'started_at' => now()->subHours(1),
        'completed_at' => now()->subMinutes(30),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSee('data-test="backup-progress-'.$backup->id.'"', false);
});

it('renders no progress bar for a running backup with null progress percent', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'status' => BackupStatus::RUNNING,
        'phase' => BackupPhase::DUMPING_DATABASES,
        'progress_percent' => null,
        'progress_bytes_done' => null,
        'progress_total_bytes' => null,
        'started_at' => now()->subMinutes(1),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('data-test="backup-progress-'.$backup->id.'"', false)
        ->assertSee('Dumping databases')
        ->assertDontSee('data-test="ops-progress"', false)
        ->assertDontSee('data-flux-progress', false);
});

it('toasts danger and keeps the run when forgetSnapshot fails on deleteRun', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123def456',
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(30),
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('forgetSnapshot')->once()->andThrow(new RuntimeException('forget boom'));
    app()->instance(ResticWrapper::class, $wrapper);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->call('confirmDeleteRun', $backup)
        ->assertSet('showDeleteRunModal', true)
        ->call('deleteRun')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'forget boom');
        })
        ->assertSet('showDeleteRunModal', true);

    expect(Backup::find($backup->id))->not->toBeNull();
});

it('never calls forgetSnapshot when deleting a destination', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Dest No Forget',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination)->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('forgetSnapshot');
    app()->instance(ResticWrapper::class, $wrapper);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull();
});

it('requires acknowledgement when the account has repositories but no backups', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Repo Destination',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    $component->assertSee("Deleting this destination removes Storvanta's records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.")
        ->assertSee('I understand the remote snapshots remain but become unreachable through Storvanta.')
        ->assertSeeHtml('data-test="consent-delete-destination"')
        ->assertSeeHtml('data-flux-checkbox');

    $html = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-delete-destination"[^>]*>/', $html, $match);
    expect(preg_match('/\sdisabled(?=[\s>=])/', $match[0] ?? ''))->toBe(1);

    $component->set('consentDeleteDestination', true);

    $enabledHtml = $component->html();
    preg_match('/<button\b[^>]*data-test="confirm-delete-destination"[^>]*>/', $enabledHtml, $enabledMatch);
    expect(preg_match('/\sdisabled(?=[\s>=])/', $enabledMatch[0] ?? ''))->toBe(0);

    $component->set('consentDeleteDestination', false)
        ->call('delete');

    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(BackupRepository::find($repository->id))->not->toBeNull();

    $component->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

});

it('shows the warning and recovery kit link in the delete destination modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Destination With History',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);

    $repository = backup_repository_for($server, $destination);

    Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => Backup::where('repository_id', $repository->id)->first()->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    // Modal shows the updated warning copy
    $component->assertSee("Deleting this destination removes Storvanta's records only. The restic repositories and their snapshots remain in your storage account; because the repository paths and passwords are deleted, Storvanta will no longer be able to restore from them.")
        ->assertSee('I understand the remote snapshots remain but become unreachable through Storvanta.')
        // Recovery kit download link is present
        ->assertSeeHtml(route('recovery-kit.destination', $destination))
        ->assertSee('Download recovery kit');
});

it('shows the repository count in the account delete confirmation', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Repo Destination',
    ]);

    $server1 = Server::factory()->create(['user_id' => $user->id]);
    $server2 = Server::factory()->create(['user_id' => $user->id]);

    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server1->id,
    ]);
    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server2->id,
    ]);

    // Create a second destination with its own repository to prove scoping
    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Other Destination',
    ]);
    $otherServer = Server::factory()->create(['user_id' => $user->id]);
    BackupRepository::factory()->create([
        'backup_destination_id' => $otherDestination->id,
        'server_id' => $otherServer->id,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination);

    $component->assertSee('Repositories to be deleted')
        ->assertSeeHtml('data-test="destination-delete-repository-count"')
        ->assertSeeHtml('<span data-test="destination-delete-repository-count">2</span>');
});

it('deleting an account removes its repository records', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Repo Destination',
    ]);

    $server1 = Server::factory()->create(['user_id' => $user->id]);
    $server2 = Server::factory()->create(['user_id' => $user->id]);

    $repo1 = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server1->id,
    ]);
    $repo2 = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server2->id,
    ]);

    expect(BackupRepository::where('backup_destination_id', $destination->id)->count())->toBe(2);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    expect(BackupDestination::find($destination->id))->toBeNull()
        ->and(BackupRepository::find($repo1->id))->toBeNull()
        ->and(BackupRepository::find($repo2->id))->toBeNull()
        ->and(BackupRepository::where('backup_destination_id', $destination->id)->count())->toBe(0);
});

it('the destination delete audit context records the repository count', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Repo Destination',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);

    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertSet('showDeleteModal', false);

    $log = AuditLog::where('action', AuditAction::DESTINATION_DELETE)
        ->where('resource_id', $destination->id)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->context['deleted_repository_count'])->toBe(1);
});

it('renders the third repositories tab button', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->assertSeeHtml('data-test="tab-repositories"')
        ->assertSee(__('Repositories'));
});

it('shows a repository count column instead of the repository path column in the destinations table', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Counted Destination',
        'path_prefix' => 'hidden/prefix',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);

    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
    ]);
    BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => Server::factory()->create(['user_id' => $user->id])->id,
    ]);

    $component = Livewire::test('pages::backups.destinations');

    $component->assertSee('Repositories')
        ->assertSeeHtml('<span data-test="destination-repositories-'.$destination->id.'">2</span>')
        ->assertDontSee('hidden/prefix');
});

it('refuses deleting a destination with in-flight restore runs', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'In-Flight Restore Destination',
    ]);

    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Active Server',
    ]);

    $repository = backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination);

    // Completed backup (should not block on its own)
    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap1',
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(30),
    ]);

    // RUNNING restore - this should block the destination delete
    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('confirmDelete', $destination)
        ->assertSet('showDeleteModal', true)
        ->set('consentDeleteDestination', true)
        ->call('delete')
        ->assertDispatched('toast-show', function ($name, $params): bool {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'in-flight restore')
                && str_contains($text, 'QUEUED or RUNNING');
        })
        ->assertSet('showDeleteModal', true);

    // Destination, repository, backup, and restore rows survive
    expect(BackupDestination::find($destination->id))->not->toBeNull()
        ->and(BackupRepository::where('backup_destination_id', $destination->id)->count())->toBe(1)
        ->and(Backup::whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))->count())->toBe(1)
        ->and(Restore::whereIn('backup_id', [$backup->id])->count())->toBe(1);

    // A DESTINATION_DELETE FAILURE audit exists with blocked_by_in_flight_restore context
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_type' => BackupDestination::class,
        'resource_id' => $destination->id,
        'resource_label' => 'In-Flight Restore Destination',
        'result' => AuditResult::FAILURE->value,
    ]);

    // No SUCCESS audit log
    $this->assertDatabaseMissing('audit_logs', [
        'action' => AuditAction::DESTINATION_DELETE->value,
        'resource_id' => $destination->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('renders the new path prefix label and placeholder on the create form', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->assertSee('Repository path prefix (new repositories only)')
        ->assertSeeHtml('placeholder="acme/backups"');
});

it('rejects a path prefix containing a scheme on create', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Bad Prefix')
        ->set('driver', 's3')
        ->set('bucket', 'bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('path_prefix', 'rest:https://s3.example.com/bucket/path')
        ->call('store')
        ->assertHasErrors(['path_prefix']);

    expect(BackupDestination::count())->toBe(0);
});

it('rejects a path prefix containing a dot-dot segment on create', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', 'Bad Prefix')
        ->set('driver', 's3')
        ->set('bucket', 'bucket')
        ->set('accessKey', 'AKIA123')
        ->set('secretKey', 'secret123')
        ->set('path_prefix', 'foo/../bar')
        ->call('store')
        ->assertHasErrors(['path_prefix']);

    expect(BackupDestination::count())->toBe(0);
});

it('rejects an invalid path prefix on edit without changing the stored value', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Prefix Edit',
        'driver' => 's3',
        'bucket' => 'bucket',
        'path_prefix' => 'original/prefix',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('path_prefix', 'rest:https://example.com/x')
        ->call('update')
        ->assertHasErrors(['path_prefix']);

    $destination->refresh();
    expect($destination->path_prefix)->toBe('original/prefix');
});

it('renders the path prefix read-only on edit and leaves the stored value unchanged', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'name' => 'Prefix Edit',
        'driver' => 's3',
        'bucket' => 'bucket',
        'path_prefix' => 'original/prefix',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSeeHtml('readonly="readonly"')
        ->set('name', 'Renamed')
        ->set('path_prefix', 'changed/prefix')
        ->call('update')
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->name)->toBe('Renamed')
        ->and($destination->path_prefix)->toBe('original/prefix');
});

it('renders conditional credential placeholder copy on create vs edit forms', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $createHtml = Livewire::test('pages::backups.destinations')
        ->call('create')
        ->html();

    $createModalHtml = modalSegment($createHtml, 'create-destination');

    expect(substr_count($createModalHtml, 'placeholder="Required"'))->toBe(2)
        ->and(substr_count($createModalHtml, 'Leave blank to keep current'))->toBe(0);

    $editHtml = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->html();

    $editModalHtml = modalSegment($editHtml, 'edit-destination');

    expect(substr_count($editModalHtml, 'placeholder="Leave blank to keep current"'))->toBe(2)
        ->and(substr_count($editModalHtml, 'placeholder="Required"'))->toBe(0);
});

it('shows the pinned location note only in the edit modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('create');

    $createHtml = $component->html();

    $createModalHtml = modalSegment($createHtml, 'create-destination');

    expect(str_contains($createModalHtml, 'data-test="edit-pinned-location-note"'))->toBeFalse();

    $component->call('edit', $destination);

    $editHtml = $component->html();

    $editModalHtml = modalSegment($editHtml, 'edit-destination');

    expect(str_contains($editModalHtml, 'data-test="edit-pinned-location-note"'))->toBeTrue()
        ->and(str_contains($editModalHtml, 'affects only repositories created afterward'))->toBeTrue()
        ->and(str_contains($editModalHtml, 'path_prefix'))->toBeTrue();
});

it('pins the sidebar and page name and the repositories tab', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('backups.destinations'))->assertSee('Backup Destinations')->assertSee('Repositories');
});

it('names the repository in run history and the delete-run modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);
    $repository = backup_repository_for($server, $destination);

    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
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
        ->call('setActiveTab', 'history');

    $component->assertSee('Repository')
        ->assertSee($repository->path);

    $component->call('confirmDeleteRun', $backup);

    $component->assertSee('Repository')
        ->assertSee($repository->path);
});

it('renders a history timestamp with an absolute visible time and relative title', function (): void {
    $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));

    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for(Server::factory()->create(['user_id' => $destination->user_id]), $destination);

    Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHours(2),
        'completed_at' => now()->subHour(),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSeeHtml('title="2 hours ago"')
        ->assertSeeHtml('2026-01-01 10:00')
        ->assertSeeHtml('title="1 hour ago"')
        ->assertSeeHtml('2026-01-01 11:00');
});

it('renders the destinations and run-history tables as horizontally scrollable regions', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for($server, $destination);

    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $destinationsHtml = Livewire::test('pages::backups.destinations')->html();
    assertScrollRegion($destinationsHtml, 'Backup destinations', 'min-w-[56rem]');

    $historyHtml = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->html();
    assertScrollRegion($historyHtml, 'Backup run history', 'min-w-[68rem]');

    // Both tables' trailing Actions cells pin to the right edge so their
    // per-row actions stay reachable while the tables scroll horizontally.
    $loadXPath = function (string $html): DOMXPath {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    };

    $destinationCell = $loadXPath($destinationsHtml)
        ->query('//*[@data-test="edit-destination-'.$destination->id.'"]/ancestor::td[1]')
        ->item(0);
    expect($destinationCell)->not->toBeNull()
        ->and($destinationCell->getAttribute('class'))->toContain('last:sticky');

    $historyCell = $loadXPath($historyHtml)
        ->query('//*[@data-test="delete-run-'.$backup->id.'"]/ancestor::td[1]')
        ->item(0);
    expect($historyCell)->not->toBeNull()
        ->and($historyCell->getAttribute('class'))->toContain('last:sticky');
});

it('repository identity partial and modal paths render break-all', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = BackupRepository::factory()->create([
        'backup_destination_id' => $destination->id,
        'server_id' => $server->id,
        'path' => '/very/long/repository/path/that/should/wrap/0123456789/abcdefghijklmnopqrstuvwxyz',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => $repository->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => '0123456789abcdef0123456789abcdef01234567',
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('revealPassword', $repository->id)
        ->call('editRetention', $repository)
        ->call('confirmPurgeRepository', $repository)
        ->call('confirmDeleteRepository', $repository)
        ->call('confirmDeleteRun', $backup);

    $component->assertSeeHtml('class="font-mono text-xs break-all" data-test="reveal-repository-path"')
        ->assertSeeHtml('class="font-mono text-xs break-all" data-test="delete-repository-path"')
        ->assertSeeHtml('font-mono text-xs break-all" data-flux-subheading>')
        ->assertSeeHtml('class="font-mono text-xs break-all">'.$repository->path.'</div>')
        ->assertSeeHtml('class="font-mono text-xs break-all">'.$repository->path.'</span>');
});

it('wraps the repositories filter row on mobile', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSeeHtml('flex flex-wrap items-center gap-4')
        ->assertSee('Search repositories...')
        ->assertSee('All destinations');
});

it('wraps the history filter row on mobile', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSeeHtml('flex flex-wrap items-center gap-4')
        ->assertSee('Search history...');
});

it('renders the backup id as the first run-history column', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for($server, $destination);

    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $html = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->html();

    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    expect(trim($xpath->query('//table//thead//th[1]')->item(0)?->textContent))->toBe('Backup ID');
    expect(trim($xpath->query('//table//tbody//tr[1]/td[1]')->item(0)?->textContent))->toBe('#'.$backup->id);
});

it('renders destination row actions with row-action and row-action-danger classes', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
    ]);

    $component = Livewire::test('pages::backups.destinations');
    $html = $component->html();

    assertElementHasClass($html, 'edit-destination-'.$destination->id, 'row-action');
    assertElementHasClass($html, 'delete-destination-'.$destination->id, 'row-action-danger');
});

it('renders history timestamps in the user timezone', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for($server, $destination);

    Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::parse('2026-01-15 10:00:00', 'UTC'),
        'completed_at' => Carbon::parse('2026-01-15 10:05:00', 'UTC'),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');

    $component->assertSee('2026-01-15 12:00')
        ->assertSee('2026-01-15 12:05');
});

it('renders destination tooltips in the user timezone', function (): void {
    $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for($server, $destination);

    $backup = Backup::factory()->create([
        'repository_id' => $repository->id,
        'server_id' => $server->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => Carbon::parse('2026-01-15 10:00:00', 'UTC'),
        'completed_at' => Carbon::parse('2026-01-15 10:05:00', 'UTC'),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSeeHtml('title="2026-01-15 12:05"');

    $component->call('confirmDeleteRun', $backup);

    $modalHtml = modalSegment($component->html(), 'delete-run');

    expect($modalHtml)->toContain('title="2026-01-15 12:00"');
});
