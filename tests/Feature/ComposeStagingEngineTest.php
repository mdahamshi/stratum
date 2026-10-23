<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Services\Backup\ComposeStagingEngine;
use Illuminate\Support\Facades\Config;

/**
 * Feature tests for ComposeStagingEngine.
 *
 * Mirrors the DatabaseDumpEngine test pattern: mocks ServerExecutor
 * with exact-command-dispatch stubs, asserts the staging behavior.
 */
function cannedComposeExecutor(
    Server $server,
    array &$executed,
    array $overrides = [],
): array {
    $defaults = [
        // cat commands for reading compose files
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        // cat commands for reading .env files
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        // test -f for file existence check
        'test_f' => new CommandResult(0, "OK\n"),
        // mkdir -p for creating staging directories
        'mkdir_p' => new CommandResult(0, ''),
        // base64 decode write
        'base64_write' => new CommandResult(0, ''),
    ];

    $config = array_merge($defaults, $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // mkdir -p for staging directory
            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // cat for compose files
            if (str_starts_with($command, 'cat ')) {
                // Check if it's a .env file
                if (str_ends_with($command, '.env')) {
                    return $config['cat_env_file'];
                }

                return $config['cat_compose_file'];
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                // Check if it's testing for .env file - allow override
                if (str_contains($command, '.env') && isset($config['test_f_env'])) {
                    return $config['test_f_env'];
                }

                return $config['test_f'];
            }

            // base64 write: echo '...' | base64 -d > ...
            if (str_contains($command, 'base64 -d >')) {
                return $config['base64_write'];
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with($server);

    return [$executor];
}

beforeEach(function () {
    Config::set('backup.staging_dir', '/var/tmp/stratum');
});

it('stages compose files and .env for a single application', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // Create an application with compose config files
    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml', 'docker-compose.override.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('myproject')
        ->and($results[0]['working_dir'])->toBe('/home/user/myproject')
        ->and($results[0]['files'])->toHaveCount(3) // 2 compose files + .env
        ->and($results[0]['status'])->toBe('verified');

    // Verify the staged file paths - should be under {base}/{sid}/{bid}/compose/{project}
    $files = $results[0]['files'];
    expect($files[0])->toBe('/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml');
    expect($files[1])->toBe('/var/tmp/stratum/1/1/compose/myproject/docker-compose.override.yml');
    expect($files[2])->toBe('/var/tmp/stratum/1/1/compose/myproject/.env');

    // Verify mkdir commands - one for base compose dir, one for project dir
    $mkdirCommands = collect($executed)->filter(fn ($c) => str_starts_with($c, 'mkdir -p '))->values()->all();
    expect($mkdirCommands)->toHaveCount(2);
    expect($mkdirCommands[0])->toBe("mkdir -p '/var/tmp/stratum/1/1/compose'");
    expect($mkdirCommands[1])->toBe("mkdir -p '/var/tmp/stratum/1/1/compose/myproject'");
});

it('handles missing .env file gracefully', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed, [
        'cat_env_file' => new CommandResult(1, ''), // .env not found
        'test_f_env' => new CommandResult(1, ''), // test -f fails for .env only
    ]);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('myproject')
        ->and($results[0]['files'])->toHaveCount(1) // only docker-compose.yml
        ->and($results[0]['status'])->toBe('verified');

    // Verify the staged file path
    expect($results[0]['files'][0])->toBe('/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml');
});

it('marks status failed when a compose file cannot be read', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml', 'missing.yml'],
    ]);

    $executed = [];
    $fileIndex = 0;

    // Custom executor that fails on the second compose file
    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        'test_f' => new CommandResult(0, "OK\n"),
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
        'cat_compose_file_fail_second' => new CommandResult(1, 'No such file'),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$fileIndex): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            if (str_starts_with($command, 'cat ')) {
                if (str_ends_with($command, '.env')) {
                    return $config['cat_env_file'];
                }
                $fileIndex++;
                // Fail on the second file (missing.yml)
                if ($fileIndex === 2) {
                    return $config['cat_compose_file_fail_second'];
                }

                return $config['cat_compose_file'];
            }

            if (str_starts_with($command, 'test -f ')) {
                return $config['test_f'];
            }

            if (str_contains($command, 'base64 -d >')) {
                return $config['base64_write'];
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('myproject')
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['reason'])->not->toBeNull()
        ->and($results[0]['reason'])->toContain('missing.yml')
        ->and($results[0]['files'])->toHaveCount(2); // docker-compose.yml + .env (second compose file failed)
});

it('skips applications without compose_config_files', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // Application without compose config files
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'plain-app',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(0);
});

it('handles multiple applications with different compose projects', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'app1',
        'compose_project' => 'project1',
        'compose_working_dir' => '/home/user/project1',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'app2',
        'compose_project' => 'project2',
        'compose_working_dir' => '/home/user/project2',
        'compose_config_files' => ['docker-compose.yml', 'docker-compose.prod.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(2)
        ->and($results[0]['project'])->toBe('project1')
        ->and($results[1]['project'])->toBe('project2')
        ->and($results[0]['files'])->toHaveCount(2) // docker-compose.yml + .env
        ->and($results[1]['files'])->toHaveCount(3); // 2 compose files + .env

    // Verify paths are correct
    expect($results[0]['files'][0])->toBe('/var/tmp/stratum/1/1/compose/project1/docker-compose.yml');
    expect($results[0]['files'][1])->toBe('/var/tmp/stratum/1/1/compose/project1/.env');
    expect($results[1]['files'][0])->toBe('/var/tmp/stratum/1/1/compose/project2/docker-compose.yml');
    expect($results[1]['files'][1])->toBe('/var/tmp/stratum/1/1/compose/project2/docker-compose.prod.yml');
    expect($results[1]['files'][2])->toBe('/var/tmp/stratum/1/1/compose/project2/.env');
});

it('sanitizes project names for filesystem safety', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'my/project:name', // unsafe characters
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1);
    // Project name should be sanitized
    $files = $results[0]['files'];
    expect($files[0])->not->toContain('my/project:name');
    expect($files[0])->toContain('my-project-name'); // sanitized
    expect($files[0])->toBe('/var/tmp/stratum/1/1/compose/my-project-name/docker-compose.yml');
});

it('creates compose base directory even when no applications have compose data', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'repository' => 'test/repo',
        'repository_password' => 'password123',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // No applications with compose data
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'plain-app',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => null,
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(0);

    // The compose base directory should still be created (mkdir -p called)
    $mkdirCommands = collect($executed)->filter(fn ($c) => str_starts_with($c, 'mkdir -p '))->values()->all();
    expect($mkdirCommands)->toHaveCount(1);
    expect($mkdirCommands[0])->toBe("mkdir -p '/var/tmp/stratum/1/1/compose'");
});
