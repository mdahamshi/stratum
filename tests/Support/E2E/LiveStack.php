<?php

namespace Tests\Support\E2E;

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
 * because nothing in Stratum knows or cares what the object store keeps. A live
 * MinIO run is a re-run of this file with `up()` swapping the image and the
 * `COM_ADOBE_TESTING_S3MOCK_*` env pair for `MINIO_ROOT_USER`/`MINIO_ROOT_PASSWORD`;
 * nothing else in the harness changes.
 *
 * Container names carry a per-run token, so two concurrent runs — or a run beside
 * an unrelated container that happens to share the daemon — cannot collide, and a
 * crashed run leaves a *nameable* leftover rather than an anonymous one.
 */
final class LiveStack
{
    public const BUCKET = 'stratum-e2e-backups';

    public const ACCESS_KEY = 'stratumE2EAccess';

    public const SECRET_KEY = 'stratum-e2e-secret-key-01';

    public const RESTIC_PASSWORD = 'stratum-e2e-restic-password';

    public const POSTGRES_USER = 'stratum';

    public const POSTGRES_PASSWORD = 'stratum-e2e-pg';

    public const POSTGRES_DB = 'stratum_e2e';

    /** `host:port` of the object store as reachable from the docker bridge. */
    public readonly string $endpoint;

    public readonly string $postgresContainer;

    private bool $torndown = false;

    /**
     * Every name `up()` has created, including one created by a run that then
     * failed mid-bring-up — so the teardown backstop can remove a half-built
     * stack, which is exactly the state a crashed Tier B run leaves behind.
     *
     * @var list<string>
     */
    private static array $created = [];

    private function __construct(public readonly string $s3Container, string $postgresContainer)
    {
        $this->postgresContainer = $postgresContainer;

        $gateway = self::bridgeGateway();

        self::$created[] = $this->s3Container;

        $this->docker([
            'run', '-d', '--name', $this->s3Container,
            // Published on the default bridge's gateway, not on 0.0.0.0: the
            // restic container ResticWrapper launches carries no --network
            // flag, so it sits on that bridge and reaches the host through
            // this address. Binding the gateway keeps the port off the LAN.
            '-p', $gateway.'::9090',
            // Pre-creates the bucket at boot, so there is no provisioning
            // race: the first `restic init` already sees the bucket. The value
            // is a plain comma-separated bucket-name list — s3mock's syntax is
            // `name[:region]`, so an extra `:100` here silently creates a
            // bucket that is never the one the repository URL asks for.
            '-e', 'COM_ADOBE_TESTING_S3MOCK_STORE_INITIAL_BUCKETS='.self::BUCKET,
            '-e', 'COM_ADOBE_TESTING_S3MOCK_STORE_ROOT=/tmp/s3mock',
            'adobe/s3mock:4.7.0',
        ]);

        self::$created[] = $this->postgresContainer;

        $this->docker([
            'run', '-d', '--name', $this->postgresContainer,
            '-e', 'POSTGRES_USER='.self::POSTGRES_USER,
            '-e', 'POSTGRES_PASSWORD='.self::POSTGRES_PASSWORD,
            '-e', 'POSTGRES_DB='.self::POSTGRES_DB,
            'postgres:16-alpine',
        ]);

        $this->endpoint = self::waitForEndpoint($gateway, $this->s3Container);

        self::waitForPostgres($this->postgresContainer);
    }

    /**
     * Bring the stack up.
     *
     * Names are per-run, so this is never a reuse of somebody else's (or a
     * previous run's) container: every call creates two fresh throwaways and
     * `down()` removes exactly those two.
     */
    public static function up(): self
    {
        $token = substr(bin2hex(random_bytes(4)), 0, 8);

        try {
            $stack = new self("stratum-e2e-{$token}-s3", "stratum-e2e-{$token}-postgres");

            self::assertResticReachable($stack);

            return $stack;
        } catch (\Throwable $e) {
            // A half-built stack is the worst kind to leave on a shared daemon.
            self::removeCreated();

            throw $e;
        }
    }

    /**
     * Prove, before any test runs, that REAL restic can talk to the endpoint.
     *
     * This is the same probe `ResticWrapper::initIfNeeded()` performs first
     * (`restic cat config`, exit 0 = repo exists, non-zero = init it), run here
     * against the throwaway stack with a hard 30s ceiling so a hostile endpoint
     * cannot turn into a two-hour wait: the production poll loop only gives up
     * after `backup.max_run_seconds` (7200s by default), and restic's S3 backend
     * retries with growing backoff for the whole of it.
     *
     * The one acceptable answer here is "repository does not exist": anything
     * else means the harness has built a stack the pipeline still cannot reach,
     * and every test would otherwise fail at the first restic call with a
     * 20-minute delay each.
     */
    private static function assertResticReachable(self $stack): void
    {
        $image = config('backup.restic_image', 'restic/restic:0.19.1');
        $repository = "s3:{$stack->endpoint}/".self::BUCKET;

        $process = new Process([
            'docker', 'run', '--rm',
            '-e', "RESTIC_REPOSITORY={$repository}",
            '-e', 'RESTIC_PASSWORD='.self::RESTIC_PASSWORD,
            '-e', 'AWS_ACCESS_KEY_ID='.self::ACCESS_KEY,
            '-e', 'AWS_SECRET_ACCESS_KEY='.self::SECRET_KEY,
            $image, 'cat', 'config',
        ], timeout: 30);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        if ($process->isSuccessful()) {
            return;
        }

        if (str_contains($output, 'repository does not exist')) {
            return;
        }

        $tail = trim(implode(' | ', array_slice(array_filter(explode("\n", $output)), -2)));

        throw new RuntimeException(
            "real restic could not reach {$repository} within 30s (exit {$process->getExitCode()}): "
            .($tail === '' ? 'no output' : $tail)
        );
    }

    /** Remove this run's containers. Safe to call twice, and safe when they are already gone. */
    public function down(): void
    {
        if ($this->torndown) {
            return;
        }

        $this->torndown = true;

        foreach ([$this->s3Container, $this->postgresContainer] as $name) {
            (new Process(['docker', 'rm', '-f', $name]))->setTimeout(120)->run();
        }

        self::$created = array_values(array_diff(self::$created, [$this->s3Container, $this->postgresContainer]));
    }

    /**
     * Remove everything `up()` created in this process, whether or not the run
     * that asked for it survived. Registered as a shutdown function by the test
     * file, so a fatal error mid-suite still leaves no containers behind.
     */
    public static function removeCreated(): void
    {
        foreach (self::$created as $name) {
            (new Process(['docker', 'rm', '-f', $name]))->setTimeout(120)->run();
        }

        self::$created = [];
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
    public function seedRows(): array
    {
        $labels = [
            'alpha-row-'.bin2hex(random_bytes(4)),
            'beta-row-with-a-longer-value-'.bin2hex(random_bytes(4)),
            'gamma-row-'.bin2hex(random_bytes(4)),
        ];

        $this->psql('create table if not exists e2e_fixture (id integer primary key, label text not null)');
        $this->psql('truncate e2e_fixture');

        foreach ($labels as $index => $label) {
            $this->psql(sprintf(
                "insert into e2e_fixture (id, label) values (%d, '%s')",
                $index + 1,
                str_replace("'", "''", $label),
            ));
        }

        return $labels;
    }

    /** Row count of the fixture table, as the database itself reports it. */
    public function rowCount(?string $database = null): int
    {
        return (int) trim($this->psql('select count(*) from e2e_fixture', $database));
    }

    /** Every label currently in the fixture table, in id order. */
    public function labels(?string $database = null): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", trim($this->psql('select label from e2e_fixture order by id', $database))))));

        return array_values(array_filter($lines, fn (string $line): bool => $line !== ''));
    }

    /**
     * Run SQL inside this run's Postgres container.
     *
     * `database` defaults to the fixture database; pass another name to read a
     * database this run restored INTO, which is how the dump check proves the
     * archive was not merely well-formed but loadable.
     */
    public function psql(string $sql, ?string $database = null): string
    {
        return self::inContainer($this->postgresContainer, [
            'psql', '-U', self::POSTGRES_USER, '-d', $database ?? self::POSTGRES_DB, '-t', '-A', '-c', $sql,
        ], env: ['PGPASSWORD' => self::POSTGRES_PASSWORD]);
    }

    /** Run a program inside this run's Postgres container and return its stdout. */
    public function exec(array $arguments, array $env = []): string
    {
        return self::inContainer($this->postgresContainer, $arguments, $env);
    }

    /**
     * Copy a file from this host into the Postgres container.
     *
     * `pg_restore` cannot read the host filesystem, so the restored dump has to
     * be handed to it somehow; this is that handover, and nothing else.
     */
    public function putFile(string $hostPath, string $containerPath): void
    {
        $process = new Process(['docker', 'cp', $hostPath, $this->postgresContainer.':'.$containerPath]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("docker cp {$hostPath} failed: {$process->getErrorOutput()}");
        }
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
        $process->setTimeout(180);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("docker exec {$container} failed: {$process->getErrorOutput()}");
        }

        return $process->getOutput();
    }

    private static function waitForEndpoint(string $gateway, string $container): string
    {
        $deadline = microtime(true) + 180;

        while (microtime(true) < $deadline) {
            $inspect = new Process(['docker', 'port', $container, '9090/tcp']);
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

    private static function waitForPostgres(string $container): void
    {
        $deadline = microtime(true) + 120;

        while (microtime(true) < $deadline) {
            $probe = new Process([
                'docker', 'exec', $container,
                'pg_isready', '-U', self::POSTGRES_USER, '-d', self::POSTGRES_DB,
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

    /**
     * @param  list<string>  $arguments
     */
    private function docker(array $arguments): void
    {
        $process = new Process(array_merge(['docker'], $arguments));
        $process->setTimeout(600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('docker '.implode(' ', $arguments)." failed: {$process->getErrorOutput()}");
        }
    }
}
