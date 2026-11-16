<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\ContainerPollResult;
use App\Services\RemoteContainerProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('backup.pg_image', 'postgres:16-alpine');
    Config::set('backup.mysql_image', 'mysql:8.0');
    Config::set('backup.poll_interval_ms', 10);
    Config::set('backup.max_run_seconds', 10);
});

function makeDb(array $overrides = []): array
{
    return array_merge([
        'container_name' => 'postgres',
        'container_id' => 'abc123',
        'slug' => 'postgres',
        'engine' => 'postgres',
        'image_base' => 'postgres',
        'env' => [
            'POSTGRES_USER' => 'postgres',
            'POSTGRES_DB' => 'test',
            'POSTGRES_PASSWORD' => 'secret',
        ],
        'network_mode' => 'bridge',
        'service' => 'db',
        'compose_project' => 'proj',
    ], $overrides);
}

it('probes the source server version and uses postgres:14-alpine when probe returns 140002', function (): void {
    $server = Server::factory()->create();
    $probeExit = 0;
    $probeOutput = "140002\n";

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $probeExit, $probeOutput): CommandResult {
            $executed[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                return new CommandResult($probeExit, $probeOutput);
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probeCommands = [];
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$probeCommands): ContainerPollResult {
            $probeCommands[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $probeCmds = array_values(array_filter($executed, fn ($c) => str_contains($c, 'SHOW server_version_num')));
    expect($probeCmds)->not->toBeEmpty();
    expect($probeCmds[0])->toContain('--network container:abc123');
    expect($probeCmds[0])->toContain('SHOW server_version_num');

    $dumpCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_dump')));
    expect($dumpCmds)->not->toBeEmpty();
    expect($dumpCmds[0])->toContain('postgres:14-alpine');
});

it('falls back to the configured pg_image on non-zero probe exit', function (): void {
    $server = Server::factory()->create();

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                return new CommandResult(1, '');
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probeCommands = [];
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$probeCommands): ContainerPollResult {
            $probeCommands[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $dumpCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_dump')));
    $probeCmds = array_values(array_filter($executed, fn ($c) => str_contains($c, 'SHOW server_version_num')));
    expect($probeCmds)->not->toBeEmpty();
    expect($dumpCmds)->not->toBeEmpty();
    expect($dumpCmds[0])->toContain('postgres:16-alpine');
});

it('falls back to the configured pg_image on unparseable probe output', function (): void {
    $server = Server::factory()->create();

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                return new CommandResult(0, "not-a-number\n");
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probeCommands = [];
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$probeCommands): ContainerPollResult {
            $probeCommands[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $dumpCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_dump')));
    $probeCmds = array_values(array_filter($executed, fn ($c) => str_contains($c, 'SHOW server_version_num')));
    expect($probeCmds)->not->toBeEmpty();
    expect($dumpCmds)->not->toBeEmpty();
    expect($dumpCmds[0])->toContain('postgres:16-alpine');
});

it('uses the same derived image for the integrity-check sidecar', function (): void {
    $server = Server::factory()->create();

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                return new CommandResult(0, "140002\n");
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probeCommands = [];
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$probeCommands): ContainerPollResult {
            $probeCommands[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $dumpCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_dump')));
    $integrityCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_restore')));
    expect($dumpCmds)->not->toBeEmpty();
    expect($integrityCmds)->not->toBeEmpty();
    expect($dumpCmds[0])->toContain('postgres:14-alpine');
    expect($integrityCmds[0])->toContain('postgres:14-alpine');
});

it('falls back to the configured pg_image when the probe throws', function (): void {
    $server = Server::factory()->create();

    $executed = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
            $executed[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                throw new RuntimeException('boom');
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probeCommands = [];
    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$probeCommands): ContainerPollResult {
            $probeCommands[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $dumpCmds = array_values(array_filter($probeCommands, fn ($c) => str_contains($c, 'pg_dump')));
    $probeCmds = array_values(array_filter($executed, fn ($c) => str_contains($c, 'SHOW server_version_num')));
    expect($probeCmds)->not->toBeEmpty();
    expect($dumpCmds)->not->toBeEmpty();
    expect($dumpCmds[0])->toContain('postgres:16-alpine');
});

it('chmods the dump file to 0600 immediately after a successful dump', function (): void {
    $server = Server::factory()->create();

    // One ordered timeline of every command the engine issues, whether it went
    // through the executor or the container probe, so ordering is observable.
    $timeline = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$timeline): CommandResult {
            $timeline[] = $command;
            if (str_contains($command, 'SHOW server_version_num')) {
                return new CommandResult(0, "140002\n");
            }
            if (str_starts_with($command, 'test -f ')) {
                return new CommandResult(0, "OK\n");
            }

            return new CommandResult(0, '');
        });

    $probe = Mockery::mock(RemoteContainerProbe::class);
    $probe->shouldReceive('runAndPoll')
        ->andReturnUsing(function ($srv, $name, $cmd, $opts) use (&$timeline): ContainerPollResult {
            $timeline[] = $cmd;

            return ContainerPollResult::exited(['running' => false, 'exit_code' => 0, 'health' => null]);
        });
    $probe->shouldReceive('cleanupContainer')->zeroOrMoreTimes();

    $engine = new DatabaseDumpEngine($executor, $probe);
    $engine->runDumps($server, 1, '/tmp/staging', [makeDb()]);

    $dumpIndex = null;
    $chmodIndex = null;
    $verifyIndex = null;
    foreach ($timeline as $index => $entry) {
        if ($dumpIndex === null && str_contains($entry, 'pg_dump')) {
            $dumpIndex = $index;
        }
        if ($chmodIndex === null && str_contains($entry, 'chmod 0600')) {
            $chmodIndex = $index;
        }
        if ($verifyIndex === null && str_starts_with($entry, 'test -f ')) {
            $verifyIndex = $index;
        }
    }

    expect($dumpIndex)->not->toBeNull()
        ->and($chmodIndex)->not->toBeNull()
        ->and($verifyIndex)->not->toBeNull();

    // The lockdown happens after the dump command and before the engine's
    // file-exists verification — i.e. while the dump file is on the host.
    expect($chmodIndex)->toBeGreaterThan($dumpIndex)
        ->and($chmodIndex)->toBeLessThan($verifyIndex)
        ->and($timeline[$chmodIndex])->toContain('chmod 0600')
        ->and($timeline[$chmodIndex])->toContain('/tmp/staging/postgres.dump');
});
