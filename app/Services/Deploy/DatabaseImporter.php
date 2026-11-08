<?php

namespace App\Services\Deploy;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Support\ShellQuote;
use RuntimeException;

/**
 * Imports database dumps into freshly started database services.
 *
 * For each database in the project (in order):
 * 1. Validate identifiers
 * 2. Start the service via docker compose up -d
 * 3. Poll for readiness (pg_isready / mysqladmin ping)
 * 4. Empty-target guard: refuse import if target already has tables
 * 5. Import the dump (pg_restore / mysql)
 */
final class DatabaseImporter
{
    private const READINESS_CHECK_TIMEOUT = 60; // seconds per exec call

    public function __construct(
        private readonly ServerExecutor $executor,
        private readonly ComposeCommandBuilder $compose,
    ) {}

    /**
     * Import all databases for a project.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>,
     * }  $project  One element of DeploymentPlanner::build()['projects']
     *
     * @throws RuntimeException If validation fails, readiness times out, target is non-empty, or import fails.
     */
    public function import(Server $target, array $project): void
    {
        /** @var list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}> $databases */
        $databases = $project['databases'];

        foreach ($databases as $db) {
            $this->importSingle($target, $project, $db);
        }
    }

    /**
     * Import a single database.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>,
     * }  $project
     * @param  array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}  $db
     */
    private function importSingle(Server $target, array $project, array $db): void
    {
        $service = $db['service'];
        $engine = $db['engine'];
        $database = $db['database'];
        $user = $db['user'];
        $password = $db['password'];
        $dumpSource = $db['dump_source'];
        $dumpMount = $db['dump_mount'];

        // 1. Validate identifiers
        $this->validateIdentifier($database, $service);
        $this->validateIdentifier($user, $service);

        // 2. Start the service
        $this->startService($target, $project, $service);

        // 3. Wait for readiness
        $this->waitForReady($target, $project, $db);

        // 4. Empty-target guard
        $this->assertTargetEmpty($target, $project, $service, $engine, $database, $user, $password);

        // 5. Import the dump
        $this->importDump($target, $project, $service, $engine, $database, $user, $password, $dumpSource, $dumpMount);
    }

    /**
     * Validate database/user identifier contains only alphanumeric and underscore.
     */
    private function validateIdentifier(string $identifier, string $context): void
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $identifier)) {
            throw new RuntimeException("invalid database identifier for service {$context}");
        }
    }

    /**
     * Start the database service via docker compose up -d.
     *
     * @param  array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>}  $project
     */
    private function startService(Server $target, array $project, string $service): void
    {
        $upTimeout = config('deploy.up_timeout_seconds', 900);
        $cmd = $this->compose->build($project, 'up -d '.ShellQuote::quote($service));
        $result = $this->executor->execute($target, $cmd, $upTimeout);

        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("docker compose up -d {$service} failed: {$errorTail}");
        }
    }

    /**
     * Poll until the database service is ready or timeout expires.
     *
     * Extracted as a reusable public method so callers (e.g. StackDatabaseBooter)
     * can wait for a restored database service without re-implementing the
     * pg_isready/mysqladmin ping loop. The timeout may be passed explicitly;
     * when omitted it falls back to `deploy.db_ready_timeout_seconds`.
     *
     * @param  array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>}  $project
     * @param  array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}  $database
     */
    public function waitForReady(Server $target, array $project, array $database, ?int $timeoutSeconds = null): void
    {
        $service = (string) $database['service'];
        $engine = (string) $database['engine'];
        $user = (string) $database['user'];
        $dbName = (string) $database['database'];
        $password = (string) $database['password'];

        $timeout = $timeoutSeconds !== null ? (int) $timeoutSeconds : (int) config('deploy.db_ready_timeout_seconds', 120);
        $intervalMs = (int) config('deploy.db_poll_interval_ms', 2000);
        $start = time();

        while (true) {
            $ready = $this->checkReady($target, $project, $database);

            if ($ready) {
                return;
            }

            $elapsed = time() - $start;
            if ($elapsed >= $timeout) {
                throw new RuntimeException("database service {$service} did not become ready within {$timeout}s");
            }

            usleep($intervalMs * 1000);
        }
    }

    /**
     * Check if the database service is ready.
     *
     * @param  array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}>}  $project
     * @param  array{service: string, engine: string, database: string, user: string, password: string, dump_source: string, dump_mount: string}  $database
     * @return bool True if ready, false otherwise.
     */
    private function checkReady(Server $target, array $project, array $database): bool
    {
        $service = (string) $database['service'];
        $engine = (string) $database['engine'];
        $user = (string) $database['user'];
        $dbName = (string) $database['database'];
        $password = (string) $database['password'];

        // Use if/else to avoid PHPStan match.alwaysTrue false positive
        if ($engine === 'postgres') {
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' pg_isready -U '.ShellQuote::quote($user).' -d '.ShellQuote::quote($dbName));
        } elseif (in_array($engine, ['mysql', 'mariadb'], true)) {
            $inner = 'MYSQL_PWD='.ShellQuote::quote($password).' mysqladmin ping -u '.ShellQuote::quote($user).' --silent';
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' sh -c '.ShellQuote::quote($inner));
        } else {
            throw new RuntimeException("unsupported database engine: {$engine}");
        }

        $result = $this->executor->execute($target, $cmd, self::READINESS_CHECK_TIMEOUT);

        return $result->successful();
    }

    /**
     * Assert the target database is empty (no user tables).
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project
     *
     * @throws RuntimeException If the database already contains tables.
     */
    private function assertTargetEmpty(
        Server $target,
        array $project,
        string $service,
        string $engine,
        string $database,
        string $user,
        string $password,
    ): void {
        $sql = match ($engine) {
            'postgres' => "select count(*) from information_schema.tables where table_schema not in ('pg_catalog','information_schema')",
            'mysql', 'mariadb' => "select count(*) from information_schema.tables where table_schema = '".$database."'",
            default => throw new RuntimeException("unsupported database engine: {$engine}"),
        };

        // Use if/else to avoid PHPStan match.alwaysTrue false positive
        if ($engine === 'postgres') {
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' psql -U '.ShellQuote::quote($user).' -d '.ShellQuote::quote($database).' -tAc '.ShellQuote::quote($sql));
        } elseif (in_array($engine, ['mysql', 'mariadb'], true)) {
            $inner = 'MYSQL_PWD='.ShellQuote::quote($password).' mysql -u '.ShellQuote::quote($user).' -N -B -e '.ShellQuote::quote($sql);
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' sh -c '.ShellQuote::quote($inner));
        } else {
            throw new RuntimeException("unsupported database engine: {$engine}");
        }

        $result = $this->executor->execute($target, $cmd, self::READINESS_CHECK_TIMEOUT);

        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("empty-target guard check failed for service {$service}: {$errorTail}");
        }

        $count = (int) trim($result->stdout);
        if ($count > 0) {
            throw new RuntimeException("target database {$database} already contains tables; a named-volume database retains the previous import and the dump import was refused");
        }
    }

    /**
     * Import the dump into the database.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     * }  $project
     *
     * @throws RuntimeException If import fails.
     */
    private function importDump(
        Server $target,
        array $project,
        string $service,
        string $engine,
        string $database,
        string $user,
        string $password,
        string $dumpSource,
        string $dumpMount,
    ): void {
        $dumpBasename = basename($dumpSource);
        $dumpPath = $dumpMount.'/'.$dumpBasename;

        // Use if/else to avoid PHPStan match.alwaysTrue false positive
        if ($engine === 'postgres') {
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' pg_restore -U '.ShellQuote::quote($user).' -d '.ShellQuote::quote($database).' --no-owner --no-privileges '.ShellQuote::quote($dumpPath));
        } elseif (in_array($engine, ['mysql', 'mariadb'], true)) {
            $inner = 'MYSQL_PWD='.ShellQuote::quote($password).' mysql -u '.ShellQuote::quote($user).' '.ShellQuote::quote($database).' < '.ShellQuote::quote($dumpPath);
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' sh -c '.ShellQuote::quote($inner));
        } else {
            throw new RuntimeException("unsupported database engine: {$engine}");
        }

        $result = $this->executor->execute($target, $cmd, self::READINESS_CHECK_TIMEOUT);

        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("database import failed for service {$service}: {$errorTail}");
        }
    }
}
