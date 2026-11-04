<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\ServerConnectionStatus;
use App\Jobs\CleanupBackupRepositoryJob;
use App\Jobs\PurgeBackupRepositoryJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create([
        'user_id' => $this->user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $this->repository = BackupRepository::create([
        'server_id' => $this->server->id,
        'backup_destination_id' => $this->destination->id,
        'path' => 'servers/1/repos/1',
        'repository_password' => 'repo-secret',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
});

it('purges with the repository path and password', function (): void {
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('purgeRepository')
        ->once()
        ->with(
            Mockery::on(fn ($s) => $s->id === $this->server->id),
            Mockery::on(fn ($env) => is_array($env)
                && ($env['RESTIC_PASSWORD'] ?? null) === 'repo-secret'
                && str_contains($env['RESTIC_REPOSITORY'] ?? '', 'servers/1/repos/1')),
        );

    $runner = Mockery::mock(BackupRunner::class);

    (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
});

it('refuses a disconnected server', function (): void {
    $this->server->update(['connection_status' => ServerConnectionStatus::FAILED]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    expect(fn () => (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class)))
        ->toThrow(RuntimeException::class, 'The repository server is not connected; reconnect the server before purging.');
});

it('refuses a repository owned by another user', function (): void {
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    try {
        (new PurgeBackupRepositoryJob($this->repository->id, $this->otherUser->id))
            ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('The repository does not belong to the acting user.');
    }

    $log = AuditLog::where('action', AuditAction::REPOSITORY_PURGE)
        ->where('result', AuditResult::FAILURE)
        ->sole();

    expect($log->user_id)->toBe($this->otherUser->id)
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe('servers/1/repos/1')
        ->and($log->context['error'])->toBe('The repository does not belong to the acting user.');

    expect(BackupRepository::find($this->repository->id)->path)->toBe('servers/1/repos/1');
});

it('audits a build failure for a malformed repository', function (): void {
    $this->repository->update(['driver' => 'bogus']);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    try {
        (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
            ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
        $this->fail('Expected Throwable');
    } catch (Throwable $e) {
        expect($e->getMessage())->toContain('Unknown backup driver');
    }

    $log = AuditLog::where('action', AuditAction::REPOSITORY_PURGE)
        ->where('result', AuditResult::FAILURE)
        ->sole();

    expect($log->user_id)->toBe($this->user->id)
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe('servers/1/repos/1')
        ->and($log->context['error'])->toContain('Unknown backup driver');

    expect(BackupRepository::find($this->repository->id)->path)->toBe('servers/1/repos/1');
});

it('refuses while a backup is queued or running', function (): void {
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::QUEUED,
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    expect(fn () => (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class)))
        ->toThrow(RuntimeException::class, 'A backup is queued or running for this repository; wait for it to finish before purging.');
});

it('refuses while a restore is queued or running', function (): void {
    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => $this->repository->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::RUNNING,
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    expect(fn () => (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class)))
        ->toThrow(RuntimeException::class, 'A restore is queued or running for this repository; wait for it to finish before purging.');
});

it('keeps the repository when restic fails', function (): void {
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('purgeRepository')
        ->once()
        ->andThrow(new RuntimeException('Restic purge failed with exit code 1: boom'));

    $runner = Mockery::mock(BackupRunner::class);

    try {
        (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
            ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Restic purge failed');
    }

    $fresh = BackupRepository::find($this->repository->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->path)->toBe('servers/1/repos/1')
        ->and($fresh->repository_password)->toBe('repo-secret');

    // Assert the FAILURE audit log is recorded
    $log = AuditLog::where('action', AuditAction::REPOSITORY_PURGE)
        ->where('result', AuditResult::FAILURE)
        ->sole();

    expect($log->user_id)->toBe($this->user->id)
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe('servers/1/repos/1')
        ->and($log->context['error'])->toContain('Restic purge failed');
});

it('records the purge audit', function (): void {
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('purgeRepository')->once();

    $runner = Mockery::mock(BackupRunner::class);

    (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));

    $log = AuditLog::where('action', AuditAction::REPOSITORY_PURGE)->sole();

    expect($log->result)->toBe(AuditResult::SUCCESS)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->resource_type)->toBe(BackupRepository::class)
        ->and($log->resource_id)->toBe($this->repository->id)
        ->and($log->resource_label)->toBe('servers/1/repos/1')
        ->and($log->context['snapshot_scope'])->toBe('all')
        ->and($log->context['repository_id'])->toBe($this->repository->id);
});

it('stamps purged_at on successful purge', function (): void {
    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('purgeRepository')->once();

    $runner = Mockery::mock(BackupRunner::class);

    (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));

    $repository = $this->repository->fresh();
    expect($repository->purged_at)->not->toBeNull()
        ->and($repository->purged_at->diffInSeconds(now()))->toBeLessThan(5);
});

it('no-ops when the repository row is missing', function (): void {
    Log::spy();

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    (new PurgeBackupRepositoryJob(999999, $this->user->id))
        ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));

    Log::shouldHaveReceived('info')->once();
});

it('a guard refusal records a failure audit', function (): void {
    $this->server->update(['connection_status' => ServerConnectionStatus::FAILED]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    try {
        (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
            ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException) {
    }

    $log = AuditLog::where('action', AuditAction::REPOSITORY_PURGE)->first();

    expect($log)->not->toBeNull()
        ->and($log->result)->toBe(AuditResult::FAILURE)
        ->and($log->user_id)->toBe($this->user->id)
        ->and($log->context['error'])->toBe('The repository server is not connected; reconnect the server before purging.');
});

it('implements ShouldQueue', function (): void {
    $job = new PurgeBackupRepositoryJob($this->repository->id, $this->user->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class);
});

it('is unique per repository', function (): void {
    $job = new PurgeBackupRepositoryJob($this->repository->id, $this->user->id);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueFor)->toBe(7200)
        ->and($job->uniqueId())->toBe('purge-repository-'.$this->repository->id);
});

it('does not purge while another purge holds the repository lock', function (): void {
    $lock = Cache::lock('purge-repository-'.$this->repository->id, 60);

    expect($lock->get())->toBeTrue();

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('purgeRepository');

    $runner = Mockery::mock(BackupRunner::class);

    try {
        (new PurgeBackupRepositoryJob($this->repository->id, $this->user->id))
            ->handle($runner, new ResticRepository, $wrapper, app(AuditLogger::class));
    } finally {
        $lock->release();
    }

    expect(Cache::lock('purge-repository-'.$this->repository->id, 60)->get())->toBeTrue();
});

it('routes onto the redis-long connection and cleanup queue', function (): void {
    Queue::fake();

    PurgeBackupRepositoryJob::dispatch($this->repository->id, $this->user->id);

    Queue::assertPushedOn('cleanup', PurgeBackupRepositoryJob::class, function ($job) {
        return $job->backupRepositoryId === $this->repository->id;
    });

    Queue::assertPushed(PurgeBackupRepositoryJob::class, function ($job) {
        return $job->connection === 'redis-long';
    });
});

it('orders the purge and cleanup timeouts inside the supervisor', function (): void {
    expect(config('backup.purge_timeout_seconds'))->toBeLessThan((new PurgeBackupRepositoryJob(1, 1))->timeout);
    expect((new PurgeBackupRepositoryJob(1, 1))->timeout)->toBeLessThan(config('horizon.defaults.cleanup.timeout'));
    expect(config('backup.cleanup_timeout_seconds'))->toBeLessThan((new CleanupBackupRepositoryJob(1))->timeout);
    expect((new CleanupBackupRepositoryJob(1))->timeout)->toBeLessThan(config('horizon.defaults.cleanup.timeout'));
});
