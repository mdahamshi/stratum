<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunDeploymentJob;
use App\Jobs\RunRestoreJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\ContainerPollResult;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Services\Deploy\DatabaseImporter;
use App\Services\Deploy\DeployBundleBuilder;
use App\Services\Deploy\DeploymentPlanner;
use App\Services\Deploy\MigrationDeployer;
use App\Services\RemoteContainerProbe;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Throwable;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->destination = BackupDestination::factory()->create();
    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'destination_id' => $this->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);
});

function createTestDeployer(): MigrationDeployer
{
    $executor = Mockery::mock(ServerExecutor::class);
    // Mock home directory resolution
    $executor->shouldReceive('execute')
        ->with(Mockery::type(Server::class), 'printf %s "$HOME"')
        ->andReturn(new CommandResult(0, '/home/user', ''));
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundleExecutor->shouldReceive('disconnect')->andReturnNull();
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $importerExecutor->shouldReceive('disconnect')->andReturnNull();
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('disconnect')->andReturnNull();
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturnNull();
    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

function createThrowingDeployer(): MigrationDeployer
{
    // Create a real deployer with a mock planner that throws during build
    // The deploy() method catches this and logs with redacted error
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->with(Mockery::type(Server::class), 'printf %s "$HOME"')
        ->andReturn(new CommandResult(0, '/home/user', ''));
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $executor->shouldReceive('disconnect')->andReturnNull();

    // Planner that throws
    $planner = Mockery::mock(DeploymentPlanner::class);
    $planner->shouldReceive('build')
        ->andThrow(new RuntimeException('unexpected error -e PASSWORD=secret123'));

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundleExecutor->shouldReceive('disconnect')->andReturnNull();
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $importerExecutor->shouldReceive('disconnect')->andReturnNull();
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('disconnect')->andReturnNull();
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturnNull();
    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    return new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );
}

/**
 * Create a partial mock of MigrationDeployer whose deploy() throws but recordWholeRunFailure() works.
 * This tests RunDeploymentJob's own catch block, not MigrationDeployer's internal catch.
 */
function createMockThrowingDeployer(): MigrationDeployer
{
    // Create a minimal real deployer
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->with(Mockery::type(Server::class), 'printf %s "$HOME"')
        ->andReturn(new CommandResult(0, '/home/user', ''));
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundleExecutor->shouldReceive('disconnect')->andReturnNull();
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $importerExecutor->shouldReceive('disconnect')->andReturnNull();
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('disconnect')->andReturnNull();
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturnNull();
    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    $realDeployer = new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );

    // Create a partial mock that only overrides deploy()
    $deployer = Mockery::mock($realDeployer);
    $deployer->shouldReceive('deploy')
        ->once()
        ->andThrow(new RuntimeException('unexpected error -e PASSWORD=secret123'));
    // recordWholeRunFailure() will use the real implementation

    return $deployer;
}

/**
 * Create a spy MigrationDeployer that records deploy() calls and verifies the Restore argument.
 * Guard behavior (deploy_after_restore, status, target_server_id) is tested in MigrationDeployerTest.
 */
function createDeployerSpy(Restore $expectedRestore): MigrationDeployer
{
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->with(Mockery::type(Server::class), 'printf %s "$HOME"')
        ->andReturn(new CommandResult(0, '/home/user', ''));
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $planner = new DeploymentPlanner;

    $bundleExecutor = Mockery::mock(ServerExecutor::class);
    $bundleExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $bundleExecutor->shouldReceive('disconnect')->andReturnNull();
    $bundle = new DeployBundleBuilder($bundleExecutor);

    $importerExecutor = Mockery::mock(ServerExecutor::class);
    $importerExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $importerExecutor->shouldReceive('disconnect')->andReturnNull();
    $compose = new ComposeCommandBuilder;
    $importer = new DatabaseImporter($importerExecutor, $compose);

    $launcherExecutor = Mockery::mock(ServerExecutor::class);
    $launcherExecutor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $launcherExecutor->shouldReceive('disconnect')->andReturnNull();
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')->andReturn(new ContainerPollResult(
        timed_out: false, exit_code: 0, health_status: 'exited', state: ['running' => false, 'exit_code' => 0, 'health' => null]
    ));
    $probe->shouldReceive('cleanupContainer')->andReturnNull();
    $launcher = new ComposeStackLauncher($launcherExecutor, $compose, $probe);

    $realDeployer = new MigrationDeployer(
        $executor,
        $planner,
        $bundle,
        $importer,
        $launcher
    );

    // Create a partial mock that records deploy() calls and verifies the Restore argument
    $deployer = Mockery::mock($realDeployer);
    $deployer->shouldReceive('deploy')
        ->once()
        ->with(Mockery::on(function (Restore $passed) use ($expectedRestore) {
            return $passed->id === $expectedRestore->id
                && $passed->relationLoaded('server')
                && $passed->relationLoaded('backup')
                && $passed->relationLoaded('targetServer');
        }))
        ->andReturnUsing(function (Restore $restore) use ($realDeployer) {
            return $realDeployer->deploy($restore);
        });

    return $deployer;
}

describe('RunDeploymentJob', function (): void {
    it('implements ShouldQueue and carries the restore id', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        $job = new RunDeploymentJob($restore->id);

        expect($job)->toBeInstanceOf(ShouldQueue::class)
            ->and($job->restoreId)->toBe($restore->id);
    });

    it('routes onto the redis-long connection and restore queue', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        RunDeploymentJob::dispatch($restore->id);

        Queue::assertPushedOn('restore', RunDeploymentJob::class, fn (RunDeploymentJob $job): bool => $job->restoreId === $restore->id);

        Queue::assertPushed(RunDeploymentJob::class, fn (RunDeploymentJob $job): bool => $job->connection === 'redis-long');
    });

    it('handle calls MigrationDeployer::deploy exactly once with the loaded restore (server, backup, targetServer relations)', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Create a spy that records the call and delegates to real deployer
        $deployer = createDeployerSpy($restore);

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // The spy's shouldReceive('deploy')->once() will fail if not called exactly once
        // The andReturnUsing verifies the restore passed has the correct id and relations loaded
    });

    it('deployer guard: calls deploy() once with restore when deploy_after_restore is false (guard behavior covered in MigrationDeployerTest)', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => false,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        // Create a spy that records the call
        $deployer = createDeployerSpy($restore);

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // The spy's shouldReceive('deploy')->once() verifies deployer is called once
        // MigrationDeployerTest covers the guard returning early without executor commands
    });

    it('deployer guard: calls deploy() once with restore when restore status is not COMPLETED (guard behavior covered in MigrationDeployerTest)', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::FAILED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        // Create a spy that records the call
        $deployer = createDeployerSpy($restore);

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // The spy's shouldReceive('deploy')->once() verifies deployer is called once
        // MigrationDeployerTest covers the guard returning early without executor commands
    });

    it('deployer guard: calls deploy() once with restore when target_server_id is null (guard behavior covered in MigrationDeployerTest)', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => null,
        ]);

        // Create a spy that records the call
        $deployer = createDeployerSpy($restore);

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // The spy's shouldReceive('deploy')->once() verifies deployer is called once
        // MigrationDeployerTest covers the guard returning early without executor commands
    });

    it('handle catches any throwable from deploy() and does not rethrow', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Create a mocked deployer whose deploy() throws directly
        // This tests RunDeploymentJob's own catch block
        $deployer = createMockThrowingDeployer();

        $job = new RunDeploymentJob($restore->id);
        // Should not throw - exception is caught and recorded
        $job->handle($deployer);

        // Should have created a durable FAILED deployment row with project __deployment__
        $deployment = Deployment::where('restore_id', $restore->id)
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->phase)->toBeNull();
        expect($deployment->error)->toContain('unexpected error');
        expect($deployment->error)->not->toContain('secret123');
    });

    it('handle logs the failure when deploy() throws', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Create a mocked deployer whose deploy() throws directly
        // This tests RunDeploymentJob's own catch block
        $deployer = createMockThrowingDeployer();

        Log::spy();

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // Verify the job's own logging (not MigrationDeployer's)
        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) use ($restore) {
            return $message === 'RunDeploymentJob caught unexpected exception'
                && isset($context['restore_id'])
                && $context['restore_id'] === $restore->id
                && str_contains($context['error'], 'unexpected error')
                && ! str_contains($context['error'], 'secret123');
        }, 1);
    });
});

describe('RunRestoreJob dispatches RunDeploymentJob', function (): void {
    it('QUEUED restore with deploy_after_restore true whose run completes dispatches RunDeploymentJob exactly once', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::QUEUED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        $runner = Mockery::mock(RestoreRunner::class);
        $runner->shouldReceive('run')
            ->once()
            ->with(Mockery::type(Restore::class))
            ->andReturnUsing(function (Restore $restore): void {
                $restore->update(['status' => RestoreStatus::COMPLETED]);
            });

        $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
        $reaper->shouldReceive('reap')
            ->once()
            ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
            ->andReturn(0);

        $job = new RunRestoreJob($restore->id);
        $job->handle($runner, $reaper);

        $fresh = $restore->fresh();
        expect($fresh->status)->toBe(RestoreStatus::COMPLETED)
            ->and($fresh->deploy_after_restore)->toBeTrue();

        Queue::assertPushedTimes(RunDeploymentJob::class, 1, function ($dispatchedJob) use ($restore) {
            return $dispatchedJob->restoreId === $restore->id;
        });
    });

    it('QUEUED restore with deploy_after_restore false does not dispatch RunDeploymentJob', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::QUEUED,
            'deploy_after_restore' => false,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        $runner = Mockery::mock(RestoreRunner::class);
        $runner->shouldReceive('run')
            ->once()
            ->with(Mockery::type(Restore::class))
            ->andReturnUsing(function (Restore $restore): void {
                $restore->update(['status' => RestoreStatus::COMPLETED]);
            });

        $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
        $reaper->shouldReceive('reap')
            ->once()
            ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
            ->andReturn(0);

        $job = new RunRestoreJob($restore->id);
        $job->handle($runner, $reaper);

        $fresh = $restore->fresh();
        expect($fresh->status)->toBe(RestoreStatus::COMPLETED)
            ->and($fresh->deploy_after_restore)->toBeFalse();

        Queue::assertNotPushed(RunDeploymentJob::class);
    });

    it('restore that ends FAILED does not dispatch RunDeploymentJob even if flag is true', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::QUEUED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        $runner = Mockery::mock(RestoreRunner::class);
        $runner->shouldReceive('run')
            ->once()
            ->with(Mockery::type(Restore::class))
            ->andReturnUsing(function (Restore $restore): void {
                $restore->update(['status' => RestoreStatus::FAILED]);
            });

        $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
        $reaper->shouldReceive('reap')
            ->once()
            ->with(Mockery::on(fn ($s) => $s->id === $this->server->id))
            ->andReturn(0);

        $job = new RunRestoreJob($restore->id);

        try {
            $job->handle($runner, $reaper);
        } catch (Throwable) {
            // expected
        }

        $fresh = $restore->fresh();
        expect($fresh->status)->toBe(RestoreStatus::FAILED);

        Queue::assertNotPushed(RunDeploymentJob::class);
    });
});
