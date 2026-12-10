<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Services\Backup\BackupImageReferences;
use App\Services\Backup\ComposeStagingEngine;
use Illuminate\Support\Facades\Config;

/**
 * Feature tests for ComposeStagingEngine.
 *
 * Mirrors the DatabaseDumpEngine test pattern: mocks ServerExecutor
 * with exact-command-dispatch stubs, asserts the staging behavior.
 */
function isEnvCatCommand(string $command): bool
{
    return str_ends_with($command, ".env'");
}

function stagedContents(array $executed): array
{
    $staged = [];

    foreach ($executed as $command) {
        if (! str_contains($command, 'base64 -d >')) {
            continue;
        }

        if (! preg_match("/^echo '([^']*)' \| base64 -d > '(.*)'$/s", $command, $m)) {
            throw new RuntimeException("Unexpected base64 write command: {$command}");
        }

        $decoded = base64_decode($m[1], true);

        if ($decoded === false) {
            throw new RuntimeException("Invalid base64 payload in command: {$command}");
        }

        $staged[$m[2]] = $decoded;
    }

    return $staged;
}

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
        // stat for file classification (default: file not found)
        'stat_file' => new CommandResult(1, '', "stat: cannot stat '': No such file or directory"),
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
                if (isEnvCatCommand($command)) {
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

            // stat for file classification on test -f failure
            if (str_starts_with($command, 'stat ')) {
                // Check if it's testing for .env file - allow override
                if (str_contains($command, '.env') && isset($config['stat_env'])) {
                    return $config['stat_env'];
                }

                return $config['stat_file'];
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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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

    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(3);
    expect($staged['/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml'])->toBe("version: '3'\nservices:\n  app:\n    image: nginx\n");
    expect($staged['/var/tmp/stratum/1/1/compose/myproject/docker-compose.override.yml'])->toBe("version: '3'\nservices:\n  app:\n    image: nginx\n");
    expect($staged['/var/tmp/stratum/1/1/compose/myproject/.env'])->toBe("POSTGRES_PASSWORD=secret\n");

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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
                if (isEnvCatCommand($command)) {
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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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

    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(5);
    expect($staged['/var/tmp/stratum/1/1/compose/project1/docker-compose.yml'])->toBe("version: '3'\nservices:\n  app:\n    image: nginx\n");
    expect($staged['/var/tmp/stratum/1/1/compose/project1/.env'])->toBe("POSTGRES_PASSWORD=secret\n");
    expect($staged['/var/tmp/stratum/1/1/compose/project2/docker-compose.yml'])->toBe("version: '3'\nservices:\n  app:\n    image: nginx\n");
    expect($staged['/var/tmp/stratum/1/1/compose/project2/docker-compose.prod.yml'])->toBe("version: '3'\nservices:\n  app:\n    image: nginx\n");
    expect($staged['/var/tmp/stratum/1/1/compose/project2/.env'])->toBe("POSTGRES_PASSWORD=secret\n");
});

it('sanitizes project names for filesystem safety', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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

it('stages present-but-unreadable compose config file via docker sidecar read', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $statCalled = false;
    $dockerSidecarCalled = false;

    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        'test_f' => new CommandResult(1, ''), // test -f fails (file appears missing)
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
        // stat command returns "Permission denied" - file exists but unreadable (exit 1, stderr)
        'stat_permission_denied' => new CommandResult(1, '', "stat: cannot stat '/home/user/myproject/docker-compose.yml': Permission denied"),
        // docker sidecar read succeeds
        'docker_sidecar_read' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$statCalled, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // test -f for verify on staging destination (must come before general test -f)
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return $config['test_f'];
            }

            // stat for file classification on test -f failure
            if (str_starts_with($command, 'stat ')) {
                $statCalled = true;

                return $config['stat_permission_denied'];
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled = true;

                return $config['docker_sidecar_read'];
            }

            // cat for compose files (should NOT be called since test -f failed)
            if (str_starts_with($command, 'cat ')) {
                if (isEnvCatCommand($command)) {
                    return $config['cat_env_file'];
                }

                return $config['cat_compose_file'];
            }

            // base64 write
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
        ->and($results[0]['status'])->toBe('verified')
        ->and($results[0]['files'])->toHaveCount(2); // docker-compose.yml + .env

    // Verify stat was called
    expect($statCalled)->toBeTrue();
    // Verify docker sidecar was called
    expect($dockerSidecarCalled)->toBeTrue();
    // Verify regular cat was NOT called for the compose file (since test -f failed)
    $catCommands = collect($executed)->filter(fn ($c) => str_starts_with($c, 'cat ') && str_contains($c, 'docker-compose.yml'))->values()->all();
    expect($catCommands)->toHaveCount(0);
});

it('stages present-but-unreadable .env file via docker sidecar read', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $statCalled = false;
    $dockerSidecarCalled = false;

    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        'test_f' => new CommandResult(0, "OK\n"),
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
        // test -f for .env fails
        'test_f_env_fail' => new CommandResult(1, ''),
        // stat for .env returns "Permission denied" (exit 1, stderr)
        'stat_env_permission_denied' => new CommandResult(1, '', "stat: cannot stat '/home/user/myproject/.env': Permission denied"),
        // docker sidecar read for .env succeeds
        'docker_sidecar_read_env' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$statCalled, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // test -f for verify on staging destination (must come before general test -f)
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for compose file (first file)
            if (str_starts_with($command, 'test -f ') && str_contains($command, 'docker-compose.yml')) {
                return $config['test_f'];
            }

            // test -f for .env
            if (str_starts_with($command, 'test -f ') && str_contains($command, '.env')) {
                return $config['test_f_env_fail'];
            }

            // stat for file classification on test -f failure
            if (str_starts_with($command, 'stat ')) {
                $statCalled = true;

                return $config['stat_env_permission_denied'];
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled = true;

                return $config['docker_sidecar_read_env'];
            }

            // cat for compose files
            if (str_starts_with($command, 'cat ') && str_contains($command, 'docker-compose.yml')) {
                return $config['cat_compose_file'];
            }

            // base64 write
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
        ->and($results[0]['status'])->toBe('verified')
        ->and($results[0]['files'])->toHaveCount(2); // docker-compose.yml + .env

    // Verify stat was called
    expect($statCalled)->toBeTrue();
    // Verify docker sidecar was called
    expect($dockerSidecarCalled)->toBeTrue();
});

it('fails staging when sidecar read also fails for compose file', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $statCalled = false;
    $dockerSidecarCalled = false;

    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        'test_f' => new CommandResult(1, ''), // test -f fails
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
        // stat returns "Permission denied" (exit 1, stderr)
        'stat_permission_denied' => new CommandResult(1, '', "stat: cannot stat '/home/user/myproject/docker-compose.yml': Permission denied"),
        // docker sidecar read also fails
        'docker_sidecar_read_fail' => new CommandResult(1, 'docker: Error response from daemon: OCI runtime create failed'),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$statCalled, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return $config['test_f'];
            }

            // stat for file classification on test -f failure
            if (str_starts_with($command, 'stat ')) {
                $statCalled = true;

                return $config['stat_permission_denied'];
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled = true;

                return $config['docker_sidecar_read_fail'];
            }

            // cat for compose files (should NOT be called)
            if (str_starts_with($command, 'cat ')) {
                if (isEnvCatCommand($command)) {
                    return $config['cat_env_file'];
                }

                return $config['cat_compose_file'];
            }

            // base64 write
            if (str_contains($command, 'base64 -d >')) {
                return $config['base64_write'];
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('myproject')
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['reason'])->toContain('unreadable directly')
        ->and($results[0]['reason'])->toContain('docker sidecar');
});

it('aggregates one manifest entry per compose project', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'app1',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'app2',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('myproject')
        ->and($results[0]['files'])->toBe([
            '/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml',
            '/var/tmp/stratum/1/1/compose/myproject/.env',
        ])
        ->and($results[0]['status'])->toBe('verified');

    $catCommands = collect($executed)->filter(fn ($c) => str_starts_with($c, 'cat '))->values()->all();
    $composeCats = array_filter($catCommands, fn ($c) => str_contains($c, 'docker-compose.yml') && ! str_contains($c, '.env'));
    $envCats = array_filter($catCommands, fn ($c) => str_ends_with($c, ".env'"));
    expect(array_values($composeCats))->toHaveCount(1);
    expect(array_values($envCats))->toHaveCount(1);
    expect(array_values($composeCats)[0])->toContain('/home/user/myproject/docker-compose.yml');
    expect(array_values($envCats)[0])->toContain('/home/user/myproject/.env');

    $sidecarCommands = collect($executed)->filter(fn ($c) => str_contains($c, 'docker run --rm --entrypoint cat'))->values()->all();
    expect($sidecarCommands)->toHaveCount(0);
});

it('stages compose file when direct cat is denied with permission error and sidecar succeeds', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $dockerSidecarCalled = 0;

    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'cat_env_file' => new CommandResult(0, "POSTGRES_PASSWORD=secret\n"),
        'test_f' => new CommandResult(0, "OK\n"),
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return $config['test_f'];
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled++;

                return new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n");
            }

            // cat for compose files - denied with permission error
            if (str_starts_with($command, 'cat ') && str_contains($command, 'docker-compose.yml')) {
                return new CommandResult(1, '', 'cat: /home/user/myproject/docker-compose.yml: Permission denied');
            }

            // cat for .env
            if (str_starts_with($command, 'cat ') && isEnvCatCommand($command)) {
                return $config['cat_env_file'];
            }

            // base64 write
            if (str_contains($command, 'base64 -d >')) {
                return $config['base64_write'];
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('verified')
        ->and($results[0]['files'])->toContain('/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml')
        ->and($dockerSidecarCalled)->toBe(1);
});

it('stages .env when direct cat is denied with permission error and sidecar succeeds', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $dockerSidecarCalled = 0;

    $config = [
        'cat_compose_file' => new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n"),
        'test_f' => new CommandResult(0, "OK\n"),
        'mkdir_p' => new CommandResult(0, ''),
        'base64_write' => new CommandResult(0, ''),
    ];

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return $config['mkdir_p'];
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return $config['test_f'];
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled++;

                return new CommandResult(0, "POSTGRES_PASSWORD=secret\n");
            }

            // cat for compose files - succeeds
            if (str_starts_with($command, 'cat ') && str_contains($command, 'docker-compose.yml')) {
                return $config['cat_compose_file'];
            }

            // cat for .env - denied with permission error
            if (str_starts_with($command, 'cat ') && isEnvCatCommand($command)) {
                return new CommandResult(1, '', 'cat: /home/user/myproject/.env: Permission denied');
            }

            // base64 write
            if (str_contains($command, 'base64 -d >')) {
                return $config['base64_write'];
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('verified')
        ->and($results[0]['files'])->toHaveCount(2)
        ->and($dockerSidecarCalled)->toBe(1);
});

it('does not use docker sidecar when test -f fails and stat reports No such file or directory', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['missing.yml'],
    ]);

    $executed = [];
    $dockerSidecarCalled = false;

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f fails for missing file
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(1, '');
            }

            // stat reports No such file or directory
            if (str_starts_with($command, 'stat ')) {
                return new CommandResult(1, '', "stat: cannot stat '/home/user/myproject/missing.yml': No such file or directory");
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled = true;

                return new CommandResult(0, '');
            }

            // cat for .env
            if (str_starts_with($command, 'cat ') && isEnvCatCommand($command)) {
                return new CommandResult(0, "POSTGRES_PASSWORD=secret\n");
            }

            // base64 write
            if (str_contains($command, 'base64 -d >')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['reason'])->toContain('No such file or directory')
        ->and($dockerSidecarCalled)->toBeFalse();
});

it('fails when .env is unreadable directly and docker sidecar also fails', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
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
    $dockerSidecarCalled = false;

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$dockerSidecarCalled): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for compose file succeeds
            if (str_starts_with($command, 'test -f ') && str_contains($command, 'docker-compose.yml')) {
                return new CommandResult(0, "OK\n");
            }

            // test -f for .env succeeds (so we go to cat path)
            if (str_starts_with($command, 'test -f ') && str_contains($command, '.env')) {
                return new CommandResult(0, "OK\n");
            }

            // docker sidecar read
            if (str_contains($command, 'docker run --rm --entrypoint cat')) {
                $dockerSidecarCalled = true;

                return new CommandResult(1, 'docker: Error response from daemon');
            }

            // cat for compose files succeeds
            if (str_starts_with($command, 'cat ') && str_contains($command, 'docker-compose.yml')) {
                return new CommandResult(0, "version: '3'\nservices:\n  app:\n    image: nginx\n");
            }

            // cat for .env denied with permission error
            if (str_starts_with($command, 'cat ') && isEnvCatCommand($command)) {
                return new CommandResult(1, '', 'cat: /home/user/myproject/.env: Permission denied');
            }

            // base64 write
            if (str_contains($command, 'base64 -d >')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['reason'])->toContain('unreadable directly')
        ->and($results[0]['reason'])->toContain('docker sidecar');
});

it('staging mkdir failure: base-directory permission denied', function (): void {
    $server = Server::factory()->create(['ssh_user' => 'stratum']);
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed, [
        'mkdir_p' => new CommandResult(1, '', "mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Permission denied"),
    ]);

    $engine = new ComposeStagingEngine($executor);

    try {
        $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain("mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Permission denied")
            ->and($e->getMessage())->toContain('Failed to create base staging directory')
            ->and($e->getMessage())->toContain('sudo chown -R')
            ->and($e->getMessage())->toContain('stratum')
            ->and($e->getMessage())->toContain('/var/tmp/stratum');
    }
});

it('staging mkdir failure: per-project permission denied', function (): void {
    $server = Server::factory()->create(['ssh_user' => 'stratum']);
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    $mkdirCount = 0;
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, &$mkdirCount): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                $mkdirCount++;
                if ($mkdirCount === 1) {
                    return new CommandResult(0, '');
                }

                return new CommandResult(1, '', "mkdir: cannot create directory '/var/tmp/stratum/1/1/compose/myproject': Permission denied");
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['reason'])->toContain('Failed to create staging directory')
        ->and($results[0]['reason'])->toContain('sudo chown -R');
});

it('staging mkdir failure: non-permission stderr', function (): void {
    $server = Server::factory()->create(['ssh_user' => 'stratum']);
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed, [
        'mkdir_p' => new CommandResult(1, '', "mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Read-only file system"),
    ]);

    $engine = new ComposeStagingEngine($executor);

    try {
        $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe("Failed to create base staging directory: mkdir: cannot create directory '/var/tmp/stratum/1/1/compose': Read-only file system")
            ->and($e->getMessage())->not->toContain('sudo chown -R');
    }
});

it('excludes archived applications from compose staging', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // Non-archived application with compose files
    $activeApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'active-app',
        'compose_project' => 'activeproject',
        'compose_working_dir' => '/home/user/activeproject',
        'compose_config_files' => ['docker-compose.yml'],
        'archived_at' => null,
    ]);

    // Archived application with compose files - should be excluded
    $archivedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'archived-app',
        'compose_project' => 'archivedproject',
        'compose_working_dir' => '/home/user/archivedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'archived_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    // Only the active app should be staged
    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('activeproject')
        ->and($results[0]['working_dir'])->toBe('/home/user/activeproject')
        ->and($results[0]['files'])->toHaveCount(2) // docker-compose.yml + .env
        ->and($results[0]['status'])->toBe('verified');

    // Verify the archived app's compose files were NOT staged
    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(2); // only active project's files
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/archivedproject/docker-compose.yml');
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/archivedproject/.env');
});

it('excludes applications with backup exclusion from compose staging', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // Included application with compose files
    $includedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'included-app',
        'compose_project' => 'includedproject',
        'compose_working_dir' => '/home/user/includedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => null,
    ]);

    // Excluded application with compose files (stack exclusion via BackupExclusion)
    $excludedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'excluded-app',
        'compose_project' => 'excludedproject',
        'compose_working_dir' => '/home/user/excludedproject',
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => null,
    ]);

    // Create a stack exclusion for the excluded app's project
    ComposeStack::create([
        'server_id' => $server->id,
        'compose_project' => 'excludedproject',
        'compose_working_dir' => '/home/user/excludedproject',
        'excluded_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    // Only the included app should be staged
    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('includedproject')
        ->and($results[0]['working_dir'])->toBe('/home/user/includedproject')
        ->and($results[0]['files'])->toHaveCount(2) // docker-compose.yml + .env
        ->and($results[0]['status'])->toBe('verified');

    // Verify the excluded app's compose files were NOT staged
    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(2); // only included project's files
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/excludedproject/docker-compose.yml');
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/excludedproject/.env');
});

it('excludes standalone application with backup_excluded_at from compose staging', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // Included standalone application with compose files
    $includedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'included-standalone',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => null,
    ]);

    // Excluded standalone application with compose files (application-level exclusion)
    $excludedApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'excluded-standalone',
        'compose_project' => null,
        'compose_working_dir' => null,
        'compose_config_files' => ['docker-compose.yml'],
        'backup_excluded_at' => now(),
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    // Only the included app should be staged
    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('unknown') // no compose_project
        ->and($results[0]['working_dir'])->toBe('')
        ->and($results[0]['files'])->toHaveCount(1) // docker-compose.yml only
        ->and($results[0]['status'])->toBe('verified');

    // Verify the excluded app's compose files were NOT staged
    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(1); // only included project's files
});

it('pins captured digest into compose file for matching service', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
        'compose_service' => 'app',
    ]);

    $executed = [];

    // Create BackupImageReferences with a digest for the 'app' service
    $imageReferences = BackupImageReferences::fromEntries([
        [
            'application_id' => $app->id,
            'container_name' => 'test-app',
            'compose_project' => 'myproject',
            'compose_working_dir' => '/home/user/myproject',
            'compose_service' => 'app',
            'image' => 'nginx:latest',
            'image_digest' => 'nginx@sha256:abc123def456',
        ],
    ]);

    // Custom executor that returns a compose file with services
    $composeContent = "version: '3'\nservices:\n  app:\n    image: nginx\n  db:\n    image: postgres\n";

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($composeContent, &$executed): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            // cat for compose file
            if (str_starts_with($command, 'cat ')) {
                return new CommandResult(0, $composeContent);
            }

            // base64 write: echo '...' | base64 -d > ...
            if (str_contains($command, 'base64 -d >')) {
                return new CommandResult(0, '');
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose', $imageReferences);

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('verified')
        ->and($results[0]['files'])->toHaveCount(2); // docker-compose.yml + .env

    // Verify the staged content has the pinned digest
    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(2);

    $stagedContent = $staged['/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml'];
    // The digest should be pinned - output uses inline style: app: { image: 'nginx@sha256:abc123def456' }
    expect($stagedContent)->toContain('nginx@sha256:abc123def456')
        ->and($stagedContent)->toContain('postgres');
});

it('leaves compose file unchanged when service has no captured digest and .env stays unchanged', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    $app = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'test-app',
        'compose_project' => 'myproject',
        'compose_working_dir' => '/home/user/myproject',
        'compose_config_files' => ['docker-compose.yml'],
        'compose_service' => 'app',
    ]);

    $executed = [];

    // Create BackupImageReferences WITHOUT a digest for the 'app' service
    $imageReferences = BackupImageReferences::fromEntries([
        [
            'application_id' => $app->id,
            'container_name' => 'test-app',
            'compose_project' => 'myproject',
            'compose_working_dir' => '/home/user/myproject',
            'compose_service' => 'app',
            'image' => 'nginx:latest',
            'image_digest' => null, // No digest
        ],
    ]);

    $composeContent = "version: '3'\nservices:\n  app:\n    image: nginx\n  db:\n    image: postgres\n";
    $envContent = "POSTGRES_PASSWORD=secret\n";

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($composeContent, $envContent, &$executed): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // test -f for file existence
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            // cat for compose file
            if (str_starts_with($command, 'cat ') && str_contains($command, 'docker-compose.yml')) {
                return new CommandResult(0, $composeContent);
            }

            // cat for .env file
            if (str_starts_with($command, 'cat ') && str_contains($command, '.env')) {
                return new CommandResult(0, $envContent);
            }

            // base64 write: echo '...' | base64 -d > ...
            if (str_contains($command, 'base64 -d >')) {
                return new CommandResult(0, '');
            }

            // test -f for verify on staging destination
            if (str_starts_with($command, 'test -f ') && str_contains($command, '/compose/') && str_contains($command, '&& echo OK')) {
                return new CommandResult(0, "OK\n");
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes()->with($server);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose', $imageReferences);

    expect($results)->toHaveCount(1)
        ->and($results[0]['status'])->toBe('verified');

    // Verify the staged content - compose file should be unchanged, .env should be unchanged
    $staged = stagedContents($executed);
    expect($staged)->toHaveCount(2);

    $stagedCompose = $staged['/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml'];
    $stagedEnv = $staged['/var/tmp/stratum/1/1/compose/myproject/.env'];

    // Compose file should NOT have any digest pinned (no @sha256: in output)
    expect($stagedCompose)->not->toContain('@sha256:')
        ->and($stagedCompose)->toContain('image: nginx')
        ->and($stagedCompose)->toContain('image: postgres');

    // .env should be unchanged
    expect($stagedEnv)->toBe($envContent);
});

it('excludes Stratum-owned applications from compose staging while staging a normal application', function (): void {
    $server = Server::factory()->create();
    $destination = BackupDestination::factory()->create([
        'driver' => 's3',
        'endpoint' => null,
        'bucket' => 'test-bucket',
        'access_key' => 'AKIA...',
        'secret_key' => 'secret...',
        'path_prefix' => 'test/repo',
    ]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::RUNNING,
    ]);

    // A pre-fix Application row for Stratum's own verification stack.
    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'stratum-verify-1-2-app',
        'compose_project' => 'stratum-verify-1-2-app',
        'compose_working_dir' => '/home/user/stratum-verify-1-2-app',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'normal-app',
        'compose_project' => 'normalproject',
        'compose_working_dir' => '/home/user/normalproject',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    $executed = [];
    [$executor] = cannedComposeExecutor($server, $executed);

    $engine = new ComposeStagingEngine($executor);
    $results = $engine->runStaging($server, $backup->id, '/var/tmp/stratum/1/1/compose');

    expect($results)->toHaveCount(1)
        ->and($results[0]['project'])->toBe('normalproject')
        ->and($results[0]['working_dir'])->toBe('/home/user/normalproject')
        ->and($results[0]['files'])->toHaveCount(2) // docker-compose.yml + .env
        ->and($results[0]['status'])->toBe('verified');

    $staged = stagedContents($executed);
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/stratum-verify-1-2-app/docker-compose.yml');
    expect(array_keys($staged))->not->toContain('/var/tmp/stratum/1/1/compose/stratum-verify-1-2-app/.env');
});
