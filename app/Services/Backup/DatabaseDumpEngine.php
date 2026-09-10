<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use Illuminate\Support\Facades\Config;

/**
 * Runs database dumps via sidecar containers before the volume snapshot.
 *
 * Uses detached docker containers (docker run -d) with polling to avoid
 * the 30s SSH read timeout. Credentials passed via -e env vars only.
 */
class DatabaseDumpEngine
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Run dumps for all detected databases.
     *
     * @param  list<array{container_name: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}>  $databases
     * @return list<array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string}>
     */
    public function runDumps(
        Server $server,
        int $backupId,
        string $stagingDir,
        array $databases,
    ): array {
        /** @var list<array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string}> $results */
        $results = [];

        foreach ($databases as $db) {
            $credentials = DatabaseContainerDetector::deriveCredentials($db);

            if ($credentials === null) {
                $results[] = [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'skipped',
                    'reason' => 'No derivable credentials or container on non-default network',
                ];

                continue;
            }

            $result = $this->runSingleDump($server, $backupId, $stagingDir, $db, $credentials);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * Run a single database dump.
     *
     * @param  array{container_name: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     * @return array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string}
     */
    private function runSingleDump(
        Server $server,
        int $backupId,
        string $stagingDir,
        array $db,
        array $credentials,
    ): array {
        $containerName = "stratum-dump-{$backupId}-{$db['slug']}";
        $dumpFile = "{$db['slug']}.dump";
        $dumpPath = "{$stagingDir}/{$dumpFile}";

        // Clean up any leftover container with the same name
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        // Build the dump command based on engine
        $cmd = match ($db['engine']) {
            'postgres' => $this->buildPostgresDumpCommand($containerName, $stagingDir, $dumpFile, $credentials, $db),
            'mysql', 'mariadb' => $this->buildMysqlDumpCommand($containerName, $stagingDir, $dumpFile, $credentials, $db),
        };

        try {
            // Launch detached dump container
            $launchResult = $this->executor->execute($server, $cmd);

            if ($launchResult->failed()) {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => "Failed to launch dump container: {$launchResult->stderr}",
                ];
            }

            $containerId = trim($launchResult->stdout);

            // Poll until container exits
            $pollResult = $this->pollContainer($server, $containerId, $containerName);

            if ($pollResult['exit_code'] !== 0) {
                $logs = $this->executor->execute($server, "docker logs {$containerName} 2>&1");

                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => "Dump failed with exit code {$pollResult['exit_code']}: ".ResticJsonParser::tailErrorOutput($logs->stdout),
                ];
            }

            // Verify dump file was created
            $verifyResult = $this->executor->execute($server, 'test -f '.self::shellQuote($dumpPath).' && echo OK');

            if ($verifyResult->failed() || trim($verifyResult->stdout) !== 'OK') {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => 'Dump file not created at expected path',
                ];
            }

            return [
                'slug' => $db['slug'],
                'engine' => $db['engine'],
                'status' => 'ok',
                'dump_path' => $dumpPath,
            ];

        } catch (TimeoutException) {
            // Kill and cleanup on timeout
            $this->executor->execute($server, "docker kill {$containerName} 2>/dev/null || true");
            $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

            return [
                'slug' => $db['slug'],
                'engine' => $db['engine'],
                'status' => 'failed',
                'reason' => 'Dump timed out',
            ];
        } finally {
            // Best-effort cleanup
            $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");
        }
    }

    /**
     * Build the docker run command for PostgreSQL pg_dump.
     *
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     * @param  array{container_name: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
     */
    private function buildPostgresDumpCommand(
        string $containerName,
        string $stagingDir,
        string $dumpFile,
        array $credentials,
        array $db,
    ): string {
        $pgImage = Config::get('backup.pg_image', 'postgres:16-alpine');

        // Mount staging dir into container at /dumps
        $volumeMount = '-v '.self::shellQuote($stagingDir).':/dumps';

        // Environment variables (shell-quoted to prevent injection)
        $envVars = [
            'PGPASSWORD='.self::shellQuote($credentials['password']),
        ];

        $envString = implode(' ', array_map(fn ($e) => "-e {$e}", $envVars));

        // pg_dump command
        $dumpCmd = "pg_dump -h {$credentials['host']} -U {$credentials['user']} -d {$credentials['database']} -Fc -f /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$volumeMount} {$envString} {$pgImage} sh -c ".self::shellQuote($dumpCmd);
    }

    /**
     * Build the docker run command for MySQL/MariaDB mysqldump.
     *
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     * @param  array{container_name: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
     */
    private function buildMysqlDumpCommand(
        string $containerName,
        string $stagingDir,
        string $dumpFile,
        array $credentials,
        array $db,
    ): string {
        $mysqlImage = Config::get('backup.mysql_image', 'mysql:8.0');

        $volumeMount = '-v '.self::shellQuote($stagingDir).':/dumps';

        $envVars = [
            'MYSQL_PWD='.self::shellQuote($credentials['password']),
        ];

        $envString = implode(' ', array_map(fn ($e) => "-e {$e}", $envVars));

        $dumpCmd = "mysqldump -h {$credentials['host']} -u {$credentials['user']} {$credentials['database']} --single-transaction --routines --triggers > /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$volumeMount} {$envString} {$mysqlImage} sh -c ".self::shellQuote($dumpCmd);
    }

    /**
     * Poll a container until it exits or max run time exceeded.
     *
     * @return array{exit_code: int, timed_out: bool}
     */
    private function pollContainer(Server $server, string $containerId, string $containerName): array
    {
        $pollIntervalMs = Config::get('backup.poll_interval_ms', 5000);
        $maxRunSeconds = Config::get('backup.max_run_seconds', 7200);
        $startTime = time();

        while (true) {
            // Check max run time
            if (time() - $startTime >= $maxRunSeconds) {
                return ['exit_code' => -1, 'timed_out' => true];
            }

            usleep($pollIntervalMs * 1000);

            try {
                $result = $this->executor->execute($server, "docker inspect --format '{{json .State}}' {$containerName}");
            } catch (TimeoutException) {
                // Session dropped, executor will reconnect on next call
                continue;
            }

            $state = ResticJsonParser::parseContainerState($result->stdout);

            if (! $state['running']) {
                return ['exit_code' => $state['exit_code'] ?? -1, 'timed_out' => false];
            }
        }
    }

    /**
     * Single-quote a string for embedding in a remote shell command.
     */
    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
