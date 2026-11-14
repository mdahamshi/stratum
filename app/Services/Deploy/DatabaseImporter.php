<?php

namespace App\Services\Deploy;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;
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

        $importTimeout = (int) config('deploy.import_timeout_seconds', 900);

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
        $this->importDump($target, $project, $service, $engine, $database, $user, $password, $dumpSource, $dumpMount, $importTimeout);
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
        int $importTimeout = 900,
    ): void {
        $dumpBasename = basename($dumpSource);
        $dumpPath = $dumpMount.'/'.$dumpBasename;

        // Use if/else to avoid PHPStan match.alwaysTrue false positive
        if ($engine === 'postgres') {
            $requiredMajor = null;

            $headerCmd = 'head -c 11 '.ShellQuote::quote($dumpSource);
            $headerResult = $this->executor->execute($target, $headerCmd, self::READINESS_CHECK_TIMEOUT);

            if ($headerResult->successful()) {
                $header = $headerResult->stdout;
                if (strlen($header) >= 7) {
                    [$formatMajor, $formatMinor] = $this->parseDumpFormatVersion($header, $service);
                    $requiredMajor = $this->requiredPgMajor($formatMajor, $formatMinor);
                }
            }

            if ($requiredMajor !== null) {
                // Read the target's pg_restore version.
                $versionCmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' pg_restore --version');
                $versionResult = $this->executor->execute($target, $versionCmd, self::READINESS_CHECK_TIMEOUT);

                $targetMajor = 0;
                if ($versionResult->successful() && preg_match('/\\b(\\d+)\\./', $versionResult->stdout, $matches)) {
                    $targetMajor = (int) $matches[1];
                }

                if ($targetMajor > 0 && $targetMajor < $requiredMajor) {
                    $this->importViaClientContainer($target, $project, ['service' => $service, 'dump_source' => $dumpSource], $database, $user, $password, $requiredMajor, $importTimeout);

                    return;
                }
            }

            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' pg_restore -U '.ShellQuote::quote($user).' -d '.ShellQuote::quote($database).' --no-owner --no-privileges '.ShellQuote::quote($dumpPath));
        } elseif (in_array($engine, ['mysql', 'mariadb'], true)) {
            $inner = 'MYSQL_PWD='.ShellQuote::quote($password).' mysql -u '.ShellQuote::quote($user).' '.ShellQuote::quote($database).' < '.ShellQuote::quote($dumpPath);
            $cmd = $this->compose->build($project, 'exec -T '.ShellQuote::quote($service).' sh -c '.ShellQuote::quote($inner));
        } else {
            throw new RuntimeException("unsupported database engine: {$engine}");
        }

        $result = $this->executor->execute($target, $cmd, $importTimeout);

        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("database import failed for service {$service}: {$errorTail}");
        }
    }

    /**
     * Run pg_restore from a throwaway version-matched client container when the
     * target's pg_restore is older than the dump format requires.
     *
     * @param  array{slug: string, deploy_path: string, compose_dir: string, files: list<array{destination: string}>, env: array{destination: string}|null, volumes: list<array{key: string, destination: string}>, databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>, restore_id?: mixed}  $project
     * @param  array{service: string, dump_source: string}  $db
     */
    private function importViaClientContainer(Server $target, array $project, array $db, string $database, string $user, string $password, int $requiredMajor, int $importTimeout): void
    {
        $service = (string) $db['service'];
        $dumpSource = (string) $db['dump_source'];
        $dumpDir = dirname($dumpSource);

        // Resolve the network the db service actually joined, by inspecting
        // the running container (waitForReady has already passed).
        $psCmd = $this->compose->build($project, 'ps -q '.ShellQuote::quote($service));
        $psResult = $this->executor->execute($target, $psCmd, self::READINESS_CHECK_TIMEOUT);
        $containerId = trim($psResult->stdout);
        if ($psResult->failed() || $containerId === '') {
            throw new RuntimeException("cannot reach service {$service} from a client container: its network could not be resolved");
        }

        $inspectCmd = 'docker inspect --format '.ShellQuote::quote('{{range $k,$v := .NetworkSettings.Networks}}{{$k}}{{"\n"}}{{end}}').' '.ShellQuote::quote($containerId);
        $inspectResult = $this->executor->execute($target, $inspectCmd, self::READINESS_CHECK_TIMEOUT);
        $lines = explode("\n", $inspectResult->stdout);
        $network = '';
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $network = $trimmed;
                break;
            }
        }
        if ($inspectResult->failed() || $network === '') {
            throw new RuntimeException("cannot reach service {$service} from a client container: its network could not be resolved");
        }

        $restoreId = $this->resolveRestoreId($project);
        $containerName = $restoreId !== null
            ? 'stratum-import-'.$restoreId.'-'.$service
            : null;

        // Best-effort pre-cleanup of a stray named client container left
        // behind by a previous (e.g. SSH-partitioned) run, so the
        // subsequent `docker run --name` does not collide. Only a named
        // container can be targeted; anonymous containers are skipped.
        $this->removeClientContainer($target, $containerName);

        $cmd = 'docker run --rm'
            .($containerName !== null ? ' --name '.ShellQuote::quote($containerName) : '')
            .' --label '.StratumOwnedContainer::MANAGED_LABEL.'=deploy'
            .' -e PGPASSWORD='.ShellQuote::quote($password)
            .' --network '.ShellQuote::quote($network)
            .' -v '.ShellQuote::quote($dumpDir).':'.ShellQuote::quote($dumpDir).':ro'
            .' postgres:'.(int) $requiredMajor
            .' pg_restore -h '.ShellQuote::quote($service)
            .' -U '.ShellQuote::quote($user)
            .' -d '.ShellQuote::quote($database)
            .' --no-owner --no-privileges '
            .ShellQuote::quote($dumpSource);

        // Execute and handle result below via shared path.
        try {
            $result = $this->executor->execute($target, $cmd, $importTimeout);
        } catch (\Throwable $e) {
            // Best-effort cleanup of the named client container on a
            // throw (typically the SSH timeout case): only a named
            // container can be targeted.
            $this->removeClientContainer($target, $containerName);

            throw $e;
        }

        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("database import failed for service {$service}: {$errorTail}");
        }

    }

    /**
     * Best-effort removal of a named client container.
     *
     * Returns immediately when $containerName is null (anonymous container,
     * which cannot be targeted). Otherwise issues `docker rm -f` via the
     * executor inside a try/catch that swallows any Throwable.
     */
    private function removeClientContainer(Server $target, ?string $containerName): void
    {
        if ($containerName === null) {
            return;
        }

        try {
            $this->executor->execute($target, 'docker rm -f '.ShellQuote::quote($containerName), self::READINESS_CHECK_TIMEOUT);
        } catch (\Throwable) {
            // Swallow: cleanup is best-effort.
        }
    }

    /**
     * Resolve the restore id used to name the throwaway client container.
     *
     * @param  array<string, mixed>  $project
     */
    private function resolveRestoreId(array $project): ?int
    {
        $restoreId = $project['restore_id'] ?? null;
        if (is_numeric($restoreId)) {
            return (int) $restoreId;
        }

        $slug = (string) ($project['slug'] ?? '');
        if (preg_match('/^stratum-\d+-(\d+)/', $slug, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Parse the PGDMP custom-format header, returning [format major, format minor].
     *
     * @return array{0: int, 1: int}
     *
     * @throws RuntimeException If the file is not a PostgreSQL custom-format dump.
     */
    private function parseDumpFormatVersion(string $header, string $service): array
    {
        if (strlen($header) < 7 || substr($header, 0, 5) !== 'PGDMP') {
            throw new RuntimeException("database import failed for service {$service}: dump is not a PostgreSQL custom-format archive (missing PGDMP header)");
        }

        return [ord($header[5]), ord($header[6])];
    }

    /**
     * Map a custom-format version to the minimum PostgreSQL major whose pg_restore
     * can read it. Returns null when no version-matched image can be determined.
     */
    private function requiredPgMajor(int $formatMajor, int $formatMinor): ?int
    {
        $key = $formatMajor.'.'.$formatMinor;

        return match ($key) {
            '1.15' => 17,
            default => null,
        };
    }
}
