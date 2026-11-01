<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\DestinationCheckStatus;
use App\Enums\DestinationProbePhase;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Services\Backup\DestinationConnectionTester;
use App\Services\Backup\ResticRepository;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

/**
 * GF-26a — the pre-backup destination probe.
 *
 * A fake ServerExecutor answers the `restic cat config` round trip from a
 * scripted CommandResult and records every (command, timeout) pair plus every
 * disconnect, so no real docker or SSH is involved. Fixtures use the real
 * restic stderr shapes: the config-not-found fatal for an absent repository,
 * the wrong-password fatal for an existing one.
 */

/**
 * A transient (never saved) server to probe against.
 */
function probeTesterServer(): Server
{
    return new Server([
        'name' => 'Web Host',
        'hostname' => '192.168.1.100',
        'ssh_port' => 22,
        'ssh_user' => 'stratum',
    ]);
}

/**
 * A transient (never saved) destination to probe.
 *
 * @param  array<string, mixed>  $overrides
 */
function probeTesterDestination(array $overrides = []): BackupDestination
{
    return new BackupDestination(array_merge([
        'name' => 'Offsite',
        'driver' => 's3',
        'endpoint' => 'acct.example.com',
        'bucket' => 'stratum-backups',
        'path_prefix' => 'hosts/web',
        'access_key' => 'AKIAEXAMPLE',
        'secret_key' => 's3cr3t-key',
    ], $overrides));
}

/**
 * Fake executor: records calls, answers the probe from $probe, everything else empty.
 *
 * @param  list<array{command: string, timeout: int|null}>  $executed
 * @param  list<Server>  $disconnected
 */
function probeTesterExecutor(CommandResult $probe, array &$executed, array &$disconnected): MockInterface
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use ($probe, &$executed): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            return str_contains($command, 'cat config') ? $probe : new CommandResult(0, '');
        });

    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });

    $executor->shouldReceive('disconnectAll');

    return $executor;
}

/**
 * The restic subcommand (and any args) an executed command runs, or null when
 * the command does not invoke the configured restic image at all.
 *
 * The default mirrors the service's own fallback, so a service that hardcoded a
 * *different* image would resolve to null here and go red rather than quietly
 * matching the wrong token.
 */
function probeTesterResticInvocation(string $command): ?string
{
    $image = config('backup.restic_image', 'restic/restic:0.19.1');
    $offset = strpos($command, $image);

    return $offset === false
        ? null
        : trim(substr($command, $offset + strlen($image)));
}

/**
 * The recorded `restic cat config` round trip.
 *
 * @param  list<array{command: string, timeout: int|null}>  $executed
 * @return array{command: string, timeout: int|null}
 */
function probeTesterProbeCall(array $executed): array
{
    foreach ($executed as $call) {
        if (str_contains($call['command'], 'cat config')) {
            return $call;
        }
    }

    return ['command' => '', 'timeout' => null];
}

it('reports INITIALIZED when restic cat config exits 0', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, '{"version":2,"id":"a1b2c3"}'), $executed, $disconnected);
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::INITIALIZED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeTrue()
        ->and($result->errorMessage)->toBeNull();
});

it('reports UNINITIALIZED when restic cannot open the config file', function (): void {
    $executed = [];
    $disconnected = [];
    $stderr = 'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web: no such file or directory';
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::UNINITIALIZED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeTrue()
        ->and($result->errorMessage)->toBeNull();
});

it('reports FAILED, not UNINITIALIZED, when restic fails for any other reason', function (): void {
    $executed = [];
    $disconnected = [];
    $stderr = 'Fatal: wrong password or no key found';
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeFalse()
        ->and($result->message())->toContain('wrong password or no key found');
});

it('reports FAILED with our own wording when the host cannot be reached', function (): void {
    $disconnected = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andThrow(new ConnectionException('Connection refused'));
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    // Not the raw exception text: SshConnection folds the command — credentials
    // included — into this message, and it is headed for a form. The curated
    // wording still names the failure the user can act on.
    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->message())->toContain('Could not reach the host')
        ->and($result->message())->not->toContain('Connection refused')
        ->and($disconnected)->toHaveCount(1);
});

it('reports FAILED and still cleans up when the driver is unknown', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $destination = probeTesterDestination(['driver' => 'floppy']);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->message())->toContain('Unknown backup driver: floppy')
        ->and(collect($executed)->filter(fn (array $call) => str_starts_with($call['command'], 'docker rm -f ')))->toHaveCount(1)
        ->and($disconnected)->toHaveCount(1);
});

it('removes the throwaway container and disconnects on every probe outcome', function (CommandResult $probe): void {
    $executed = [];
    $disconnected = [];
    $server = probeTesterServer();
    $executor = probeTesterExecutor($probe, $executed, $disconnected);
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    (new DestinationConnectionTester($executor, new ResticRepository))->test($server, $destination, $repository);

    preg_match('/--name (\S+)/', probeTesterProbeCall($executed)['command'], $matches);
    $container = $matches[1] ?? '';

    $cleanups = array_values(array_filter(
        $executed,
        fn (array $call) => $call['command'] === "docker rm -f {$container} 2>/dev/null || true",
    ));

    expect($container)->toStartWith('stratum-restic-probe-')
        ->and($cleanups)->toHaveCount(1)
        // Cleanup is best-effort and must not inherit the 30s default: on the
        // path the probe's own window trips, the session is already gone and
        // this reconnects from scratch before a pre-backup form can proceed.
        ->and($cleanups[0]['timeout'])->toBe(10)
        ->and($disconnected)->toHaveCount(1)
        ->and($disconnected[0]->is($server))->toBeTrue();
})->with([
    'initialized' => [new CommandResult(0, '{"version":2}')],
    'uninitialized' => [new CommandResult(1, '', 'Fatal: unable to open config file: no such file or directory')],
    'failed' => [new CommandResult(1, '', 'Fatal: wrong password or no key found')],
]);

it('runs the probe with a 60 second executor window', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    (new DestinationConnectionTester($executor, new ResticRepository))->test(probeTesterServer(), $destination, $repository);

    $preflight = collect($executed)->first(fn (array $call) => str_contains($call['command'], 'docker version'));
    $restic = probeTesterProbeCall($executed);

    expect($preflight['timeout'])->toBe(10)
        ->and($restic['timeout'])->toBe(50);
});

it('takes the repository URL and credentials from ResticRepository', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $destination = probeTesterDestination([
        'driver' => 'b2',
        'endpoint' => 'https://f000.backblazeb2.com',
        'bucket' => 'stratum-b2',
        'path_prefix' => 'vault/hosts',
    ]);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'restic-passphrase']);
    $repository->setRelation('destination', $destination);
    $expected = app(ResticRepository::class)->build($repository);

    (new DestinationConnectionTester($executor, new ResticRepository))->test(probeTesterServer(), $destination, $repository);

    $command = probeTesterProbeCall($executed)['command'];

    // The image comes from config (BACKUP_RESTIC_IMAGE), so assert against the
    // configured value rather than pinning the tag literal.
    expect($command)->toEndWith(config('backup.restic_image').' cat config')
        ->and($command)->toContain("-e RESTIC_REPOSITORY='{$expected['repository']}'")
        ->and($command)->toContain("-e RESTIC_PASSWORD='restic-passphrase'")
        ->and($command)->toContain("-e B2_ACCOUNT_ID='{$destination->access_key}'")
        ->and($command)->toContain("-e B2_ACCOUNT_KEY='{$destination->secret_key}'");
});

it('builds the env from the repository row when one is supplied', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $destination = probeTesterDestination([
        'driver' => 's3',
        'path_prefix' => 'ignored/prefix',
    ]);
    $repository = new BackupRepository([
        'driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'server-42/custom',
        'repository_password' => 'repository-pass',
    ]);
    $repository->setRelation('destination', $destination);

    $expected = app(ResticRepository::class)->build($repository);

    (new DestinationConnectionTester($executor, new ResticRepository))->test(probeTesterServer(), $destination, $repository);

    $command = probeTesterProbeCall($executed)['command'];

    expect($command)->toContain("-e RESTIC_REPOSITORY='{$expected['repository']}'")
        ->and($command)->toContain("-e RESTIC_PASSWORD='repository-pass'");
});

it('falls back to stdout when a failing probe wrote its reason to the wrong channel', function (): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    // Merged-output channels put restic's fatal on stdout, not stderr.
    $executor = probeTesterExecutor(new CommandResult(1, 'Fatal: repository does not exist'), $executed, $disconnected);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->message())->toContain('repository does not exist');
});

it('quotes a passphrase containing a shell metacharacter so it cannot break the command', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $destination = probeTesterDestination([]);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => "pas'word with spaces"]);
    $repository->setRelation('destination', $destination);

    (new DestinationConnectionTester($executor, new ResticRepository))->test(probeTesterServer(), $destination, $repository);

    // A single quote is closed, escaped and reopened: 'pas'\''word with spaces'
    expect(probeTesterProbeCall($executed)['command'])
        ->toContain("-e RESTIC_PASSWORD='pas'\\''word with spaces'");
});

it('gives a result with no error text a generic message rather than an empty one', function (): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->message())->not->toBeEmpty();
});

it('keeps the command — and the credentials inside it — out of a FAILED message', function (string $exceptionClass): void {
    $passphrase = 'corr3ct-h0rse-battery-staple';
    $secretKey = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYzample';
    $destination = probeTesterDestination([
        'secret_key' => $secretKey,
    ]);

    $executed = [];
    $disconnected = [];
    // The real SshConnection::exec() interpolates the whole command into its
    // timeout / closed / unavailable messages (SshConnection.php:163-176) —
    // credentials and all. Reproduce that verbatim rather than a tidy stand-in,
    // because the tidy stand-in is exactly what let the leak through.
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use (&$executed, $exceptionClass): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            if (str_contains($command, 'cat config')) {
                throw new $exceptionClass("SSH command timed out: {$command}");
            }

            return new CommandResult(0, '');
        });
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => $passphrase]);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    // First prove the command really did carry the secrets — otherwise the
    // not-toContain assertions below would pass for the wrong reason.
    $probeCommand = probeTesterProbeCall($executed)['command'];

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($probeCommand)->toContain("-e RESTIC_PASSWORD='{$passphrase}'")
        ->and($probeCommand)->toContain("-e AWS_SECRET_ACCESS_KEY='{$secretKey}'")
        ->and($result->message())->not->toContain($passphrase)
        ->and($result->message())->not->toContain($secretKey)
        ->and($result->message())->not->toContain('RESTIC_PASSWORD')
        ->and($result->message())->not->toContain('AWS_SECRET_ACCESS_KEY')
        ->and($result->message())->not->toContain('-e ')
        ->and($result->message())->not->toContain('docker run')
        ->and($disconnected)->toHaveCount(1);
})->with([
    'timeout' => [TimeoutException::class],
    'connection closed mid-command' => [ConnectionException::class],
]);

it('reads a config-not-found fatal that also names a backend error as FAILED, not a new destination', function (string $stderr, string $expectedReason): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    // restic reports a rejected S3 key, a refused passphrase and an
    // unresolvable endpoint through the SAME "unable to open config file"
    // fatal, because the config file is exactly what it could not obtain.
    // Matching the signature alone tells a user with a typo'd access key that
    // they have a brand-new destination.
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeFalse()
        ->and($result->message())->toContain($expectedReason);
})->with([
    'S3 denied the request' => [
        "Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web: AccessDenied: Access Denied\n\tstatus code: 403, request id: 8F1C0A2E, host id: Zr1k",
        'AccessDenied',
    ],
    'S3 did not recognise the key' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups: InvalidAccessKeyId: The AWS Access Key Id you provided does not exist in our records.',
        'InvalidAccessKeyId',
    ],
    'B2 refused the account key' => [
        'Fatal: unable to open config file: b2:stratum-b2:vault/hosts: unauthorized',
        'unauthorized',
    ],
    'the endpoint does not resolve' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web: dial tcp: lookup acct.example.com: no such host',
        'no such host',
    ],
    'the passphrase was rejected' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web: wrong password or no key found',
        'wrong password',
    ],
]);

it('reads a backend not-found reason as a brand-new destination', function (string $stderr): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::UNINITIALIZED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeTrue()
        ->and($result->errorMessage)->toBeNull();
})->with([
    // minio-go's NoSuchKey text, which every S3-compatible backend restic
    // speaks (S3, R2, Wasabi, MinIO, Hetzner).
    'S3-compatible backend' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web/config: The specified key does not exist.',
    ],
    // The same fatal with the request metadata minio-go appends.
    'S3-compatible backend, with request metadata' => [
        "Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web/config: The specified key does not exist.\n\tstatus code: 404, request id: 8F1C0A2E, host id: Zr1k",
    ],
    // The B2 API error code, in the same form as the `unauthorized` fixture
    // above — B2 has no MinIO client behind it.
    'B2 backend' => [
        'Fatal: unable to open config file: b2:stratum-b2:vault/hosts/config: not_found',
    ],
    // A local repository directory, when the message carries no location at all.
    'no location in the fatal' => [
        'Fatal: unable to open config file: no such file or directory',
    ],
]);

it('does not read an auth error out of the repository URL', function (): void {
    $executed = [];
    $disconnected = [];
    // The bucket and the path are the user's own names, and restic prints the
    // location it was asked about in the fatal — so a destination called
    // "…/forbidden…" arrives carrying the very words an auth error would.
    $destination = probeTesterDestination([
        'bucket' => 'stratum-forbidden-archive',
        'path_prefix' => 'hosts/unauthorized-logs',
    ]);
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'restic-passphrase']);
    $repository->setRelation('destination', $destination);
    $url = app(ResticRepository::class)->build($repository)['repository'];
    $stderr = "Fatal: unable to open config file: {$url}/config: The specified key does not exist.";
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    // Prove the fixture really is contaminated before asserting on it, so the
    // test cannot pass for the wrong reason if the names stop carrying it.
    expect($url)->toContain('forbidden')
        ->and($url)->toContain('unauthorized')
        ->and($result->status)->toBe(DestinationCheckStatus::UNINITIALIZED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeTrue();
});

it('fails closed on a config-not-found fatal that carries no known not-found reason', function (string $stderr, string $expectedReason): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    // Every failure to READ the config arrives wrapped in the same fatal, so
    // the signature alone cannot mean "new destination". An error signal no
    // list has ever named has to resolve FAILED too — a blocklist cannot tell
    // the difference between "no error" and "an error we forgot".
    $executor = probeTesterExecutor(new CommandResult(1, '', $stderr), $executed, $disconnected);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->status !== DestinationCheckStatus::FAILED)->toBeFalse()
        ->and($result->message())->toContain($expectedReason);
})->with([
    'a TLS failure no list has ever named' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/hosts/web/config: x509: certificate signed by unknown authority',
        'certificate signed by unknown authority',
    ],
    'the bucket does not exist' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/config: NoSuchBucket: The specified bucket does not exist.',
        'NoSuchBucket',
    ],
    'the bucket is served from another region' => [
        'Fatal: unable to open config file: s3:acct.example.com/stratum-backups/config: PermanentRedirect: The bucket you are attempting to access must be addressed using the specified endpoint.',
        'PermanentRedirect',
    ],
]);

it('probes only — it never initialises the repository and never persists anything', function (): void {
    $executed = [];
    $disconnected = [];
    $executor = probeTesterExecutor(new CommandResult(0, ''), $executed, $disconnected);
    $server = probeTesterServer();
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'restic-passphrase']);
    $repository->setRelation('destination', $destination);

    (new DestinationConnectionTester($executor, new ResticRepository))->test($server, $destination, $repository);

    // Anchored on the restic SUB-COMMAND, not on a regex for the word `init`:
    // the command this codebase actually emits names the image with its tag
    // (`restic/restic:0.19.1 init`, ResticWrapper::buildResticCommand), so a
    // `\brestic\s+init\b` pattern never matches the shape it is meant to guard
    // and the assertion passes even when the probe initialises the repository.
    // Reading the subcommand off the image token pins it either way.
    $resticInvocations = array_values(array_filter(array_map(
        fn (array $call) => probeTesterResticInvocation($call['command']),
        $executed,
    )));

    expect($resticInvocations)->toBe(['cat config'])
        ->and($server->exists)->toBeFalse()
        ->and($destination->exists)->toBeFalse()
        ->and(BackupDestination::count())->toBe(0)
        ->and(Server::count())->toBe(0);
});

it('returns phase DOCKER when the docker preflight exits non-zero', function (): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use (&$executed): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            if (str_contains($command, 'docker version')) {
                return new CommandResult(1, '', 'docker: command not found');
            }

            return new CommandResult(0, '');
        });
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->phase)->toBe(DestinationProbePhase::DOCKER)
        ->and($result->message())->toContain('docker: command not found');
});

it('returns phase SSH with elapsedMs greater than zero when the preflight times out', function (): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use (&$executed): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            if (str_contains($command, 'docker version')) {
                throw new TimeoutException('timed out');
            }

            return new CommandResult(0, '');
        });
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->phase)->toBe(DestinationProbePhase::SSH)
        ->and($result->elapsedMs)->toBeGreaterThan(0);
});

it('returns phase RESTIC with elapsedMs greater than zero when the restic probe times out', function (): void {
    $executed = [];
    $disconnected = [];
    $destination = probeTesterDestination();
    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'probe']);
    $repository->setRelation('destination', $destination);
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use (&$executed): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            if (str_contains($command, 'docker version')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'cat config')) {
                throw new TimeoutException('timed out');
            }

            return new CommandResult(0, '');
        });
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    expect($result->status)->toBe(DestinationCheckStatus::FAILED)
        ->and($result->phase)->toBe(DestinationProbePhase::RESTIC)
        ->and($result->elapsedMs)->toBeGreaterThan(0);
});

it('calls Log::warning with backup_destination.probe_failed and redacted context', function (): void {
    Log::spy();

    $passphrase = 'corr3ct-h0rse-battery-staple';
    $secretKey = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYzample';
    $destination = probeTesterDestination([
        'secret_key' => $secretKey,
    ]);

    $executed = [];
    $disconnected = [];
    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function (Server $server, string $command, ?int $timeoutSeconds = null) use (&$executed): CommandResult {
            $executed[] = ['command' => $command, 'timeout' => $timeoutSeconds];

            throw new RuntimeException('boom');
        });
    $executor->shouldReceive('disconnect')
        ->andReturnUsing(function (Server $server) use (&$disconnected): void {
            $disconnected[] = $server;
        });
    $executor->shouldReceive('disconnectAll');

    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix, 'repository_password' => 'restic-passphrase']);
    $repository->setRelation('destination', $destination);

    $result = (new DestinationConnectionTester($executor, new ResticRepository))
        ->test(probeTesterServer(), $destination, $repository);

    $contexts = [];
    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use (&$contexts): bool {
        if ($message === 'backup_destination.probe_failed') {
            $contexts[] = $context;
        }

        return true;
    });

    expect($contexts)->not->toBeEmpty();

    $context = $contexts[0];
    expect($context)->toHaveKeys(['driver', 'endpoint', 'bucket', 'region', 'phase', 'elapsed_ms', 'error']);

    $json = json_encode($context);
    expect($json)->not->toContain($passphrase)
        ->and($json)->not->toContain($secretKey)
        ->and($json)->not->toContain('AKIAEXAMPLE')
        ->and($json)->not->toContain('docker run')
        ->and($json)->not->toContain('cat config');
});
