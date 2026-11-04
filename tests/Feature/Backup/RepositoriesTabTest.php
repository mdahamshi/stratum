<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DestinationProbePhase;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\PurgeBackupRepositoryJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunDeleter;
use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\DestinationConnectionTester;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Js;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Web Host',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Primary Destination',
    ]);
    $this->repository = BackupRepository::factory()->create([
        'server_id' => $this->server->id,
        'backup_destination_id' => $this->destination->id,
        'path' => '/data/repo/path',
        'repository_password' => 'repo-password-value',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
        'initialized_at' => now(),
        'last_check_status' => 'ok',
    ]);
});

it('renders a repository row with server, path, status, and retention', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('Web Host')
        ->assertSee('/data/repo/path')
        ->assertSee('Initialized')
        ->assertSee('7 daily / 4 weekly / 12 monthly');
});

it('renders the horizontal scroll wrapper and the mono path', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSeeHtml('data-test="repositories-table-scroll"')
        ->assertSeeHtml('class="font-mono text-xs"');
});

it('filters repositories by destination and search', function (): void {
    $this->actingAs($this->user);

    $otherDestination = BackupDestination::factory()->create(['user_id' => $this->user->id, 'name' => 'Other Destination']);
    $otherServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Other Server']);
    $otherRepo = BackupRepository::factory()->create([
        'server_id' => $otherServer->id,
        'backup_destination_id' => $otherDestination->id,
        'path' => '/other/repo/path',
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    expect($component->get('repositories'))->toHaveCount(2);

    $component->set('repoDestinationFilter', (string) $this->destination->id)
        ->assertSee('/data/repo/path')
        ->assertDontSee('/other/repo/path');

    $component->set('repoDestinationFilter', '')
        ->set('repoSearch', 'Other Server')
        ->assertSee('/other/repo/path')
        ->assertDontSee('/data/repo/path');
});

it('reveals the repository password for the owner and audits it', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('revealPassword', $this->repository)
        ->assertSet('showRevealPasswordModal', true)
        ->assertSet('revealedPassword', 'repo-password-value')
        ->assertSee('repo-password-value');

    $log = AuditLog::where('action', AuditAction::REPOSITORY_PASSWORD_REVEAL)->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe($this->repository->path)
        ->and($log->result)->toBe(AuditResult::SUCCESS);
});

it('names the target in the reveal-password modal', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('revealPassword', $this->repository)
        ->assertSet('showRevealPasswordModal', true);

    $html = $component->html();
    $segment = modalSegment($html, 'reveal-repository-password');

    expect($segment)->toContain('data-test="reveal-repository-server"')
        ->and($segment)->toContain('data-test="reveal-repository-path"')
        ->and($segment)->toContain('Server:')
        ->and($segment)->toContain('Repository path:')
        ->and($segment)->toContain('Web Host')
        ->and($segment)->toContain('/data/repo/path');
});

it('blocks deleting the preferred repository and deletes a historical one', function (): void {
    $this->actingAs($this->user);

    // Preferred repository: server prefers this destination
    $this->server->update(['preferred_backup_destination_id' => $this->destination->id]);

    $preferredRepo = $this->repository;

    // Historical repository on another destination/server
    $histDestination = BackupDestination::factory()->create(['user_id' => $this->user->id, 'name' => 'Hist Destination']);
    $histServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Hist Server']);
    $histRepo = BackupRepository::factory()->create([
        'server_id' => $histServer->id,
        'backup_destination_id' => $histDestination->id,
        'path' => '/hist/repo/path',
    ]);

    // Backup + restore on historical repo to exercise counts
    $backup = Backup::factory()->create([
        'repository_id' => $histDestination->id,
        'server_id' => $histServer->id,
        'repository_id' => $histRepo->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $histServer->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    // Preferred: blocked
    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $preferredRepo)
        ->assertSet('showDeleteRepositoryModal', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'preferred');
        })
        ->assertSet('showDeleteRepositoryModal', true);

    expect(BackupRepository::find($preferredRepo->id))->not->toBeNull();

    // Historical: deleted, restores removed, backups cascade
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $histRepo)
        ->assertSet('showDeleteRepositoryModal', true)
        ->assertSeeHtml('<span data-test="delete-repository-backup-count">1</span>')
        ->assertSeeHtml('<span data-test="delete-repository-restore-count">1</span>') // backup/restore counts
        ->assertSeeHtml('data-test="consent-delete-repository"')
        ->assertSeeHtml('data-flux-checkbox')
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertSet('showDeleteRepositoryModal', false);

    expect(BackupRepository::find($histRepo->id))->toBeNull()
        ->and(Backup::where('repository_id', $histRepo->id)->count())->toBe(0)
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(0);
});

it('refuses to delete a repository without consent', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->assertSeeHtml('data-test="consent-delete-repository"')
        ->assertSeeHtml('data-flux-checkbox')
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'Storvanta records only');
        })
        ->assertSet('showDeleteRepositoryModal', true);

    expect(BackupRepository::find($this->repository->id))->not->toBeNull();

    $component->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertSet('showDeleteRepositoryModal', false);

    expect(BackupRepository::find($this->repository->id))->toBeNull();
});

it('rolls back and audits a blocked in-flight delete', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $deleter = Mockery::mock(BackupRunDeleter::class);
    $deleter->shouldReceive('deleteRecordOnly')
        ->once()
        ->with(Mockery::on(fn ($b) => $b->id === $backup->id))
        ->andReturnUsing(function ($b) {
            $b->delete();
            throw new RuntimeException('Cannot delete an in-flight backup run.');
        });
    app()->instance(BackupRunDeleter::class, $deleter);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'queued or running');
        })
        ->assertSet('showDeleteRepositoryModal', true);

    expect(BackupRepository::find($this->repository->id))->not->toBeNull()
        ->and(Backup::find($backup->id))->not->toBeNull();

    $log = AuditLog::where('action', AuditAction::REPOSITORY_DELETE)
        ->where('result', AuditResult::FAILURE)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe($this->repository->path)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->context['blocked_by_in_flight'])->toBeTrue();
});

it('records the repository delete audit with counts', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'success'
                && str_contains($text, 'Repository deleted');
        })
        ->assertSet('showDeleteRepositoryModal', false);

    expect(BackupRepository::find($this->repository->id))->toBeNull()
        ->and(Backup::where('repository_id', $this->repository->id)->count())->toBe(0)
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(0);

    $log = AuditLog::where('action', AuditAction::REPOSITORY_DELETE)
        ->where('result', AuditResult::SUCCESS)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe($this->repository->path)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->context['deleted_backup_count'])->toBe(1)
        ->and($log->context['deleted_restore_count'])->toBe(1);
});

it('refuses to delete while a restore is running', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'restore');
        })
        ->assertSet('showDeleteRepositoryModal', true);

    expect(BackupRepository::find($this->repository->id))->not->toBeNull()
        ->and(Backup::where('repository_id', $this->repository->id)->count())->toBe(1)
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(1);

    expect(AuditLog::where('action', AuditAction::REPOSITORY_DELETE)->exists())->toBeFalse();
});

it('refuses to delete while a backup is running', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'backup');
        })
        ->assertSet('showDeleteRepositoryModal', true);

    expect(BackupRepository::find($this->repository->id))->not->toBeNull()
        ->and(Backup::find($backup->id))->not->toBeNull();

    expect(AuditLog::where('action', AuditAction::REPOSITORY_DELETE)->exists())->toBeFalse();
});

it('purge requires the typed path and dispatches the job', function (): void {
    Queue::fake();

    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $this->repository)
        ->assertSet('showPurgeRepositoryModal', true);

    // Without typed path, no dispatch
    $component->call('purgeRepository')
        ->assertSet('showPurgeRepositoryModal', true);

    Queue::assertNothingPushed();

    // With typed path matching, dispatches
    $component->set('purgePathConfirmation', $this->repository->path)
        ->call('purgeRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'success'
                && str_contains($text, 'Repository purge queued');
        })
        ->assertSet('showPurgeRepositoryModal', false);

    Queue::assertPushed(PurgeBackupRepositoryJob::class, function ($job) {
        return $job->backupRepositoryId === $this->repository->id;
    });
});

it('the purge modal states the remote deletion and shows the repository path', function (): void {
    $this->actingAs($this->user);

    Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $this->repository)
        ->assertSet('showPurgeRepositoryModal', true);

    $component->assertSee('Purge repository')
        ->assertSee('This permanently deletes every snapshot in this repository and reclaims space. Past backup and restore records are kept, but their snapshots can no longer be restored. This cannot be undone.')
        ->assertSee('/data/repo/path')
        ->assertSee('Backup records referencing this repository')
        ->assertSeeHtml('<span data-test="purge-repository-backup-count">1</span>');
});

it('shows the account recovery kit link', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('Recovery kit')
        ->assertSeeHtml(route('recovery-kit.destination', $this->repository->destination));
});

it('a non-owner cannot see another user repositories', function (): void {
    $this->actingAs($this->otherUser);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    expect($component->get('repositories'))->toHaveCount(0);
    $component->assertDontSee('/data/repo/path');
});

it('a disconnected repository is refused before dispatch', function (): void {
    Queue::fake();

    $this->actingAs($this->user);

    $this->server->update(['connection_status' => ServerConnectionStatus::FAILED]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $this->repository)
        ->assertSet('showPurgeRepositoryModal', true)
        ->set('purgePathConfirmation', $this->repository->path)
        ->call('purgeRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && $text === 'The repository server is not connected; reconnect the server before purging.';
        });

    Queue::assertNothingPushed();
});

it('a non-owner cannot purge another user\'s repository', function (): void {
    Queue::fake();

    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $this->repository)
        ->assertSet('showPurgeRepositoryModal', true)
        ->set('purgePathConfirmation', $this->repository->path);

    $this->server->update(['user_id' => $this->otherUser->id]);

    $component->call('purgeRepository')->assertForbidden();

    Queue::assertNothingPushed();

    $this->expectException(CannotUpdateLockedPropertyException::class);
    Livewire::test('pages::backups.destinations')->set('purgingRepository', $this->repository);
});

it('renders the reveal copy handler with a JSON-encoded password', function (): void {
    $this->repository->update(['repository_password' => 'seg\\ment']);
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('revealPassword', $this->repository);

    $html = $component->html();

    $expected = Js::from('seg\\ment')->toHtml();

    expect($html)->toContain('navigator.clipboard.writeText('.$expected)
        ->and($html)->not->toContain("navigator.clipboard.writeText('seg\\ment')");
});

it('a probe that finds no repository does not stamp initialized_at', function (): void {
    $this->actingAs($this->user);

    $this->repository->update(['initialized_at' => null, 'last_check_status' => null]);

    $result = DestinationCheckResult::uninitialized();
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')->andReturn($result);
    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('testRepository', $this->repository, $tester);

    $fresh = $this->repository->fresh();
    expect($fresh->initialized_at)->toBeNull()
        ->and($fresh->last_check_status)->toBe('ok');
});

it('a probe that finds no repository clears a stale initialized stamp', function (): void {
    $this->actingAs($this->user);

    // Seed with a stale initialized_at and ok status
    $this->repository->update(['initialized_at' => now(), 'last_check_status' => 'ok']);

    $result = DestinationCheckResult::uninitialized();
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')->andReturn($result);
    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('testRepository', $this->repository, $tester);

    $fresh = $this->repository->fresh();
    expect($fresh->initialized_at)->toBeNull()
        ->and($fresh->last_check_status)->toBe('ok')
        ->and($fresh->status())->toBe('not_initialized');
});

it('edits a repository\'s retention and audits it', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('editRetention', $this->repository)
        ->assertSet('showRetentionModal', true)
        ->assertSet('keepDaily', 7)
        ->assertSet('keepWeekly', 4)
        ->assertSet('keepMonthly', 12)
        ->set('keepDaily', 3)
        ->set('keepWeekly', 2)
        ->set('keepMonthly', 1)
        ->call('saveRetention')
        ->assertSet('showRetentionModal', false);

    $fresh = $this->repository->fresh();

    expect($fresh->keep_daily)->toBe(3)
        ->and($fresh->keep_weekly)->toBe(2)
        ->and($fresh->keep_monthly)->toBe(1);

    $log = AuditLog::where('action', AuditAction::REPOSITORY_RETENTION_UPDATE)->first();

    expect($log)->not->toBeNull()
        ->and($log->result)->toBe(AuditResult::SUCCESS)
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe($this->repository->path)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->context['before'])->toBe(['keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12])
        ->and($log->context['after'])->toBe(['keep_daily' => 3, 'keep_weekly' => 2, 'keep_monthly' => 1]);
});

it('rejects an out-of-range retention', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('editRetention', $this->repository)
        ->set('keepDaily', 367)
        ->call('saveRetention')
        ->assertHasErrors(['keepDaily'])
        ->assertSet('showRetentionModal', true);

    $fresh = $this->repository->fresh();

    expect($fresh->keep_daily)->toBe(7)
        ->and($fresh->keep_weekly)->toBe(4)
        ->and($fresh->keep_monthly)->toBe(12);
});

it('rejects an all-zero retention set', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('editRetention', $this->repository)
        ->set('keepDaily', 0)
        ->set('keepWeekly', 0)
        ->set('keepMonthly', 0)
        ->call('saveRetention')
        ->assertHasErrors(['keepDaily'])
        ->assertSet('showRetentionModal', true);

    $fresh = $this->repository->fresh();

    expect($fresh->keep_daily)->toBe(7)
        ->and($fresh->keep_weekly)->toBe(4)
        ->and($fresh->keep_monthly)->toBe(12);
});

it('a non-owner cannot edit retention', function (): void {
    $this->actingAs($this->otherUser);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $instance = $component->instance();

    $component->call('editRetention', $this->repository)->assertForbidden();

    expect(fn () => $instance->editRetention($this->repository))
        ->toThrow(AuthorizationException::class);

    $fresh = $this->repository->fresh();

    expect($fresh->keep_daily)->toBe(7)
        ->and($fresh->keep_weekly)->toBe(4)
        ->and($fresh->keep_monthly)->toBe(12);
});

it('a probe that finds an initialized repository stamps initialized_at', function (): void {
    $this->actingAs($this->user);

    $this->repository->update(['initialized_at' => null, 'last_check_status' => null]);

    $result = DestinationCheckResult::initialized();
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')->andReturn($result);
    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('testRepository', $this->repository, $tester);

    $fresh = $this->repository->fresh();
    expect($fresh->initialized_at)->not->toBeNull()
        ->and($fresh->last_check_status)->toBe('ok');
});

it('a non-owner cannot reveal or delete a repository', function (): void {
    $this->actingAs($this->otherUser);

    // Test revealPassword
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $instance = $component->instance();

    $response = $component->call('revealPassword', $this->repository);
    $response->assertForbidden();

    // Test confirmDeleteRepository
    $component2 = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $instance2 = $component2->instance();

    $response2 = $component2->call('confirmDeleteRepository', $this->repository);
    $response2->assertForbidden();

    // Direct component instance calls throw AuthorizationException
    expect(fn () => $instance->revealPassword($this->repository, app(AuditLogger::class)))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $instance2->confirmDeleteRepository($this->repository))
        ->toThrow(AuthorizationException::class);

    // No audit log written
    expect(AuditLog::where('action', AuditAction::REPOSITORY_PASSWORD_REVEAL)->exists())->toBeFalse();
    expect(AuditLog::where('action', AuditAction::REPOSITORY_DELETE)->exists())->toBeFalse();

    // Repository still exists
    expect(BackupRepository::find($this->repository->id))->not->toBeNull();
});

it('purge refuses a non-empty wrong path', function (): void {
    Queue::fake();

    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmPurgeRepository', $this->repository)
        ->assertSet('showPurgeRepositoryModal', true);

    // Set wrong path and try to purge
    $component->set('purgePathConfirmation', 'wrong/path')
        ->call('purgeRepository')
        ->assertSet('showPurgeRepositoryModal', true);

    Queue::assertNothingPushed();
});

it('renders a gray Purged badge and hides the size for a purged repository', function (): void {
    $this->repository->update(['purged_at' => now()]);
    Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
        'manifest' => ['snapshot' => ['stored_bytes' => 104857600]], // 100 MB
    ]);
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSeeHtml('Purged')
        ->assertSeeHtml('data-test="repositories-table-scroll"')
        ->assertSeeHtml('—') // size column shows em dash
        ->assertDontSee('100 MB'); // the hides-size branch removes the stored size
});

it('restores normal status and size when a backup completes after purged_at', function (): void {
    $this->repository->update(['purged_at' => now()->subHour()]);
    $this->actingAs($this->user);

    // Repository shows purged initially
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSeeHtml('Purged');

    // Create a completed backup after the purge timestamp
    Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now(),
        'manifest' => ['snapshot' => ['stored_bytes' => 1024 * 1024 * 100]], // 100 MB
    ]);

    // Refresh and verify status is no longer purged
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertDontSeeHtml('Purged')
        ->assertSeeHtml('Initialized') // or error/not_initialized depending on state
        ->assertSee('100 MB'); // size is shown again
});

it('a purged repository without completed backups after purge shows Purged badge', function (): void {
    $this->repository->update([
        'purged_at' => now()->subHour(),
        'initialized_at' => now()->subDay(),
        'last_check_status' => 'ok',
    ]);
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    // Should show Purged badge (gray); no Preferred/Historical badge when
    // the server has no preferred destination.
    $component->assertSeeHtml('Purged')
        ->assertSeeHtml('—'); // size is em dash
});

it('a non-owner cannot forge the delete selector or confirm delete', function (): void {
    $this->actingAs($this->otherUser);

    // 1. Forging the selector via set() must throw CannotUpdateLockedPropertyException
    $this->expectException(CannotUpdateLockedPropertyException::class);
    Livewire::test('pages::backups.destinations')->set('deletingRepository', $this->repository);
});

it('a non-owner cannot call confirmDeleteRepository on another user\'s repository', function (): void {
    $this->actingAs($this->otherUser);

    // 2. Calling confirmDeleteRepository as non-owner must be forbidden
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $response = $component->call('confirmDeleteRepository', $this->repository);
    $response->assertForbidden();

    // 3. Repository and its backups must survive
    expect(BackupRepository::find($this->repository->id))->not->toBeNull();
    expect(Backup::where('repository_id', $this->repository->id)->count())->toBe(0); // no backups in fixture

    // 4. No REPOSITORY_DELETE audit row must exist
    expect(AuditLog::where('action', AuditAction::REPOSITORY_DELETE)->exists())->toBeFalse();
});

it('record-only delete soft-deletes the repository (deleted_at set, hidden from repositories tab, audit recorded)', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository')
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'success'
                && str_contains($text, 'Repository deleted');
        })
        ->assertSet('showDeleteRepositoryModal', false);

    // Repository is soft-deleted (deleted_at set, hidden from default queries)
    expect(BackupRepository::find($this->repository->id))->toBeNull()
        ->and(BackupRepository::withTrashed()->find($this->repository->id))->not->toBeNull()
        ->and(BackupRepository::withTrashed()->find($this->repository->id)->deleted_at)->not->toBeNull();

    // Backup and restore records are deleted
    expect(Backup::where('repository_id', $this->repository->id)->count())->toBe(0)
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(0);

    // Audit log is recorded
    $log = AuditLog::where('action', AuditAction::REPOSITORY_DELETE)
        ->where('result', AuditResult::SUCCESS)
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe($this->repository->path)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->context['deleted_backup_count'])->toBe(1)
        ->and($log->context['deleted_restore_count'])->toBe(1);
});

it('re-provisioning the same server+destination restores the soft-deleted row with same password and path', function (): void {
    $this->actingAs($this->user);

    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    // Delete the repository (soft delete)
    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->set('consentDeleteRepository', true)
        ->call('deleteRepository');

    $originalId = $this->repository->id;
    $originalPassword = $this->repository->repository_password;
    $originalPath = $this->repository->path;

    // Repository is soft-deleted
    expect(BackupRepository::find($originalId))->toBeNull()
        ->and(BackupRepository::withTrashed()->find($originalId))->not->toBeNull();

    // Re-provision the same server and destination
    $provisioner = app(BackupRepositoryProvisioner::class);
    $reprovisioned = $provisioner->forServerAndDestination($this->server, $this->destination);

    // Same row is restored
    expect($reprovisioned->id)->toBe($originalId)
        ->and($reprovisioned->repository_password)->toBe($originalPassword)
        ->and($reprovisioned->path)->toBe($originalPath)
        ->and($reprovisioned->deleted_at)->toBeNull()
        ->and(BackupRepository::count())->toBe(1);
});

it('shows the latest unpruned completed backup size and ignores a pruned backup', function (): void {
    $this->actingAs($this->user);

    // Pruned backup with a stored size — must be ignored by the size column.
    $prunedBackup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
        'pruned_at' => now()->subMinutes(30),
        'manifest' => ['snapshot' => ['stored_bytes' => 104857600]], // 100 MB
    ]);

    // Older unpruned backup with a different size — this is the one shown.
    $unprunedBackup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subDays(2),
        'pruned_at' => null,
        'manifest' => ['snapshot' => ['stored_bytes' => 52428800]], // 50 MB
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    // The size column shows the unpruned backup's size, not the pruned one's.
    $component->assertSee('50 MB')
        ->assertDontSee('100 MB');
});

it('shows the existing empty-size state when a repository has only a pruned backup', function (): void {
    $this->actingAs($this->user);

    Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
        'pruned_at' => now()->subMinutes(30),
        'manifest' => ['snapshot' => ['stored_bytes' => 104857600]], // 100 MB
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    // No unpruned completed backup exists: the size column shows the em dash.
    $component->assertSeeHtml('—')
        ->assertDontSee('100 MB');
});

it('shows an inline danger note and no loading indicator for a preferred repository', function (): void {
    $this->actingAs($this->user);

    $this->server->update(['preferred_backup_destination_id' => $this->destination->id]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true);

    $component->assertSee($this->server->name)
        ->assertSee($this->repository->path)
        ->assertSee('preferred')
        ->assertSeeHtml('data-test="preferred-repository-note"')
        ->assertSeeHtml('data-test="confirm-delete-repository" disabled');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="confirm-delete-repository"[^>]*>.*?<\/button>/s', $html, $matches);
    expect($matches[0] ?? '')->not->toContain('data-flux-loading-indicator');
});

it('carries no loading indicator when consent is unchecked or checked', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true);

    $component->assertSeeHtml('data-test="confirm-delete-repository" disabled');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="confirm-delete-repository"[^>]*>.*?<\/button>/s', $html, $matches);
    expect($matches[0] ?? '')->not->toContain('data-flux-loading-indicator');

    $component->set('consentDeleteRepository', true)
        ->assertDontSeeHtml('data-test="confirm-delete-repository" disabled');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="confirm-delete-repository"[^>]*>.*?<\/button>/s', $html, $matches);
    expect($matches[0] ?? '')->not->toContain('data-flux-loading-indicator');
});

it('keeps the repository as a tombstone when hide is selected', function (): void {
    $this->actingAs($this->user);

    // Create a completed backup and restore on the repository
    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $originalId = $this->repository->id;

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->set('consentDeleteRepository', true)
        ->set('deleteOutcome', 'hide')
        ->call('deleteRepository')
        ->assertSet('showDeleteRepositoryModal', false);

    // Repository is soft-deleted (tombstone survives)
    expect(BackupRepository::find($originalId))->toBeNull()
        ->and(BackupRepository::withTrashed()->find($originalId))->not->toBeNull();
});

it('forgets the repository permanently when forget is selected', function (): void {
    $this->actingAs($this->user);

    // Create a completed backup and restore on the repository
    $backup = Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $originalId = $this->repository->id;

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->set('consentDeleteRepository', true)
        ->set('deleteOutcome', 'forget')
        ->call('deleteRepository')
        ->assertSet('showDeleteRepositoryModal', false);

    // Repository is hard-deleted
    expect(BackupRepository::withTrashed()->find($originalId))->toBeNull();
    // Backup and restore rows are removed
    expect(Backup::find($backup->id))->toBeNull()
        ->and(Restore::find($restore->id))->toBeNull();
    // REPOSITORY_DELETE SUCCESS audit exists
    expect(AuditLog::where('action', AuditAction::REPOSITORY_DELETE)
        ->where('result', AuditResult::SUCCESS)
        ->where('resource_id', $originalId)
        ->exists())->toBeTrue();
});

it('testRepository toast carries the phased verdict text', function (): void {
    $this->actingAs($this->user);

    $this->repository->update(['initialized_at' => null, 'last_check_status' => null]);

    $result = DestinationCheckResult::failedAt(DestinationProbePhase::SSH, 1000, 'boom');
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')->andReturn($result);
    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('testRepository', $this->repository, $tester)
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && str_contains($text, 'Failed at SSH after 1 s: boom');
        });
});

it('refuses to test a repository on a disconnected server', function (): void {
    $this->actingAs($this->user);

    $this->server->update(['connection_status' => ServerConnectionStatus::FAILED]);

    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldNotReceive('test');
    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('testRepository', $this->repository, $tester)
        ->assertDispatched('toast-show', function ($name, $params) {
            $text = $params['slots']['text'] ?? '';

            return ($params['dataset']['variant'] ?? null) === 'danger'
                && $text === 'The repository server is not connected; reconnect the server before testing.';
        });
});

it('pins flux loading wiring on the row Test button', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $html = $component->html();
    preg_match('/<button[^>]*data-test="test-repository-'.$this->repository->id.'"[^>]*>/', $html, $matches);
    $button = $matches[0] ?? '';

    expect($button)
        ->toContain('wire:target="testRepository('.$this->repository->id.')"')
        ->and($button)->toContain('wire:loading.attr="data-flux-loading"');
});

it('names the target in the delete-repository modal', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->call('confirmDeleteRepository', $this->repository)
        ->assertSet('showDeleteRepositoryModal', true);

    $html = $component->html();
    $segment = modalSegment($html, 'delete-repository');

    expect($segment)->toContain('data-test="delete-repository-server"')
        ->and($segment)->toContain('data-test="delete-repository-path"')
        ->and($segment)->toContain('Server:')
        ->and($segment)->toContain('Repository path:')
        ->and($segment)->toContain('Web Host')
        ->and($segment)->toContain('/data/repo/path');
});

it('shows the no-match state when filters exclude all repositories', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->set('repoSearch', 'no-such-repository')
        ->assertSeeHtml('data-test="no-repository-matches"')
        ->assertSee('No repositories match these filters')
        ->assertSeeHtml('data-test="clear-repository-filters"');

    $component->call('clearRepoFilters')
        ->assertDontSeeHtml('data-test="no-repository-matches"')
        ->assertSee('/data/repo/path');
});

it('renders the empty state for a user with no repositories', function (): void {
    $freshUser = User::factory()->create();
    $this->actingAs($freshUser);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('No repositories yet')
        ->assertSeeHtml('data-test="manage-servers"')
        ->assertDontSeeHtml('data-test="no-repository-matches"');
});

it('exposes tablist role and aria-selected follows active tab', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations');
    $html = $component->html();

    expect($html)->toContain('role="tablist"')
        ->and($html)->toContain('role="tab"');

    // destinations active by default
    expect(substr_count($html, 'aria-selected="true"'))->toBe(1);
    expect($html)->toContain('aria-selected="false"');

    // repositories button inactive initially
    preg_match('/<button[^>]*data-test="tab-repositories"[^>]*>/', $html, $m);
    $repoButton = $m[0] ?? '';
    expect($repoButton)->toContain('aria-selected="false"');

    $component->call('setActiveTab', 'repositories');
    $html2 = $component->html();

    expect(substr_count($html2, 'aria-selected="true"'))->toBe(1);

    preg_match('/<button[^>]*data-test="tab-repositories"[^>]*>/', $html2, $m2);
    $repoButton2 = $m2[0] ?? '';
    expect($repoButton2)->toContain('aria-selected="true"');

    preg_match('/<button[^>]*data-test="tab-destinations"[^>]*>/', $html2, $m3);
    $destButton2 = $m3[0] ?? '';
    expect($destButton2)->toContain('aria-selected="false"');
});

it('renders aria-labels on the repositories controls', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSeeHtml('aria-label="Search repositories"')
        ->assertSeeHtml('aria-label="Filter repositories by destination"')
        ->assertSeeHtml('aria-label="Repositories per page"');
});

it('renders the scroll hint with the table and not on the empty state', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('Scroll sideways to see all columns.');

    // no-match state loses the hint
    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->set('repoSearch', 'no-such-repository')
        ->assertSeeHtml('data-test="no-repository-matches"');
    expect($component->html())->not->toContain('Scroll sideways to see all columns.');

    // empty state loses the hint
    $freshUser = User::factory()->create();
    $this->actingAs($freshUser);
    $emptyComponent = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('No repositories yet');
    expect($emptyComponent->html())->not->toContain('Scroll sideways to see all columns.');
});

it('the scroll region tag contains focus-visible:ring-2', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $html = $component->html();
    preg_match('/<[^>]*data-test="repositories-table-scroll"[^>]*>/', $html, $m);
    $tag = $m[0] ?? '';
    expect($tag)->toContain('focus-visible:ring-2');
});

it('renders the last backup relative time and a font-mono retention modal path', function (): void {
    $this->travelTo(Carbon::parse('2026-01-01 12:00:00'));
    $this->actingAs($this->user);

    Backup::factory()->create([
        'repository_id' => $this->repository->id,
        'server_id' => $this->server->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subDay(),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSee('1 day ago')
        ->assertSeeHtml('title="2025-12-31 12:00:00"');

    $component->call('editRetention', $this->repository)
        ->assertSet('showRetentionModal', true);

    expect(modalSegment($component->html(), 'retention-repository'))->toContain('font-mono text-xs');
});

it('renders the repository row actions with consistent labels', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories')
        ->assertSee('Edit retention')
        ->assertSee('Purge repository')
        ->assertSee('Delete records')
        ->assertDontSee('Purge snapshots');
});

it('renders no Historical badge when the server has no preferred destination', function (): void {
    $this->actingAs($this->user);

    $this->server->update(['preferred_backup_destination_id' => null]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSee('Initialized')
        ->assertDontSee('Historical');
});

it('renders Historical for the fixture repository when a preferred destination differs', function (): void {
    $this->actingAs($this->user);

    $second = BackupDestination::factory()->create(['user_id' => $this->user->id, 'name' => 'Second Destination']);
    $this->server->update(['preferred_backup_destination_id' => $second->id]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');

    $component->assertSee('Historical');
});

it('renders repository row actions with row-action and row-action-danger classes', function (): void {
    $this->actingAs($this->user);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'repositories');
    $html = $component->html();

    preg_match('/<[^>]*data-test="test-repository-'.$this->repository->id.'"[^>]*>/', $html, $testMatches);
    preg_match('/<[^>]*data-test="delete-repository-'.$this->repository->id.'"[^>]*>/', $html, $deleteMatches);

    expect($testMatches[0] ?? '')->toContain('row-action')
        ->and($deleteMatches[0] ?? '')->toContain('row-action-danger');
});
