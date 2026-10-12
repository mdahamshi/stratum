<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Exceptions\TimeoutException;
use App\Models\Backup;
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
     * @param  list<array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}>  $databases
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
                    'reason' => 'No derivable credentials from container env',
                ];

                continue;
            }

            // The sidecar joins the target's network namespace (`--network
            // container:<id>`), which is the only way to reach a database on ANY
            // network mode — bridge has no embedded DNS, and a user-defined or
            // host-mode container is not reachable by name. Without the ID there
            // is no namespace to join, so fail closed instead of launching a dump
            // that cannot connect.
            if ($db['container_id'] === '') {
                $results[] = [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'skipped',
                    'reason' => 'No container ID from docker inspect — cannot join the database network namespace',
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
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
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
        // Name the sidecar and the dump file after the TARGET container, not the
        // image slug: two postgres containers share the slug `postgres`, and a
        // shared name means the second dump's pre-clean `docker rm -f` kills the
        // first sidecar mid-dump and the second file overwrites the first.
        $safeContainerName = self::sanitizeName($db['container_name']);
        $containerName = "stratum-dump-{$backupId}-{$safeContainerName}";
        $dumpFile = "{$safeContainerName}.dump";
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
                    'reason' => 'Failed to launch dump container: '.ResticJsonParser::tailErrorOutput($launchResult->stderr),
                ];
            }

            $containerId = trim($launchResult->stdout);

            // Poll until container exits
            $pollResult = $this->pollContainer($server, $containerId, $containerName, $backupId);

            if ($pollResult['timed_out']) {
                $maxRunSeconds = Config::get('backup.max_run_seconds', 7200);
                $logs = $this->executor->execute($server, "docker logs {$containerName} 2>&1");

                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => "Dump timed out after {$maxRunSeconds}s: ".ResticJsonParser::tailErrorOutput($logs->stdout),
                ];
            }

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

            // Integrity check after file-exists verification
            $integrityCheck = match ($db['engine']) {
                'postgres' => $this->checkPostgresDumpIntegrity($server, $backupId, $dumpPath),
                'mysql', 'mariadb' => $this->checkMysqlDumpIntegrity($server, $dumpPath),
            };

            if ($integrityCheck['failed']) {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => 'Dump integrity check failed: '.$integrityCheck['reason'],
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
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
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

        // Network: join the target database container's network namespace
        // Connect to localhost inside that network (embedded DNS not needed)
        $networkFlag = "--network container:{$db['container_id']}";

        // pg_dump command - all interpolated values shell-quoted
        $dumpCmd = 'pg_dump -h 127.0.0.1 -U '.self::shellQuote($credentials['user']).' -d '.self::shellQuote($credentials['database'])." -Fc -f /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$networkFlag} {$volumeMount} {$envString} {$pgImage} sh -c ".self::shellQuote($dumpCmd);
    }

    /**
     * Build the docker run command for MySQL/MariaDB mysqldump.
     *
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $db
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

        // Network: join the target database container's network namespace
        // Connect to localhost inside that network (embedded DNS not needed)
        $networkFlag = "--network container:{$db['container_id']}";

        // mysqldump command - all interpolated values shell-quoted
        $dumpCmd = 'mysqldump -h 127.0.0.1 -u '.self::shellQuote($credentials['user']).' '.self::shellQuote($credentials['database'])." --single-transaction --routines --triggers > /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$networkFlag} {$volumeMount} {$envString} {$mysqlImage} sh -c ".self::shellQuote($dumpCmd);
    }

    /**
     * Poll a container until it exits or max run time exceeded.
     *
     * Every iteration heartbeats `$backupId` (the only write this loop makes to
     * the backups table, P1-7) and it writes BEFORE the round trip, so an
     * iteration whose `docker inspect` times out and is retried still refreshes
     * the row.
     *
     * @param  int  $backupId  Backup row ID to heartbeat
     * @return array{exit_code: int, timed_out: bool}
     */
    private function pollContainer(Server $server, string $containerId, string $containerName, int $backupId): array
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

            // Heartbeat: touch the backup row's updated_at so the reaper sees a
            // fresh heartbeat. Written before the poll, not after it — an
            // iteration that ends in a dropped SSH session skips the block below
            // the `!running` return, and a run polling across a flapping host
            // would then stop looking alive and get reaped mid-run.
            Backup::whereKey($backupId)->update(['updated_at' => now()]);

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
     * Reduce a container name to the characters docker accepts in a container
     * name and a shell accepts unquoted inside `sh -c` (the dump file name).
     *
     * Docker names are `[a-zA-Z0-9][a-zA-Z0-9_.-]*`; everything else becomes a
     * dash. A name that sanitizes away to nothing falls back to `db`.
     */
    private static function sanitizeName(string $containerName): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '-', $containerName) ?? '';

        return $safe === '' ? 'db' : $safe;
    }

    /**
     * Check postgres dump integrity by launching a sidecar that runs
     * `pg_restore --list` against the dumped archive.  Exit 0 means the
     * archive is a valid Postgres custom-format archive.
     *
     * @return array{failed: true, reason: string} | array{failed: false}
     */
    private function checkPostgresDumpIntegrity(Server $server, int $backupId, string $dumpPath): array
    {
        $dumpFile = basename($dumpPath);
        $safeContainerName = self::sanitizeName('stratum-integrity-'.uniqid());
        $containerName = $safeContainerName;
        $pgImage = Config::get('backup.pg_image', 'postgres:16-alpine');
        $volumeMount = '-v '.self::shellQuote(dirname($dumpPath)).':/dumps';
        $dumpCmd = 'pg_restore --list /dumps/'.$dumpFile;

        // Clean up any leftover container
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        // Launch the sidecar (no network flag needed — pg_restore --list
        // reads archive metadata, no database connection required)
        $launchResult = $this->executor->execute($server, "docker run -d --name {$containerName} {$volumeMount} {$pgImage} sh -c ".self::shellQuote($dumpCmd));

        if ($launchResult->failed()) {
            $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

            return ['failed' => true, 'reason' => 'Failed to launch pg_restore sidecar: '.ResticJsonParser::tailErrorOutput($launchResult->stderr)];
        }

        $containerId = trim($launchResult->stdout);

        // Poll using the existing pollContainer method (handles heartbeat, parsing, timeouts)
        $pollResult = $this->pollContainer($server, $containerId, $containerName, $backupId);

        // Cleanup sidecar
        $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");

        if ($pollResult['timed_out']) {
            return ['failed' => true, 'reason' => 'Dump integrity check timed out'];
        }

        if ($pollResult['exit_code'] !== 0) {
            return ['failed' => true, 'reason' => 'pg_restore --list exited with non-zero'];
        }

        return ['failed' => false];
    }

    /**
     * Check mysql/mariadb dump integrity by verifying the dump file is
     * non-empty on the host.  `test -s` exits 0 if the file exists and
     * has size > 0, exit 1 otherwise.
     *
     * @return array{failed: true, reason: string} | array{failed: false}
     */
    private function checkMysqlDumpIntegrity(Server $server, string $dumpPath): array
    {
        $verifyResult = $this->executor->execute($server, 'test -s '.self::shellQuote($dumpPath).' && echo OK');

        if ($verifyResult->failed() || trim($verifyResult->stdout) !== 'OK') {
            return ['failed' => true, 'reason' => 'dump file is empty'];
        }

        return ['failed' => false];
    }

    /**
     * Single-quote a string for embedding in a remote shell command.
     */
    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
