<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Restore\RestoreTreeSweeper;
use App\Services\Shared\RootTree;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['restore.scratch_failed_retention_days' => 7]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('sweeps expired restore target trees not owned by in-flight restores', function (): void {
    $server = Server::factory()->create();

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    // find only returns directories older than 7 days (the -mtime +7 filter)
    $findOutput = "/var/tmp/stratum/restores/{$server->id}/old-tree-1\n/var/tmp/stratum/restores/{$server->id}/old-tree-2";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // rm -rf should be called for the two old trees
    $executor->shouldReceive('execute')
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree-1'")
        ->once()
        ->andReturn(new CommandResult(0));
    $executor->shouldReceive('execute')
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree-2'")
        ->once()
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toHaveCount(2)
        ->and($removed[0])->toBe("/var/tmp/stratum/restores/{$server->id}/old-tree-1")
        ->and($removed[1])->toBe("/var/tmp/stratum/restores/{$server->id}/old-tree-2");
});

it('skips trees owned by in-flight QUEUED restores', function (): void {
    $server = Server::factory()->create();

    // Create an in-flight QUEUED restore with a target path
    $inFlightRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/in-flight-tree",
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    // find returns both the in-flight tree and an old tree
    $findOutput = "/var/tmp/stratum/restores/{$server->id}/in-flight-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // Only the old tree should be removed
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toHaveCount(1)
        ->and($removed[0])->toBe("/var/tmp/stratum/restores/{$server->id}/old-tree");
});

it('skips trees owned by in-flight RUNNING restores', function (): void {
    $server = Server::factory()->create();

    // Create an in-flight RUNNING restore with a target path
    $inFlightRestore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::RUNNING,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/running-tree",
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/running-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toHaveCount(1)
        ->and($removed[0])->toBe("/var/tmp/stratum/restores/{$server->id}/old-tree");
});

it('skips trees owned by a COMPLETED restore whose deployment SUCCEEDED', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/deployed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    // find returns the deployed tree alongside an unowned expired tree
    $findOutput = "/var/tmp/stratum/restores/{$server->id}/deployed-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // A succeeded deployment may still use the tree: only the old tree is removed.
    // RootTree::remove() swallows executor throwables, so a delegated call would
    // not fail on its own — pin the deployed tree's rm explicitly as never-called.
    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/deployed-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});

it('sweeps a COMPLETED restore tree whose deployment FAILED', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/failed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::FAILED,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, "/var/tmp/stratum/restores/{$server->id}/failed-tree"));

    // A failed deployment does not keep the tree alive.
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/failed-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/failed-tree"]);
});

it('does not sweep when retention window is non-positive', function (): void {
    $server = Server::factory()->create();

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 0]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    // find should never be called
    $executor->shouldReceive('execute')->never();

    $removed = $sweeper->sweep($server);

    expect($removed)->toBeEmpty();
});

it('does not sweep outside the server root', function (): void {
    $server = Server::factory()->create();

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    // find returns a path outside the server root (should be skipped)
    $findOutput = "/var/tmp/stratum/restores/{$server->id}/old-tree\n/var/tmp/stratum/restores/other-server/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // Only the tree under this server's root should be removed
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toHaveCount(1)
        ->and($removed[0])->toBe("/var/tmp/stratum/restores/{$server->id}/old-tree");
});

it('sweeps a COMPLETED restore tree whose deployment SUCCEEDED with move=true-only (binds_restore_tree=false)', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/move-true-tree",
    ]);

    // Deployment with binds_restore_tree = false (all move=true)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => false,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, "/var/tmp/stratum/restores/{$server->id}/move-true-tree"));

    // A move=true-only deployment does not keep the tree alive.
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/move-true-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/move-true-tree"]);
});

it('skips a COMPLETED restore tree whose deployment SUCCEEDED with binds_restore_tree=NULL (conservative backfill)', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/null-flag-tree",
    ]);

    // Deployment with binds_restore_tree = NULL (legacy row, conservative backfill)
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => null,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/null-flag-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // NULL flag is treated as true (conservative): the deployed tree is kept.
    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/null-flag-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});

it('skips a COMPLETED restore tree whose deployment is PENDING', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/pending-deploy-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::PENDING,
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/pending-deploy-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    // A PENDING deployment keeps the tree alive (automated path at least as
    // conservative as the operator delete guard): the deployed tree is never removed.
    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/pending-deploy-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});

it('releases a COMPLETED restore tree whose binding stack is gone', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/deployed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
        'project' => 'binding-project',
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker ps -aq --filter label=com.docker.compose.project='binding-project'")
        ->andReturn(new CommandResult(0, ''));

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, "/var/tmp/stratum/restores/{$server->id}/deployed-tree"));

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/deployed-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/deployed-tree"]);
});

it('keeps a COMPLETED restore tree whose binding stack still has containers', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/deployed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
        'project' => 'binding-project',
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker ps -aq --filter label=com.docker.compose.project='binding-project'")
        ->andReturn(new CommandResult(0, "abc123\n"));

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/deployed-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/deployed-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});

it('keeps a COMPLETED restore tree when the binding-stack probe fails', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/deployed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
        'project' => 'binding-project',
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker ps -aq --filter label=com.docker.compose.project='binding-project'")
        ->andReturn(new CommandResult(1, ''));

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/deployed-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/deployed-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});

it('keeps a COMPLETED restore tree when at least one binding stack is alive', function (): void {
    $server = Server::factory()->create();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'status' => RestoreStatus::COMPLETED,
        'target_path' => "/var/tmp/stratum/restores/{$server->id}/deployed-tree",
    ]);

    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
        'project' => 'dead-project',
    ]);
    Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::SUCCEEDED,
        'binds_restore_tree' => true,
        'project' => 'alive-project',
    ]);

    $executor = Mockery::mock(ServerExecutor::class);
    $retention = new RestoreTreeRetention($executor, new RootTree($executor));
    config(['restore.scratch_failed_retention_days' => 7]);

    $sweeper = new RestoreTreeSweeper($executor, $retention);

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker ps -aq --filter label=com.docker.compose.project='dead-project'")
        ->andReturn(new CommandResult(0, ''));

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker ps -aq --filter label=com.docker.compose.project='alive-project'")
        ->andReturn(new CommandResult(0, "abc123\n"));

    $findOutput = "/var/tmp/stratum/restores/{$server->id}/deployed-tree\n/var/tmp/stratum/restores/{$server->id}/old-tree";
    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "find '/var/tmp/stratum/restores/{$server->id}' -mindepth 1 -maxdepth 1 -type d -mtime +7 2>/dev/null || true")
        ->andReturn(new CommandResult(0, $findOutput));

    $executor->shouldReceive('execute')
        ->never()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/deployed-tree'");

    $executor->shouldReceive('execute')
        ->once()
        ->with($server, "docker run --rm -v '/var/tmp/stratum/restores/{$server->id}':'/var/tmp/stratum/restores/{$server->id}' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum/restores/{$server->id}/old-tree'")
        ->andReturn(new CommandResult(0));

    $removed = $sweeper->sweep($server);

    expect($removed)->toBe(["/var/tmp/stratum/restores/{$server->id}/old-tree"]);
});
