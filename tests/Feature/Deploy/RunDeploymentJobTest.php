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
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use App\Services\RemoteContainerProbe;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use App\Services\Shared\ComposeInputResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
    $this->destination = BackupDestination::factory()->create();
    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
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

    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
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

    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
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
 * Create a mock deployer that throws an exception from a function with a secret argument.
 * This tests that the log context does not include function call arguments (which can contain secrets).
 */
function createMockThrowingDeployerWithSecretArg(): MigrationDeployer
{
    // Create a minimal real deployer
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->with(Mockery::type(Server::class), 'printf %s "$HOME"')
        ->andReturn(new CommandResult(0, '/home/user', ''));
    $executor->shouldReceive('execute')->andReturn(new CommandResult(0, '', ''));
    $executor->shouldReceive('disconnect')->andReturnNull();

    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
    );

    // Create a partial mock that throws from a function with a secret argument
    // The secret is passed as a function argument, not embedded in the exception message
    $deployer = Mockery::mock($realDeployer);
    $deployer->shouldReceive('deploy')
        ->once()
        ->andThrow(callInternalFunctionWithSecret('super-secret-db-password-123'));
    // recordWholeRunFailure() will use the real implementation

    return $deployer;
}

/**
 * Helper that returns an exception thrown from an internal function that takes a secret argument.
 * The trace would include the secret if getTraceAsString() were logged.
 */
function callInternalFunctionWithSecret(string $secret): RuntimeException
{
    try {
        internalFunctionThatThrows($secret);
    } catch (RuntimeException $e) {
        return $e;
    }

    // Should never reach here
    return new RuntimeException('unexpected');
}

function internalFunctionThatThrows(string $password): void
{
    throw new RuntimeException('database connection failed');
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

    $stackProjectPlanBuilder = new StackProjectPlanBuilder(new ComposeInputResolver);
    $planner = new DeploymentPlanner($stackProjectPlanBuilder, new ComposeInputResolver);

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
        $launcher,
        new ComposeInputResolver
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

    it('handle logs exception class but not secret arguments from trace', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Create a mocked deployer that throws from a function with a secret argument
        $deployer = createMockThrowingDeployerWithSecretArg();

        Log::spy();

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // Verify the job's own logging - should NOT contain the secret from the trace
        // and should NOT contain argument text (since we removed trace logging)
        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) use ($restore) {
            return $message === 'RunDeploymentJob caught unexpected exception'
                && isset($context['restore_id'])
                && $context['restore_id'] === $restore->id
                && str_contains($context['error'], 'database connection failed')
                && ! str_contains($context['error'], 'super-secret-db-password-123')
                && isset($context['exception'])
                && $context['exception'] === RuntimeException::class
                // Verify no trace key exists (we removed it)
                && ! array_key_exists('trace', $context);
        }, 1);

        // Verify the durable Deployment row error is redacted (doesn't contain the secret)
        $deployment = Deployment::where('restore_id', $restore->id)
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->error)->not->toContain('super-secret-db-password-123');
    });

    it('handle reaps stale in-flight deployments before deploying', function (): void {
        config(['deploy.reap_threshold_seconds' => 2]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Seed a stale PENDING deployment row so the reap runs over a non-empty scope.
        $staleDeployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'status' => DeploymentStatus::PENDING,
            'started_at' => null,
            'completed_at' => null,
            'phase' => 'volumes',
            'log_tail' => 'pending log tail',
        ]);
        $staleDeployment->forceFill(['created_at' => now()->subSeconds(5), 'updated_at' => now()->subSeconds(5)])->saveQuietly();

        $order = [];

        $realReaper = new StaleInFlightDeploymentReaper;
        $reaperSpy = Mockery::spy(StaleInFlightDeploymentReaper::class);
        $reaperSpy->shouldReceive('reap')
            ->once()
            ->with(Mockery::on(fn ($r) => $r instanceof Restore && $r->id === $restore->id))
            ->andReturnUsing(function (Restore $r) use ($realReaper, &$order) {
                $order[] = 'reap';

                return $realReaper->reap($r);
            });
        $this->app->instance(StaleInFlightDeploymentReaper::class, $reaperSpy);

        $deployer = Mockery::mock(MigrationDeployer::class);
        $deployer->shouldReceive('deploy')
            ->once()
            ->andReturnUsing(function () use (&$order) {
                $order[] = 'deploy';
            });

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        $reaperSpy->shouldHaveReceived('reap')
            ->once()
            ->with(Mockery::on(fn ($r) => $r instanceof Restore && $r->id === $restore->id));

        // Ordering witness: reap's marker must precede deploy's.
        expect(array_search('reap', $order, true))->toBeLessThan(array_search('deploy', $order, true));

        // The reaper ran over a non-empty scope: the stale row is FAILED.
        $staleDeployment->refresh();
        expect($staleDeployment->status)->toBe(DeploymentStatus::FAILED);
    });

    it('handle records a durable __deployment__ FAILED row when the pre-deploy reaper throws', function (): void {
        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
            'target_path' => '/restore/path',
        ]);

        // Bind a reaper spy whose reap stub throws.
        $reaperSpy = Mockery::spy(StaleInFlightDeploymentReaper::class);
        $reaperSpy->shouldReceive('reap')
            ->once()
            ->andThrow(new RuntimeException('reaper blew up'));
        $this->app->instance(StaleInFlightDeploymentReaper::class, $reaperSpy);

        // Deployer mock: deploy must NEVER be called.
        $deployer = Mockery::mock(createTestDeployer());
        $deployer->shouldReceive('deploy')->never();

        $job = new RunDeploymentJob($restore->id);
        $job->handle($deployer);

        // Durable whole-run failure row written by the catch block.
        $deployment = Deployment::where('restore_id', $restore->id)
            ->where('project', '__deployment__')
            ->first();
        expect($deployment)->not->toBeNull();
        expect($deployment->status)->toBe(DeploymentStatus::FAILED);
        expect($deployment->completed_at)->not->toBeNull();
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

        Queue::assertPushedTimes(RunDeploymentJob::class, 1);

        Queue::assertPushed(RunDeploymentJob::class, function (RunDeploymentJob $job) use ($restore): bool {
            return $job->restoreId === $restore->id;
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

describe('RunDeploymentJob unique lock', function (): void {
    /**
     * Two dispatches for the same restore while the first is queued push one job.
     * The unique lock (ShouldBeUnique with uniqueId based on restore id) prevents duplicate dispatch.
     */
    it('two dispatches for same restore while first is queued pushes only one job', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        // Dispatch the job twice in quick succession
        RunDeploymentJob::dispatch($restore->id);
        RunDeploymentJob::dispatch($restore->id);

        // Only one job should be pushed due to unique lock
        Queue::assertPushedTimes(RunDeploymentJob::class, 1);

        Queue::assertPushed(RunDeploymentJob::class, function (RunDeploymentJob $job) use ($restore): bool {
            return $job->restoreId === $restore->id;
        });
    });

    /**
     * After the unique lock is released (job completes or lock TTL expires),
     * a new dispatch pushes again.
     */
    it('dispatch after unique lock releases pushes again', function (): void {
        Queue::fake();

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'status' => RestoreStatus::COMPLETED,
            'deploy_after_restore' => true,
            'target_server_id' => Server::factory()->create()->id,
        ]);

        // Dispatch first time
        RunDeploymentJob::dispatch($restore->id);

        Queue::assertPushedTimes(RunDeploymentJob::class, 1);

        // Clear the queue fake to simulate lock release
        Queue::fake();

        // Dispatch again - should push a new job since the lock was released
        RunDeploymentJob::dispatch($restore->id);

        Queue::assertPushedTimes(RunDeploymentJob::class, 1);

        Queue::assertPushed(RunDeploymentJob::class, function (RunDeploymentJob $job) use ($restore): bool {
            return $job->restoreId === $restore->id;
        });
    });
});
