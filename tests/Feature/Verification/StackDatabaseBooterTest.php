<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestFailureClass;
use App\Exceptions\RestoreTestStageException;
use App\Models\Server;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Verification\StackDatabaseBooter;
use App\Support\ShellQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->executor = Mockery::mock(ServerExecutor::class);
    $this->compose = new ComposeCommandBuilder;
    $this->booter = new StackDatabaseBooter($this->executor, $this->compose);
});

afterEach(function (): void {
    Mockery::close();
});

function mockServerForBooter(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

function buildBooterProject(array $overrides = []): array
{
    return array_merge([
        'project' => 'test-project',
        'working_dir' => '/srv/app',
        'slug' => 'stratum-1-test-project',
        'deploy_path' => '/mnt/deploy/stratum-1-test-project',
        'compose_dir' => '/mnt/deploy/stratum-1-test-project/compose',
        'files' => [
            ['destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
        ],
        'env' => [
            'destination' => '/mnt/deploy/stratum-1-test-project/compose/.env',
        ],
        'volumes' => [],
        'databases' => [
            [
                'service' => 'db',
                'engine' => 'postgres',
                'database' => 'mydb',
                'user' => 'myuser',
                'password' => 'secret',
                'dump_source' => '/restore/dumps/db.dump',
                'dump_mount' => '/stratum-dumps',
            ],
        ],
    ], $overrides);
}

it('volume path starts the DB service and waits for readiness', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
    $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->booter->boot($server, $project, ['db' => true]);
});

it('throws DbBoot on timeout when readiness never succeeds', function (): void {
    config(['restore.stack_db_timeout_seconds' => 0]);

    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
    $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
        ->andReturn(new CommandResult(1, '', ''));

    try {
        $this->booter->boot($server, $project, ['db' => true]);
        $this->fail('expected RestoreTestStageException');
    } catch (RestoreTestStageException $e) {
        expect($e->failureClass)->toBe(RestoreTestFailureClass::DbBoot);
    }
});

it('throws DbBoot when starting the DB service fails', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(1, '', 'boom'));

    try {
        $this->booter->boot($server, $project, ['db' => true]);
        $this->fail('expected RestoreTestStageException');
    } catch (RestoreTestStageException $e) {
        expect($e->failureClass)->toBe(RestoreTestFailureClass::DbBoot);
    }
});

it('issues down -v --remove-orphans when a volume-restored boot fails', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
    $downCmd = $this->compose->build($project, 'down -v --remove-orphans');

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(1, '', 'boom'));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $downCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    try {
        $this->booter->boot($server, $project, ['db' => true]);
        $this->fail('expected RestoreTestStageException');
    } catch (RestoreTestStageException $e) {
        expect($e->failureClass)->toBe(RestoreTestFailureClass::DbBoot);
    }
});

it('fallback calls the importer once when volumeRestored is false', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
    $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
    $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
    $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_restore -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' --no-owner --no-privileges '.ShellQuote::quote('/stratum-dumps/db.dump'));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '0', ''));

    $headCmd = 'head -c 11 '.ShellQuote::quote('/restore/dumps/db.dump');

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $headCmd, Mockery::any())
        ->andReturn(new CommandResult(1, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->booter->boot($server, $project, ['db' => false]);
});

it('throws DbBoot when no restored volume and no dump source', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject([
        'databases' => [
            [
                'service' => 'db',
                'engine' => 'postgres',
                'database' => 'mydb',
                'user' => 'myuser',
                'password' => 'secret',
                'dump_source' => '',
                'dump_mount' => '/stratum-dumps',
            ],
        ],
    ]);

    $downCmd = $this->compose->build($project, 'down -v --remove-orphans');

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $downCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    try {
        $this->booter->boot($server, $project, ['db' => false]);
        $this->fail('expected RestoreTestStageException');
    } catch (RestoreTestStageException $e) {
        expect($e->failureClass)->toBe(RestoreTestFailureClass::DbBoot);
        expect($e->getMessage())->toContain('no restored volume and no dump source');
        expect($e->getMessage())->toContain('db');
    }
});

it('surfaces the version-skew throw through the booter when dump major mismatches client major', function (): void {
    $server = mockServerForBooter();
    $project = buildBooterProject();

    $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
    $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
    $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
    $headCmd = 'head -c 11 '.ShellQuote::quote('/restore/dumps/db.dump');
    $versionCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_restore --version');
    $downCmd = $this->compose->build($project, 'down -v --remove-orphans');

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '0', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $headCmd, Mockery::any())
        ->andReturn(new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $versionCmd, Mockery::any())
        ->andReturn(new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', ''));

    $this->executor
        ->shouldReceive('execute')
        ->once()
        ->with(Mockery::type(Server::class), $downCmd, Mockery::any())
        ->andReturn(new CommandResult(0, '', ''));

    try {
        $this->booter->boot($server, $project, ['db' => false]);
        $this->fail('expected RestoreTestStageException');
    } catch (RestoreTestStageException $e) {
        expect($e->failureClass)->toBe(RestoreTestFailureClass::DbBoot);
        expect($e->getMessage())->toContain('re-dump the source database with a version-matched client');
    }
});
