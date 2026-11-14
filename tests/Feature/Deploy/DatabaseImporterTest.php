<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Models\UserSshKey;
use App\Services\Backup\ResticJsonParser;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\DatabaseImporter;
use App\Services\SshConnection;
use App\Services\SshServerExecutor;
use App\Support\CommandRedactor;
use App\Support\ShellQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use phpseclib4\Exception\ConnectionClosedException;
use phpseclib4\Exception\TimeoutException as SshTimeoutException;
use phpseclib4\Net\SSH2;

uses(RefreshDatabase::class);

/**
 * Fake SSH connection that throws phpseclib exceptions on exec()
 * to exercise the real redaction seam in SshConnection::exec().
 */
if (! class_exists(FakeSshConnection::class)) {
    class FakeSshConnection extends SshConnection
    {
        public function __construct(
            private readonly ?SshTimeoutException $timeoutException = null,
            private readonly ?ConnectionClosedException $closedException = null,
            private readonly array $throwCommands = [],
        ) {
            parent::__construct();
        }

        public function connect(string $host, int $port): mixed
        {
            $ssh = Mockery::mock(SSH2::class);
            $ssh->shouldReceive('login')->andReturnTrue();
            $ssh->shouldReceive('getServerPublicHostKey')->andReturn('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBNqOfqR5C3h9E3NvV4YVf5J1aK9Rr0o2qTk1WZ3YzA');
            $ssh->shouldReceive('setTimeout')->withAnyArgs()->andReturnNull();
            $ssh->shouldReceive('getStdError')->andReturn('');
            $ssh->shouldReceive('getExitStatus')->andReturn(0);
            $ssh->shouldReceive('isTimeout')->andReturnFalse();

            // Set up exec() to throw for specific commands, succeed for others
            foreach ($this->throwCommands as $commandSubstring) {
                if ($this->timeoutException !== null) {
                    $ssh->shouldReceive('exec')
                        ->withArgs(fn (string $cmd) => str_contains($cmd, $commandSubstring))
                        ->andThrow($this->timeoutException);
                } elseif ($this->closedException !== null) {
                    $ssh->shouldReceive('exec')
                        ->withArgs(fn (string $cmd) => str_contains($cmd, $commandSubstring))
                        ->andThrow($this->closedException);
                }
            }

            // Default exec() for commands that don't match
            $ssh->shouldReceive('exec')
                ->withAnyArgs()
                ->andReturn('');

            return $ssh;
        }

        public function authPublicKey(mixed $connection, string $username, string $privateKeyContent): bool
        {
            return true;
        }

        public function hostKeyFingerprint(mixed $connection): string
        {
            return 'SHA256:test';
        }
    }

} // end if class_exists

if (! class_exists(DbImporterRecordingExecutor::class)) {
    class DbImporterRecordingExecutor implements ServerExecutor
    {
        /** @var array<array{server: Server, command: string, timeout: int|null, result: CommandResult}> */
        public array $executed = [];

        /** @var array<CommandResult> */
        public array $responses = [];

        public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
        {
            $response = array_shift($this->responses) ?? new CommandResult(0, '', '');

            $this->executed[] = [
                'server' => $server,
                'command' => $command,
                'timeout' => $timeoutSeconds,
                'result' => $response,
            ];

            return $response;
        }

        public function disconnect(Server $server): void {}
    }
}

beforeEach(function (): void {
    $this->executor = Mockery::mock(ServerExecutor::class);
    $this->compose = new ComposeCommandBuilder;
    $this->importer = new DatabaseImporter($this->executor, $this->compose);

    // Default: a failed header fetch makes the importer skip the version logic,
    // preserving today's exec path for the existing tests.
    $this->executor
        ->shouldReceive('execute')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class), Mockery::on(fn (string $cmd) => str_starts_with($cmd, 'head -c 11 ')), Mockery::any())
        ->andReturn(new CommandResult(1, '', ''));
});

afterEach(function (): void {
    Mockery::close();
});

/**
 * Helper to create a mock server
 */
function mockServerForImporter(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

/**
 * Build a project array matching DeploymentPlanner::build()['projects'] structure
 */
function buildImporterProject(array $overrides = []): array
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
        'databases' => [],
    ], $overrides);
}

/**
 * Push the 8-response canned version-skew queue onto a recording executor.
 * The only varying input is the inspected network name returned by `docker inspect`.
 */
function queueVersionSkewResponses(DbImporterRecordingExecutor $executor, string $inspectNetwork): void
{
    $executor->responses[] = new CommandResult(0, '', ''); // up -d
    $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
    $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
    $executor->responses[] = new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''); // header (format 1.15)
    $executor->responses[] = new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', ''); // target version
    $executor->responses[] = new CommandResult(0, 'abc123def', ''); // ps -q container id
    $executor->responses[] = new CommandResult(0, $inspectNetwork, ''); // inspect network
    $executor->responses[] = new CommandResult(0, '', ''); // client container import
}

describe('DatabaseImporter::import', function (): void {
    // (a) postgres happy path
    it('runs postgres happy path: up -d, polls not-ready then ready, empty-table guard, then pg_restore with --no-owner --no-privileges and /stratum-dumps path', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
        $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_restore -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' --no-owner --no-privileges '.ShellQuote::quote('/stratum-dumps/db.dump'));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // First readiness check: not ready
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(1, '', ''));

        // Second readiness check: ready
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard: count = 0
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '0', ''));

        // Import: pg_restore with --no-owner --no-privileges and /stratum-dumps path
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        $this->importer->import($server, $project);
    });

    // (b) mysql happy path
    it('runs mysql happy path: uses mysqladmin ping and MYSQL_PWD import', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'mysql',
                    'database' => 'mydb',
                    'user' => 'myuser',
                    'password' => 'secret',
                    'dump_source' => '/restore/dumps/db.sql',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
        $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
        $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
        $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
        $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Readiness check: mysqladmin ping
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '0', ''));

        // Import: mysql with MYSQL_PWD
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        $this->importer->import($server, $project);
    });

    // (c) non-empty target throws before pg_restore
    it('throws RuntimeException before pg_restore when target database already contains tables, naming the database and possible bind-mount cause', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Readiness check: ready
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard: count > 0
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '5', ''));

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'target database mydb already contains tables; a named-volume database retains the previous import and the dump import was refused');
    });

    // (d) zero readiness budget throws
    it('throws RuntimeException naming the service and seconds when readiness budget is exhausted', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        // Mock config to have zero timeout
        config(['deploy.db_ready_timeout_seconds' => 0]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // First readiness check: not ready (should fail immediately due to zero budget)
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(1, '', ''));

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'database service db did not become ready within 0s');
    });

    // (e) failing import throws RuntimeException with scrubbed tail
    it('throws RuntimeException with scrubbed error tail when pg_restore fails', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
        $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_restore -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' --no-owner --no-privileges '.ShellQuote::quote('/stratum-dumps/db.dump'));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Readiness check: ready
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard: count = 0
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '0', ''));

        // Import: pg_restore fails with password in stderr
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
            ->andReturn(new CommandResult(1, '', 'pg_restore: error: could not read from input file: -e POSTGRES_PASSWORD=supersecret'));

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(
                function (RuntimeException $e): void {
                    expect($e->getMessage())->toContain('database import failed for service db');
                    expect($e->getMessage())->not->toContain('supersecret');
                    expect($e->getMessage())->toContain('***');
                },
                'database import failed for service db'
            );
    });

    // (f) no thrown exception message contains the password
    it('never includes the password in any thrown exception message', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'mydb',
                    'user' => 'myuser',
                    'password' => 'supersecretpassword123',
                    'dump_source' => '/restore/dumps/db.dump',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_isready -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb'));
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' psql -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' -tAc '.ShellQuote::quote("select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')"));
        $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' pg_restore -U '.ShellQuote::quote('myuser').' -d '.ShellQuote::quote('mydb').' --no-owner --no-privileges '.ShellQuote::quote('/stratum-dumps/db.dump'));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Readiness check: ready
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard: count = 0
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '0', ''));

        // Import: pg_restore fails with password in stderr (using PGPASSWORD= which CommandRedactor masks)
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
            ->andReturn(new CommandResult(1, '', 'pg_restore: error: could not read from input file: PGPASSWORD=supersecretpassword123'));

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(
                function (RuntimeException $e): void {
                    expect($e->getMessage())->toContain('database import failed for service db');
                    expect($e->getMessage())->not->toContain('supersecretpassword123');
                    expect($e->getMessage())->toContain('***');
                },
                'database import failed for service db'
            );
    });

    // (g) database name with a quote throws invalid-identifier exception
    it('throws invalid-identifier exception when database name contains a quote', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => "my'db",
                    'user' => 'myuser',
                    'password' => 'secret',
                    'dump_source' => '/restore/dumps/db.dump',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
        ]);

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'invalid database identifier for service db');
    });

    // Additional: user name with invalid character throws
    it('throws invalid-identifier exception when user name contains invalid character', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'postgres',
                    'database' => 'mydb',
                    'user' => 'my-user', // hyphen is invalid
                    'password' => 'secret',
                    'dump_source' => '/restore/dumps/db.dump',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
        ]);

        expect(fn () => $this->importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'invalid database identifier for service db');
    });

    // mariadb uses same code path as mysql
    it('runs mariadb happy path using mysqladmin ping and MYSQL_PWD import', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'databases' => [
                [
                    'service' => 'db',
                    'engine' => 'mariadb',
                    'database' => 'mydb',
                    'user' => 'myuser',
                    'password' => 'secret',
                    'dump_source' => '/restore/dumps/db.sql',
                    'dump_mount' => '/stratum-dumps',
                ],
            ],
        ]);

        // Generate expected commands using the actual builder
        $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
        $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
        $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
        $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
        $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
        $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
        $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
        $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

        // up -d db
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Readiness check
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $readyCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        // Empty-target guard
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '0', ''));

        // Import
        $this->executor
            ->shouldReceive('execute')
            ->once()
            ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
            ->andReturn(new CommandResult(0, '', ''));

        $this->importer->import($server, $project);
    });

    // Builder command structure assertions
    describe('ComposeCommandBuilder::build', function (): void {
        it('mounts /var/run/docker.sock and deploy path at same absolute paths, runs with -w compose_dir, includes every compose file plus override and --env-file', function (): void {
            $project = buildImporterProject([
                'files' => [
                    ['destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'],
                    ['destination' => '/mnt/deploy/stratum-1-test-project/compose/docker-compose.override.yml'],
                ],
                'env' => ['destination' => '/mnt/deploy/stratum-1-test-project/compose/.env'],
                'volumes' => [['key' => 'data', 'destination' => '/mnt/deploy/stratum-1-test-project/volumes/data']],
                'databases' => [['service' => 'db', 'dump_source' => '/restore/dumps/db.sql', 'dump_mount' => '/stratum-dumps']],
            ]);

            $cmd = $this->compose->build($project, 'up -d db');

            // Verify docker run structure
            expect($cmd)->toContain('docker run --rm')
                ->and($cmd)->not->toContain('--label com.stratum.managed');
            expect($cmd)->toContain('-v /var/run/docker.sock:/var/run/docker.sock');
            expect($cmd)->toContain("-v '/mnt/deploy/stratum-1-test-project':'/mnt/deploy/stratum-1-test-project'");
            expect($cmd)->toContain("-w '/mnt/deploy/stratum-1-test-project/compose'");
            expect($cmd)->toContain("'docker:cli'"); // default image
            expect($cmd)->toContain('docker compose');
            expect($cmd)->toContain("--project-directory '/mnt/deploy/stratum-1-test-project/compose'");
            expect($cmd)->toContain("-p 'stratum-1-test-project'");

            // Compose files in order
            expect($cmd)->toContain("-f '/mnt/deploy/stratum-1-test-project/compose/docker-compose.yml'");
            expect($cmd)->toContain("-f '/mnt/deploy/stratum-1-test-project/compose/docker-compose.override.yml'");

            // Override file (because volumes or databases exist)
            expect($cmd)->toContain("-f '/mnt/deploy/stratum-1-test-project/docker-compose.override.yml'");

            // Env file
            expect($cmd)->toContain("--env-file '/mnt/deploy/stratum-1-test-project/compose/.env'");

            // The actual command
            expect($cmd)->toContain('up -d db');
        });

        it('does not include override file when project has neither volumes nor databases', function (): void {
            $project = buildImporterProject([
                'volumes' => [],
                'databases' => [],
            ]);

            $cmd = $this->compose->build($project, 'up -d web');

            expect($cmd)->not->toContain('docker-compose.override.yml');
        });

        it('does not include --env-file when env is null', function (): void {
            $project = buildImporterProject([
                'env' => null,
            ]);

            $cmd = $this->compose->build($project, 'up -d web');

            expect($cmd)->not->toContain('--env-file');
        });

        it('uses detached mode with --name when detached=true', function (): void {
            $project = buildImporterProject([]);
            $cmd = $this->compose->build($project, 'up -d db', true, 'my-container');

            expect($cmd)->toContain('docker run -d --name \'my-container\'');
            expect($cmd)->not->toContain('--rm');
        });

        it('throws RuntimeException when detached=true but containerName is empty', function (): void {
            $project = buildImporterProject([]);

            expect(fn () => $this->compose->build($project, 'up -d db', true, ''))
                ->toThrow(RuntimeException::class, 'containerName is required when detached mode is enabled');
        });
    });

    // MySQL/MariaDB quoting assertions with password containing space
    describe('MySQL/MariaDB command quoting', function (): void {
        it('mysql readiness command contains sh -c with ShellQuote-wrapped inner payload including MYSQL_PWD', function (): void {
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mysql',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'secret with space',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $expectedReadyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
            $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
            $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
            $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
            $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
            $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

            // up -d db
            $this->executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $upCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            // Readiness check
            $this->executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $expectedReadyCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            // Empty-target guard
            $this->executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $emptyGuardCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '0', ''));

            // Import
            $this->executor
                ->shouldReceive('execute')
                ->once()
                ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            $this->importer->import($server = mockServerForImporter(), $project);
        });

        it('mysql empty-target guard command contains sh -c with ShellQuote-wrapped inner payload including MYSQL_PWD', function (): void {
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mysql',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'secret with space',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
            $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
            $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
            $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
            $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
            $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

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
                ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            $this->importer->import($server = mockServerForImporter(), $project);
        });

        it('mysql import command contains sh -c with ShellQuote-wrapped inner payload including MYSQL_PWD', function (): void {
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mysql',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'secret with space',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
            $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
            $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
            $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
            $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
            $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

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
                ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            $this->importer->import($server = mockServerForImporter(), $project);
        });

        it('mariadb readiness/guard/import commands use same quoting pattern', function (): void {
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mariadb',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'secret with space',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
            $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
            $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
            $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
            $importInner = 'MYSQL_PWD='.ShellQuote::quote('secret with space').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
            $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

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
                ->with(Mockery::type(Server::class), $importCmd, Mockery::any())
                ->andReturn(new CommandResult(0, '', ''));

            $this->importer->import($server = mockServerForImporter(), $project);
        });
    });

    describe('Credential redaction on SSH failures — real seam via SshConnection', function (): void {
        it('redacts MYSQL_PWD in TimeoutException from phpseclib exec timeout on mysql readiness command', function (): void {
            $server = mockServerForImporter();
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mysql',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'fakepassword123',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            // Build the readiness command that contains MYSQL_PWD
            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('fakepassword123').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));

            // Use a real SshServerExecutor with a fake SSH connection that throws
            // a phpseclib SshTimeoutException from exec() ONLY for the readiness command.
            // This exercises the real redaction seam in SshConnection::exec() — the raw command goes in,
            // the redacted command comes out in the exception message.
            $fakeSsh = new FakeSshConnection(
                timeoutException: new SshTimeoutException('timed out'),
                throwCommands: ['mysqladmin ping'],
            );
            $executor = new SshServerExecutor($fakeSsh);

            // Configure the server with minimal SSH credentials (not used by fake)
            $server->hostname = '127.0.0.1';
            $server->ssh_port = 22;
            $server->ssh_user = 'testuser';
            // Create a test SSH key for the server
            $sshKey = UserSshKey::factory()->create(['user_id' => $server->user_id]);
            $server->ssh_key_id = $sshKey->id;

            // up -d db succeeds
            $executor->execute($server, $upCmd);

            // Readiness check throws TimeoutException from the real seam
            try {
                $executor->execute($server, $readyCmd);
                $this->fail('expected TimeoutException from execute()');
            } catch (TimeoutException $e) {
                $message = $e->getMessage();
                // Exception message should not contain the password
                expect($message)->not->toContain('fakepassword123');
                // Exception message should contain the mask
                expect($message)->toContain('***');
                // The raw command should be embedded (with redaction)
                expect($message)->toContain('SSH command timed out:');
                expect($message)->toContain('MYSQL_PWD=***');
                // tailErrorOutput should also not contain the password
                $tailed = ResticJsonParser::tailErrorOutput($message);
                expect($tailed)->not->toContain('fakepassword123');
                expect($tailed)->toContain('***');
            }
        });

        it('redacts MYSQL_PWD in ConnectionException from phpseclib connection closed on mysql import command', function (): void {
            $server = mockServerForImporter();
            $project = buildImporterProject([
                'databases' => [
                    [
                        'service' => 'db',
                        'engine' => 'mysql',
                        'database' => 'mydb',
                        'user' => 'myuser',
                        'password' => 'anotherfake456',
                        'dump_source' => '/restore/dumps/db.sql',
                        'dump_mount' => '/stratum-dumps',
                    ],
                ],
            ]);

            // Build all commands up to import
            $upCmd = $this->compose->build($project, 'up -d '.ShellQuote::quote('db'));
            $readyInner = 'MYSQL_PWD='.ShellQuote::quote('anotherfake456').' mysqladmin ping -u '.ShellQuote::quote('myuser').' --silent';
            $readyCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($readyInner));
            $guardSql = "select count(*) from information_schema.tables where table_schema = 'mydb'";
            $emptyGuardInner = 'MYSQL_PWD='.ShellQuote::quote('anotherfake456').' mysql -u '.ShellQuote::quote('myuser').' -N -B -e '.ShellQuote::quote($guardSql);
            $emptyGuardCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($emptyGuardInner));
            $importInner = 'MYSQL_PWD='.ShellQuote::quote('anotherfake456').' mysql -u '.ShellQuote::quote('myuser').' '.ShellQuote::quote('mydb').' < '.ShellQuote::quote('/stratum-dumps/db.sql');
            $importCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote('db').' sh -c '.ShellQuote::quote($importInner));

            // Use a real SshServerExecutor with a fake SSH connection that throws
            // a phpseclib ConnectionClosedException from exec() ONLY for the import command.
            // This exercises the real redaction seam in SshConnection::exec().
            $fakeSsh = new FakeSshConnection(
                closedException: new ConnectionClosedException('closed'),
                throwCommands: ['/stratum-dumps/db.sql'],
            );
            $executor = new SshServerExecutor($fakeSsh);

            // Configure the server with minimal SSH credentials (not used by fake)
            $server->hostname = '127.0.0.1';
            $server->ssh_port = 22;
            $server->ssh_user = 'testuser';
            // Create a test SSH key for the server
            $sshKey = UserSshKey::factory()->create(['user_id' => $server->user_id]);
            $server->ssh_key_id = $sshKey->id;

            // up -d db succeeds
            $executor->execute($server, $upCmd);

            // Readiness check succeeds
            $executor->execute($server, $readyCmd);

            // Empty-target guard succeeds
            $executor->execute($server, $emptyGuardCmd);

            // Import throws ConnectionException from the real seam
            try {
                $executor->execute($server, $importCmd);
                $this->fail('expected ConnectionException from execute()');
            } catch (ConnectionException $e) {
                $message = $e->getMessage();
                // Exception message should not contain the password
                expect($message)->not->toContain('anotherfake456');
                // Exception message should contain the mask
                expect($message)->toContain('***');
                // The raw command should be embedded (with redaction)
                expect($message)->toContain('SSH connection closed during command:');
                expect($message)->toContain('MYSQL_PWD=***');
                // tailErrorOutput should also not contain the password
                $tailed = ResticJsonParser::tailErrorOutput($message);
                expect($tailed)->not->toContain('anotherfake456');
                expect($tailed)->toContain('***');
            }
        });
    });
});

describe('DatabaseImporter version-skew (pg_restore client container)', function (): void {
    it('routes a version-skewed dump through a version-matched client container', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        queueVersionSkewResponses($executor, 'stratum-1-test-project_default');

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        // The header fetch must read the dump_source (target-host path), not dump_path.
        $headerFetchCommands = array_values(array_filter($commands, fn (string $c) => str_contains($c, "head -c 11 '/restore/dumps/db.dump'")));
        expect($headerFetchCommands)->not->toBeEmpty();

        $hasClientContainer = false;
        $clientContainerCmd = null;
        foreach ($commands as $cmd) {
            if (str_contains($cmd, 'docker run') && str_contains($cmd, '--network') && str_contains($cmd, 'postgres:17') && str_contains($cmd, 'pg_restore -h')) {
                $hasClientContainer = true;
                $clientContainerCmd = $cmd;
            }
        }
        expect($hasClientContainer)->toBeTrue();
        expect($clientContainerCmd)->toContain("--network 'stratum-1-test-project_default'");

        $importExecCalls = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'compose') && str_contains($c, 'exec') && str_contains($c, 'pg_restore') && str_contains($c, '-U ')));
        expect($importExecCalls)->toBeEmpty();
    });

    it('routes a version-skewed dump through a client container on the inspected network', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        queueVersionSkewResponses($executor, 'custom-net');

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        $clientContainerCmd = null;
        foreach ($commands as $cmd) {
            if (str_contains($cmd, 'docker run') && str_contains($cmd, '--network') && str_contains($cmd, 'postgres:17') && str_contains($cmd, 'pg_restore -h')) {
                $clientContainerCmd = $cmd;
            }
        }
        expect($clientContainerCmd)->not->toBeNull();
        expect($clientContainerCmd)->toContain("--network 'custom-net'");
    });

    it('resolves the first network when a db service joins several', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        queueVersionSkewResponses($executor, 'custom-net'.chr(10).'stratum-1-test-project_default');

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        $clientContainerCmd = null;
        foreach ($commands as $cmd) {
            if (str_contains($cmd, 'docker run') && str_contains($cmd, '--network') && str_contains($cmd, 'postgres:17') && str_contains($cmd, 'pg_restore -h')) {
                $clientContainerCmd = $cmd;
            }
        }
        expect($clientContainerCmd)->not->toBeNull();
        expect($clientContainerCmd)->toContain("--network 'custom-net'");
    });

    it('supplies the database password to the version-skew client container', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        $executor->responses[] = new CommandResult(0, '', ''); // up -d
        $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
        $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
        $executor->responses[] = new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''); // header (format 1.15)
        $executor->responses[] = new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', ''); // target version
        $executor->responses[] = new CommandResult(0, 'abc123def', ''); // ps -q container id
        $executor->responses[] = new CommandResult(0, 'custom-net', ''); // inspect network
        $executor->responses[] = new CommandResult(0, '', ''); // client container import

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        $clientContainerCmd = null;
        foreach ($commands as $cmd) {
            if (str_contains($cmd, 'docker run') && str_contains($cmd, '--network') && str_contains($cmd, 'postgres:17') && str_contains($cmd, 'pg_restore -h')) {
                $clientContainerCmd = $cmd;
            }
        }
        expect($clientContainerCmd)->not->toBeNull();
        expect($clientContainerCmd)->toContain("-e PGPASSWORD='secret'");
    });

    it('keeps the exec path when the target pg_restore matches the dump format', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        $executor->responses[] = new CommandResult(0, '', ''); // up -d
        $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
        $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
        $executor->responses[] = new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''); // header (format 1.15)
        $executor->responses[] = new CommandResult(0, 'pg_restore (PostgreSQL) 17.4', ''); // target version (matches)
        $executor->responses[] = new CommandResult(0, '', ''); // exec import

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        $hasClientContainer = false;
        foreach ($commands as $cmd) {
            if (str_contains($cmd, 'docker run') && str_contains($cmd, 'postgres:17') && str_contains($cmd, 'pg_restore -h')) {
                $hasClientContainer = true;
            }
        }
        expect($hasClientContainer)->toBeFalse();

        $importExecCalls = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'compose') && str_contains($c, 'exec') && str_contains($c, 'pg_restore') && str_contains($c, '-U ')));
        expect($importExecCalls)->not->toBeEmpty();
    });

    it('throws a truthful error for a non-custom-format dump', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        $executor->responses[] = new CommandResult(0, '', ''); // up -d
        $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
        $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
        $executor->responses[] = new CommandResult(0, 'not a custom dump file', ''); // header (non-custom)

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);

        expect(fn () => $importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'not a PostgreSQL custom-format archive');

        $commands = array_column($executor->executed, 'command');
        $importCalls = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'pg_restore') && (str_contains($c, '-U ') || str_contains($c, '-h '))));
        expect($importCalls)->toBeEmpty();
    });

    it('throws could not be resolved when ps -q returns empty', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        $executor->responses[] = new CommandResult(0, '', ''); // up -d
        $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
        $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
        $executor->responses[] = new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''); // header (format 1.15)
        $executor->responses[] = new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', ''); // target version
        $executor->responses[] = new CommandResult(0, '', ''); // ps -q empty

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);

        expect(fn () => $importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'could not be resolved');
    });

    it('throws could not be resolved when inspect returns empty', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        $executor->responses[] = new CommandResult(0, '', ''); // up -d
        $executor->responses[] = new CommandResult(0, '', ''); // readiness (ready)
        $executor->responses[] = new CommandResult(0, '0', ''); // empty-target guard
        $executor->responses[] = new CommandResult(0, 'PGDMP'.chr(1).chr(15), ''); // header (format 1.15)
        $executor->responses[] = new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', ''); // target version
        $executor->responses[] = new CommandResult(0, 'abc123def', ''); // ps -q container id
        $executor->responses[] = new CommandResult(0, '', ''); // inspect empty

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);

        expect(fn () => $importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'could not be resolved');
    });
});
describe('DatabaseImporter version-skew client container cleanup', function (): void {
    it('issues docker rm -f before rethrowing when the client container import throws', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'slug' => 'stratum-1-9-test-project',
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
        ]);

        $executor = Mockery::mock(ServerExecutor::class);
        $commands = [];

        $executor->shouldReceive('execute')->andReturnUsing(function ($srv, string $cmd, $timeout = null) use (&$commands) {
            $commands[] = $cmd;

            if (str_contains($cmd, 'docker rm -f')) {
                return new CommandResult(0, '', '');
            }
            if (str_contains($cmd, 'head -c 11 ')) {
                return new CommandResult(0, 'PGDMP'.chr(1).chr(15), '');
            }
            if (str_contains($cmd, 'pg_restore --version')) {
                return new CommandResult(0, 'pg_restore (PostgreSQL) 15.4', '');
            }
            if (str_contains($cmd, 'ps -q ')) {
                return new CommandResult(0, 'abc123def', '');
            }
            if (str_contains($cmd, 'docker inspect ')) {
                return new CommandResult(0, 'stratum-1-test-project_default', '');
            }
            if (str_contains($cmd, 'docker run') && str_contains($cmd, 'postgres:17')) {
                throw new RuntimeException('ssh timeout');
            }

            return new CommandResult(0, '', '');
        });

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);

        expect(fn () => $importer->import($server, $project))
            ->toThrow(RuntimeException::class, 'ssh timeout');

        $rmCalls = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'docker rm -f')));
        expect($rmCalls)->not->toBeEmpty();
        // Pre-run + throw-path: two rm -f calls now.
        expect(count($rmCalls))->toBe(2);

        $runCmd = null;
        $rmCmd = null;
        foreach ($commands as $c) {
            if ($runCmd === null && str_contains($c, 'docker run') && str_contains($c, 'postgres:17')) {
                $runCmd = $c;
            }
        }
        // Last rm -f is the throw-path cleanup (after the run).
        $rmCallsAll = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'docker rm -f')));
        $rmCmd = end($rmCallsAll) ?: null;
        expect($runCmd)->toContain("--name 'stratum-import-9-db'");
        expect($rmCmd)->toContain("docker rm -f 'stratum-import-9-db'");

        $runIndex = null;
        $firstRmIndex = null;
        $lastRmIndex = null;
        foreach ($commands as $i => $c) {
            if ($runIndex === null && str_contains($c, 'docker run') && str_contains($c, 'postgres:17')) {
                $runIndex = $i;
            }
            if (str_contains($c, 'docker rm -f')) {
                if ($firstRmIndex === null) {
                    $firstRmIndex = $i;
                }
                $lastRmIndex = $i;
            }
        }
        // One rm before the run (pre-clean) and one after (throw-path).
        expect($firstRmIndex)->toBeLessThan($runIndex);
        expect($lastRmIndex)->toBeGreaterThan($runIndex);
    });
});

describe('DatabaseImporter version-skew client container pre-clean (success path)', function (): void {
    it('issues exactly one docker rm -f before the docker run on the success path', function (): void {
        $server = mockServerForImporter();
        $project = buildImporterProject([
            'slug' => 'stratum-1-9-test-project',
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        queueVersionSkewResponses($executor, 'stratum-1-test-project_default');

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $commands = array_column($executor->executed, 'command');

        $rmCalls = array_values(array_filter($commands, fn (string $c) => str_contains($c, 'docker rm -f')));
        expect($rmCalls)->toHaveCount(1);

        $runIndex = null;
        $rmIndex = null;
        foreach ($commands as $i => $c) {
            if ($runIndex === null && str_contains($c, 'docker run') && str_contains($c, 'postgres:17')) {
                $runIndex = $i;
            }
            if ($rmIndex === null && str_contains($c, 'docker rm -f')) {
                $rmIndex = $i;
            }
        }
        expect($rmIndex)->toBeLessThan($runIndex);
    });
});

describe('DatabaseImporter import timeout', function (): void {
    it('records the configured import timeout on the docker-run client container call', function (): void {
        config(['deploy.import_timeout_seconds' => 4242]);

        $server = mockServerForImporter();
        $project = buildImporterProject([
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
        ]);

        $executor = new DbImporterRecordingExecutor;
        queueVersionSkewResponses($executor, 'stratum-1-test-project_default');

        $importer = new DatabaseImporter($executor, new ComposeCommandBuilder);
        $importer->import($server, $project);

        $importCall = null;
        foreach ($executor->executed as $entry) {
            if (str_contains($entry['command'], 'docker run') && str_contains($entry['command'], 'postgres:17')) {
                $importCall = $entry;
                break;
            }
        }

        expect($importCall)->not->toBeNull();
        expect($importCall['timeout'])->toBe(4242);
    });
});
