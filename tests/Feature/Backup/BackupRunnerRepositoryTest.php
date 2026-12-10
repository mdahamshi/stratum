<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRepositoryProvisioner;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('builds the repository url and password from the repository row', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'path_prefix' => '',
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $result = (new ResticRepository)->build($repository);

    expect($result['repository'])->toBe('s3:test-bucket/'.$repository->path)
        ->and($result['env']['RESTIC_REPOSITORY'])->toBe('s3:test-bucket/'.$repository->path)
        ->and($result['env']['RESTIC_PASSWORD'])->toBe($repository->repository_password);
});

it('provisions the repository when a run starts without one', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    expect(BackupRepository::where('server_id', $server->id)
        ->where('backup_destination_id', $destination->id)->count())->toBe(0);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new RuntimeException('boom'));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        // expected
    }

    expect(BackupRepository::where('server_id', $server->id)
        ->where('backup_destination_id', $destination->id)->count())->toBe(1);
});

it('stores repository_id on a created run', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new RuntimeException('boom'));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        // expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->where('repository_id', $repository->id)
        ->latest('id')
        ->first();

    expect($backup)->not->toBeNull()
        ->and($backup->repository_id)->toBe($repository->getKey());
});

it('adopts a queued run pinned to the same repository', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $queued = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => null,
    ]);

    $originalRepositoryId = $queued->repository_id;

    $executor = Mockery::mock(ServerExecutor::class);
    $capturedStatus = null;
    $executor->shouldReceive('execute')
        ->once()
        ->andReturnUsing(function () use ($queued, &$capturedStatus) {
            $capturedStatus = $queued->fresh()->status;
            throw new RuntimeException('boom');
        });
    $executor->shouldReceive('execute')->andThrow(new RuntimeException('boom'));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan, $queued);
    } catch (Throwable $e) {
        // expected
    }

    expect($capturedStatus)->toBe(BackupStatus::RUNNING)
        ->and($queued->fresh()->repository_id)->toBe($originalRepositoryId);
});

it('stamps the repository initialized after a successful init', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $result = new CommandResult(1, '', '');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use ($result): CommandResult {
        if ($command === 'id -u' || $command === 'id -g') {
            return new CommandResult(0, "1000\n");
        }

        if (str_contains($command, '--entrypoint sh')) {
            return new CommandResult(0, '');
        }

        return $result;
    });
    $executor->shouldReceive('disconnect')->andReturnNull();

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('initIfNeeded')->andReturnNull();
    $wrapper->shouldReceive('backup')->andThrow(new RuntimeException('boom later'));
    $wrapper->shouldReceive('disconnect')->andReturnNull();

    $dumpEngine = Mockery::mock(DatabaseDumpEngine::class);
    $dumpEngine->shouldReceive('runDumps')->andReturn([]);
    $composeEngine = Mockery::mock(ComposeStagingEngine::class);
    $composeEngine->shouldReceive('runStaging')->andReturn([]);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        $dumpEngine,
        $composeEngine,
        $wrapper,
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        // expected from later backup call
    }

    $fresh = $repository->fresh();
    expect($fresh->initialized_at)->not->toBeNull()
        ->and($fresh->last_checked_at)->not->toBeNull()
        ->and($fresh->last_check_status)->toBe('ok');
});

it('refuses a queued row whose repository (or server/plan) differs', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    // A foreign repository row: provisioned for a different destination.
    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'other-bucket',
    ]);
    $otherRepository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $otherDestination);

    $queued = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => $otherRepository->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => null,
    ]);

    $backupCountBefore = Backup::count();

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->never();
    $executor->shouldReceive('disconnect')->once()->with($server);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan, $queued);
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('does not belong')
            ->and($e->getMessage())->toContain('refusing to adopt');
    }

    expect($queued->fresh()->status)->toBe(BackupStatus::QUEUED)
        ->and(Backup::count())->toBe($backupCountBefore)
        ->and($queued->fresh()->repository_id)->toBe($otherRepository->getKey());
});

it('stamps the repository with an error when initIfNeeded throws', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $repository = app(BackupRepositoryProvisioner::class)->forServerAndDestination($server, $destination);

    $result = new CommandResult(1, '', '');

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use ($result): CommandResult {
        if ($command === 'id -u' || $command === 'id -g') {
            return new CommandResult(0, "1000\n");
        }

        if (str_contains($command, '--entrypoint sh')) {
            return new CommandResult(0, '');
        }

        return $result;
    });
    $executor->shouldReceive('disconnect')->andReturnNull();

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('initIfNeeded')->andThrow(new RuntimeException('init boom'));
    $wrapper->shouldReceive('disconnect')->andReturnNull();

    $dumpEngine = Mockery::mock(DatabaseDumpEngine::class);
    $dumpEngine->shouldReceive('runDumps')->andReturn([]);
    $composeEngine = Mockery::mock(ComposeStagingEngine::class);
    $composeEngine->shouldReceive('runStaging')->andReturn([]);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        $dumpEngine,
        $composeEngine,
        $wrapper,
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan);
    } catch (Throwable $e) {
        // expected
    }

    $fresh = $repository->fresh();
    expect($fresh->last_check_status)->toBe('error')
        ->and($fresh->last_checked_at)->not->toBeNull();
});
