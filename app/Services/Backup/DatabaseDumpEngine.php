<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Support\ShellQuote;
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
        protected ?RemoteContainerProbe $probe = null,
    ) {
        $this->probe = $probe ?? new RemoteContainerProbe($executor);
    }

    /**
     * Run dumps for all detected databases.
     *
     * @param  list<array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null, service: string, compose_project: string}>  $databases
     * @return list<array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string, container_name: string, service: string, compose_project: string}>
     */
    public function runDumps(
        Server $server,
        int $backupId,
        string $stagingDir,
        array $databases,
    ): array {
        /** @var list<array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string, container_name: string, service: string, compose_project: string}> $results */
        $results = [];

        foreach ($databases as $db) {
            $credentials = DatabaseContainerDetector::deriveCredentials($db);

            $containerName = $db['container_name'];
            $service = $db['service'];
            $composeProject = $db['compose_project'];

            if ($credentials === null) {
                $results[] = [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'skipped',
                    'reason' => 'No derivable credentials from container env',
                    'container_name' => $containerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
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
                    'container_name' => $containerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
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
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null, service: string, compose_project: string}  $db
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     * @return array{slug: string, engine: string, status: 'ok'|'skipped'|'failed', reason?: string, dump_path?: string, container_name: string, service: string, compose_project: string}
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

        // Database container metadata for manifest
        $dbContainerName = $db['container_name'];
        $service = $db['service'];
        $composeProject = $db['compose_project'];

        // Derive the postgres dump sidecar image from the source server's major
        // version (probe), once per dump; reused by the integrity check below.
        $postgresImage = null;
        if ($db['engine'] === 'postgres') {
            $postgresImage = $this->resolvePostgresDumpImage($server, $db, $credentials);
        }

        // Build the dump command based on engine
        $cmd = match ($db['engine']) {
            'postgres' => $this->buildPostgresDumpCommand($containerName, $stagingDir, $dumpFile, $credentials, $db, $postgresImage),
            'mysql', 'mariadb' => $this->buildMysqlDumpCommand($containerName, $stagingDir, $dumpFile, $credentials, $db),
        };

        // Run and poll via the shared probe (handles pre-cleanup, launch, poll)
        // Post-cleanup is our responsibility in finally block after reading logs
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::forBackup($backupId));

            if ($pollResult->health_status === 'launch_failed') {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => 'Failed to launch dump container: '.ResticJsonParser::tailErrorOutput($pollResult->launch_error ?? ''),
                    'container_name' => $dbContainerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
                ];
            }

            if ($pollResult->timed_out) {
                $maxRunSeconds = Config::get('backup.max_run_seconds');
                $logs = $this->executor->execute($server, "docker logs {$containerName} 2>&1");

                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => "Dump timed out after {$maxRunSeconds}s: ".ResticJsonParser::tailErrorOutput($logs->stdout),
                    'container_name' => $dbContainerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
                ];
            }

            if ($pollResult->exit_code !== 0) {
                $logs = $this->executor->execute($server, "docker logs {$containerName} 2>&1");

                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => "Dump failed with exit code {$pollResult->exit_code}: ".ResticJsonParser::tailErrorOutput($logs->stdout),
                    'container_name' => $dbContainerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
                ];
            }

            // Dump files land 0644 from the sidecar; lock them down to
            // owner-only for the rest of their life on the target host.
            $this->executor->execute($server, 'chmod 0600 '.ShellQuote::quote($dumpPath));

            // Verify dump file was created
            $verifyResult = $this->executor->execute($server, 'test -f '.ShellQuote::quote($dumpPath).' && echo OK');

            if ($verifyResult->failed() || trim($verifyResult->stdout) !== 'OK') {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => 'Dump file not created at expected path',
                    'container_name' => $dbContainerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
                ];
            }

            // Integrity check after file-exists verification
            $integrityCheck = match ($db['engine']) {
                'postgres' => $this->checkPostgresDumpIntegrity($server, $backupId, $dumpPath, $postgresImage),
                'mysql', 'mariadb' => $this->checkMysqlDumpIntegrity($server, $dumpPath),
            };

            if ($integrityCheck['failed']) {
                return [
                    'slug' => $db['slug'],
                    'engine' => $db['engine'],
                    'status' => 'failed',
                    'reason' => 'Dump integrity check failed: '.$integrityCheck['reason'],
                    'container_name' => $dbContainerName,
                    'service' => $service,
                    'compose_project' => $composeProject,
                ];
            }

            return [
                'slug' => $db['slug'],
                'engine' => $db['engine'],
                'status' => 'ok',
                'dump_path' => $dumpPath,
                'container_name' => $dbContainerName,
                'service' => $service,
                'compose_project' => $composeProject,
            ];
        } finally {
            // Best-effort cleanup
            $this->probe->cleanupContainer($server, $containerName);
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
        ?string $pgImage = null,
    ): string {
        $pgImage = $pgImage ?? (string) Config::get('backup.pg_image');

        // Mount staging dir into container at /dumps
        $volumeMount = '-v '.ShellQuote::quote($stagingDir).':/dumps';

        // Environment variables (shell-quoted to prevent injection)
        $envVars = [
            'PGPASSWORD='.ShellQuote::quote($credentials['password']),
        ];

        $envString = implode(' ', array_map(fn ($e) => "-e {$e}", $envVars));

        // Network: join the target database container's network namespace
        // Connect to localhost inside that network (embedded DNS not needed)
        $networkFlag = "--network container:{$db['container_id']}";

        // pg_dump command - all interpolated values shell-quoted
        $dumpCmd = 'pg_dump -h 127.0.0.1 -U '.ShellQuote::quote($credentials['user']).' -d '.ShellQuote::quote($credentials['database'])." -Fc -f /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$networkFlag} {$volumeMount} {$envString} {$pgImage} sh -c ".ShellQuote::quote($dumpCmd);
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
        $mysqlImage = Config::get('backup.mysql_image');

        $volumeMount = '-v '.ShellQuote::quote($stagingDir).':/dumps';

        $envVars = [
            'MYSQL_PWD='.ShellQuote::quote($credentials['password']),
        ];

        $envString = implode(' ', array_map(fn ($e) => "-e {$e}", $envVars));

        // Network: join the target database container's network namespace
        // Connect to localhost inside that network (embedded DNS not needed)
        $networkFlag = "--network container:{$db['container_id']}";

        // mysqldump command - all interpolated values shell-quoted
        $dumpCmd = 'mysqldump -h 127.0.0.1 -u '.ShellQuote::quote($credentials['user']).' '.ShellQuote::quote($credentials['database'])." --single-transaction --routines --triggers > /dumps/{$dumpFile}";

        return "docker run -d --name {$containerName} {$networkFlag} {$volumeMount} {$envString} {$mysqlImage} sh -c ".ShellQuote::quote($dumpCmd);
    }

    /**
     * Derive the dump sidecar image from the source server's major version.
     *
     * Probes the source server with a one-off container in the same shape as
     * the dump sidecar. Falls back to the configured backup.pg_image on any
     * non-success outcome.
     *
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null, service: string, compose_project: string}  $db
     * @param  array{user: string, database: string, password: string, host: string}  $credentials
     */
    private function resolvePostgresDumpImage(Server $server, array $db, array $credentials): string
    {
        $fallback = (string) Config::get('backup.pg_image');

        $probeImage = $fallback;
        $command = 'docker run --rm --network container:'.$db['container_id']
            .' -e PGPASSWORD='.ShellQuote::quote($credentials['password'])
            .' '.$probeImage
            .' psql -h 127.0.0.1 -U '.ShellQuote::quote($credentials['user'])
            .' -d '.ShellQuote::quote($credentials['database'])
            ." -tAc 'SHOW server_version_num'";

        try {
            $result = $this->executor->execute($server, $command);
        } catch (\Throwable $e) {
            return $fallback;
        }

        if ($result->failed()) {
            return $fallback;
        }

        $raw = trim($result->stdout);
        if ($raw === '' || ! ctype_digit($raw)) {
            return $fallback;
        }

        $major = intdiv((int) $raw, 10000);

        if ($major < 10 || $major > 99) {
            return $fallback;
        }

        return 'postgres:'.$major.'-alpine';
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
    private function checkPostgresDumpIntegrity(Server $server, int $backupId, string $dumpPath, ?string $pgImage = null): array
    {
        $dumpFile = basename($dumpPath);
        $safeContainerName = self::sanitizeName('stratum-integrity-'.uniqid());
        $containerName = $safeContainerName;
        $pgImage = $pgImage ?? (string) Config::get('backup.pg_image');
        $volumeMount = '-v '.ShellQuote::quote(dirname($dumpPath)).':/dumps';
        $dumpCmd = 'pg_restore --list /dumps/'.$dumpFile;

        $cmd = "docker run -d --name {$containerName} {$volumeMount} {$pgImage} sh -c ".ShellQuote::quote($dumpCmd);

        // Run and poll via the shared probe
        try {
            $pollResult = $this->probe->runAndPoll($server, $containerName, $cmd, PollOptions::forBackup($backupId));

            if ($pollResult->health_status === 'launch_failed') {
                return ['failed' => true, 'reason' => 'Failed to launch pg_restore sidecar: '.ResticJsonParser::tailErrorOutput($pollResult->launch_error ?? '')];
            }

            if ($pollResult->timed_out) {
                return ['failed' => true, 'reason' => 'Dump integrity check timed out'];
            }

            if ($pollResult->exit_code !== 0) {
                return ['failed' => true, 'reason' => 'pg_restore --list exited with non-zero'];
            }

            return ['failed' => false];
        } finally {
            $this->probe->cleanupContainer($server, $containerName);
        }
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
        $verifyResult = $this->executor->execute($server, 'test -s '.ShellQuote::quote($dumpPath).' && echo OK');

        if ($verifyResult->failed() || trim($verifyResult->stdout) !== 'OK') {
            return ['failed' => true, 'reason' => 'dump file is empty'];
        }

        return ['failed' => false];
    }
}
