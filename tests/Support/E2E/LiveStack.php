<?php

namespace Tests\Feature\E2E;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The throwaway containers a Tier B (live local) run needs.
 *
 * One S3-protocol server for the destination and one Postgres with rows in it —
 * enough to prove that the dump Stratum archives is a dump Postgres will restore,
 * and that what comes back out of a restic restore is byte-identical rather than
 * merely present.
 *
 * SUBSTITUTION, recorded here so the report does not have to guess: the brief
 * asked for MinIO, and `minio/minio` (like `garagehq/garage`) cannot be pulled
 * from this environment's registry — `docker pull` returns
 * "pull access denied for minio/minio, repository does not exist or may require
 * 'docker login'" while `postgres`, `restic/restic`, `adobe/s3mock` and
 * `localstack` all resolve. `adobe/s3mock` stands in: it serves the same S3 HTTP
 * API on the same wire, which is the part under test. What it does NOT model is
 * MinIO's disk layout and its own bucket/credential handling — irrelevant here,
 * because nothing in Stratum knows or cares what the object store keeps.
 *
 * Every container name is prefixed `stratum-e2e-`, so a crashed run leaves a
 * known set behind rather than an unknown set.
 */
final class LiveStack
{
    public const S3 = 'stratum-e2e-s3';

    public const POSTGRES = 'stratum-e2e-postgres';

    public const BUCKET = 'stratum-e2e-backups';

    public const ACCESS_KEY = 'stratumE2EAccess';

    public const SECRET_KEY = 'stratum-e2e-secret-key-01';

    public const REPO_PASSWORD = 'stratum-e2e-restic-password';

    public function __construct(
        /** `host:port` of the object store as reachable from the docker bridge. */
        public readonly string $endpoint,
    ) {}

    /**
     * Bring the stack up, reusing whatever is already running.
     *
     * Idempotency matters: a Tier B run is slow, and re-running the suite should
     * not re-create containers or re-seed the database from scratch.
     */
    public static function up(): self
    {
        $gateway = self::bridgeGateway();

        if (! self::containerExists(self::S3)) {
            self::docker([
                'run', '-d', '--name', self::S3,
                // Published on the default bridge's gateway, not on 0.0.0.0: the
                // restic container ResticWrapper launches carries no --network
                // flag, so it sits on that bridge and reaches the host through
                // this address. Binding the gateway keeps the port off the LAN.
                '-p', $gateway.'::9090',
                // Pre-creates the bucket at boot, so there is no provisioning
                // race: the first `restic init` already sees the bucket.
                '-e', 'COM_ADOBE_TESTING_S3MOCK_STORE_INITIAL_BUCKETS='.self::BUCKET.':100',
                '-e', 'COM_ADOBE_TESTING_S3MOCK_STORE_ROOT=/tmp/s3mock',
                'adobe/s3mock:4.7.0',
            ]);
        }

        if (! self::containerExists(self::POSTGRES)) {
            self::docker([
                'run', '-d', '--name', self::POSTGRES,
                '-e', 'POSTGRES_USER=stratum',
                '-e', 'POSTGRES_PASSWORD=stratum-e2e-pg',
                '-e', 'POSTGRES_DB=stratum_e2e',
                'postgres:16-alpine',
            ]);
        }

        $endpoint = self::waitForEndpoint($gateway);

        self::waitForPostgres();

        return new self($endpoint);
    }

    /** Remove both containers and the scratch trees. Safe when they are not there. */
    public static function down(): void
    {
        foreach ([self::S3, self::POSTGRES] as $name) {
            (new Process(['docker', 'rm', '-f', $name]))->run();
        }

        (new Process(['rm', '-rf', sys_get_temp_dir().'/stratum-e2e']))->run();
    }

    /**
     * The default bridge's gateway address as seen from inside a container on
     * that bridge — i.e. the host, from restic's point of view.
     */
    public static function bridgeGateway(): string
    {
        $process = new Process(['docker', 'network', 'inspect', 'bridge', '--format', '{{(index .IPAM.Config 0).Gateway}}']);
        $process->setTimeout(30);
        $process->run();

        $gateway = trim($process->getOutput());

        if ($process->isSuccessful() && $gateway !== '') {
            return $gateway;
        }

        throw new RuntimeException('Could not resolve the docker bridge gateway');
    }

    /**
     * Put known rows in the database, so a dump can be checked for CONTENT
     * rather than for existence.
     *
     * @return list<string> the labels, in id order
     */
    public static function seedRows(): array
    {
        $labels = [
            'alpha-row-'.bin2hex(random_bytes(4)),
            'beta-row-with-a-longer-value-'.bin2hex(random_bytes(4)),
            'gamma-row-'.bin2hex(random_bytes(4)),
        ];

        self::psql('create table if not exists e2e_fixture (id integer primary key, label text not null)');
        self::psql('truncate e2e_fixture');

        foreach ($labels as $index => $label) {
            self::psql(sprintf(
                "insert into e2e_fixture (id, label) values (%d, '%s')",
                $index + 1,
                str_replace("'", "''", $label),
            ));
        }

        return $labels;
    }

    /** Row count of the fixture table, as the database itself reports it. */
    public static function rowCount(): int
    {
        return (int) trim(self::psql('select count(*) from e2e_fixture'));
    }

    /** Every label currently in the fixture table, in id order. */
    public static function labels(): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", trim(self::psql('select label from e2e_fixture order by id'))))));

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /** Run SQL inside the Postgres container. */
    public static function psql(string $sql): string
    {
        return self::inContainer(self::POSTGRES, [
            'psql', '-U', 'stratum', '-d', 'stratum_e2e', '-t', '-A', '-c', $sql,
        ], env: ['PGPASSWORD' => 'stratum-e2e-pg']);
    }

    /** Run SQL in a NON-default database of the Postgres container. */
    public static function psqlOn(string $database, string $sql): string
    {
        return self::inContainer(self::POSTGRES, [
            'psql', '-U', 'stratum', '-d', $database, '-t', '-A', '-c', $sql,
        ], env: ['PGPASSWORD' => 'stratum-e2e-pg']);
    }

    /**
     * A scratch directory on the local host, created empty.
     *
     * Used both for the payload Stratum backs up and for the staging directory
     * dumps land in — so a dump file really is on the same filesystem restic
     * mounts, and the restore really can read it back.
     */
    public static function scratchDir(string $name): string
    {
        $path = sys_get_temp_dir()."/stratum-e2e/{$name}";

        (new Process(['rm', '-rf', $path]))->run();
        (new Process(['mkdir', '-p', $path]))->run();

        return $path;
    }

    /**
     * @param  list<string>  $arguments
     */
    private static function inContainer(string $container, array $arguments, array $env = []): string
    {
        $prefix = ['docker', 'exec'];
        foreach ($env as $key => $value) {
            $prefix[] = '-e';
            $prefix[] = "{$key}={$value}";
        }
        $prefix[] = $container;

        $process = new Process(array_merge($prefix, $arguments));
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("docker exec {$container} failed: {$process->getErrorOutput()}");
        }

        return $process->getOutput();
    }

    private static function waitForEndpoint(string $gateway): string
    {
        $deadline = microtime(true) + 180;

        while (microtime(true) < $deadline) {
            $inspect = new Process(['docker', 'port', self::S3, '9090/tcp']);
            $inspect->setTimeout(30);
            $inspect->run();
            $mapped = trim($inspect->getOutput());

            if ($mapped !== '') {
                $port = substr($mapped, strrpos($mapped, ':') + 1);
                $endpoint = "{$gateway}:{$port}";

                $probe = new Process(['curl', '-fsS', '-o', '/dev/null', '-w', '%{http_code}', "http://{$endpoint}/"]);
                $probe->setTimeout(10);
                $probe->run();

                if ($probe->isSuccessful() && trim($probe->getOutput()) !== '000') {
                    return $endpoint;
                }
            }

            usleep(1_000_000);
        }

        throw new RuntimeException('The S3 endpoint did not answer within 180s');
    }

    private static function waitForPostgres(): void
    {
        $deadline = microtime(true) + 120;

        while (microtime(true) < $deadline) {
            $probe = new Process([
                'docker', 'exec', self::POSTGRES,
                'pg_isready', '-U', 'stratum', '-d', 'stratum_e2e',
            ]);
            $probe->setTimeout(10);
            $probe->run();

            if ($probe->isSuccessful()) {
                return;
            }

            usleep(1_000_000);
        }

        throw new RuntimeException('Postgres did not become ready within 120s');
    }

    private static function containerExists(string $name): bool
    {
        $process = new Process(['docker', 'inspect', '--type', 'container', $name]);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $arguments
     */
    private static function docker(array $arguments): void
    {
        $process = new Process(array_merge(['docker'], $arguments));
        $process->setTimeout(600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('docker '.implode(' ', $arguments)." failed: {$process->getErrorOutput()}");
        }
    }
}
