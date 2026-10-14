<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;

uses(RefreshDatabase::class);

/**
 * Feature tests for ResticWrapper::listDirectory() (19b).
 *
 * Drives the REAL ResticWrapper over a canned ServerExecutor, extending the
 * cannedRestoreExecutor pattern from tests/Feature/RestoreRunnerTest.php with
 * stratum-restic-ls- matchers. Covers the happy path, the raw-read + entry
 * caps, the cache mount / RESTIC_CACHE_DIR, repository-lock mapping, timeout,
 * the blank-snapshot guard, and credential redaction in every message.
 */

/**
 * T1-verified `restic ls --json <snapshot> /data` output.
 *
 * Copied from tests/Unit/Backup/ResticLsParserTest.php, verified live against
 * restic/restic:latest (0.19.1): snapshot header + requested dir node + direct
 * children only.
 */
const LIST_DIRECTORY_LS_FIXTURE = <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611507,"message_type":"node","struct_type":"node"}
JSON;

/**
 * The env array ResticRepository::build() hands the wrapper, with recognisable
 * credential values so a leak assertion can catch a value embedded in a message.
 *
 * @return array<string, string>
 */
function listDirectoryEnv(): array
{
    return [
        'RESTIC_REPOSITORY' => 's3:test-bucket/repo',
        'RESTIC_PASSWORD' => 'fixture-restic-password',
        'AWS_ACCESS_KEY_ID' => 'AKIAFIXTUREACCESSKEY',
        'AWS_SECRET_ACCESS_KEY' => 'fixture-aws-secret',
        'B2_ACCOUNT_KEY' => 'fixture-b2-key',
    ];
}

/**
 * @return list<string>
 */
function listDirectoryFixtureSecrets(): array
{
    return ['fixture-restic-password', 'fixture-aws-secret', 'fixture-b2-key'];
}

/**
 * Canned ServerExecutor for a detached stratum-restic-ls- container.
 *
 * `$before` intercepts a command before the default matcher (return a
 * CommandResult to short-circuit, or null to fall through), matching the
 * cannedRestoreExecutor helper in RestoreRunnerTest.
 *
 * @param  list<string>  $executed
 * @param  array<string, CommandResult|string>  $overrides
 */
function cannedListDirectoryExecutor(array &$executed, array $overrides = [], ?Closure $before = null): ServerExecutor
{
    $config = array_merge([
        // docker rm -f cleanup
        'ls_launch' => new CommandResult(0, 'ls-container-id'),
        'ls_state_running' => '{"Running":true,"ExitCode":0}',
        'ls_state_stopped' => '{"Running":false,"ExitCode":0}',
        'ls_logs' => '',
    ], $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, $before, &$executed): CommandResult {
            $executed[] = $command;

            if ($before !== null) {
                $shortCircuit = $before($command);
                if ($shortCircuit instanceof CommandResult) {
                    return $shortCircuit;
                }
            }

            // Cache dir pre-creation (owned by the SSH user, never docker/root)
            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // docker rm -f cleanup (pre + post)
            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            // docker kill on timeout
            if (str_starts_with($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            // restic ls launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'ls ') && str_contains($command, '--json')) {
                return $config['ls_launch'];
            }

            // docker inspect state for the ls container (first running, then stopped)
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-ls-')) {
                static $lsPoll = 0;
                $lsPoll++;

                return new CommandResult(0, $lsPoll === 1 ? $config['ls_state_running'] : $config['ls_state_stopped']);
            }

            // docker logs (capped read) for the ls container
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-ls-')) {
                return new CommandResult(0, $config['ls_logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Install the browse config the wrapper reads, with a fast poll interval.
 */
function configureListDirectory(int $timeoutSeconds = 30, int $pollIntervalMs = 1, int $maxEntries = 1000): void
{
    config([
        'backup.staging_dir' => '/var/tmp/stratum',
        'restore.browse_timeout_seconds' => $timeoutSeconds,
        'restore.browse_poll_interval_ms' => $pollIntervalMs,
        'restore.browse_max_entries' => $maxEntries,
        'restore.browse_max_output_bytes' => 2097152,
    ]);
}

it('lists a directory via a detached ls container with the cache mount and RESTIC_CACHE_DIR', function (): void {
    configureListDirectory();

    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed, ['ls_logs' => LIST_DIRECTORY_LS_FIXTURE]);

    $result = (new ResticWrapper($executor))->listDirectory($server, 'a08a0e4a', '/data', listDirectoryEnv());

    // T1-verified fixture: direct children of /data only.
    expect($result['truncated'])->toBeFalse()
        ->and(array_column($result['entries'], 'path'))->toBe(['/data/file.txt', '/data/dir1', '/data/dir2'])
        ->and($result['entries'][0])->toMatchArray([
            'name' => 'file.txt',
            'type' => 'file',
            'size' => 10,
            'mtime' => '2026-10-07T22:54:29.074790526Z',
        ]);

    // Cache dir is pre-created through the executor (SSH user owns staging_dir).
    expect($executed)->toContain("mkdir -p '/var/tmp/stratum/restic-cache'");

    $launch = collect($executed)->first(
        fn ($c) => str_starts_with($c, 'docker run -d') && str_contains($c, 'stratum-restic-ls-')
    );

    expect($launch)->toBeString()
        // Snapshot id and dir are shell-quoted.
        ->and($launch)->toContain("ls 'a08a0e4a' '/data' --json")
        // Cache is bind-mounted and pointed at by RESTIC_CACHE_DIR.
        ->and($launch)->toContain("-v '/var/tmp/stratum/restic-cache':'/cache':rw")
        ->and($launch)->toContain("-e RESTIC_CACHE_DIR='/cache'");

    // Raw read is capped by browse_max_output_bytes.
    $logsCmd = collect($executed)->first(
        fn ($c) => str_starts_with($c, 'docker logs') && str_contains($c, 'stratum-restic-ls-')
    );

    expect($logsCmd)->toBeString()
        ->and($logsCmd)->toContain('2>&1 | head -c 2097152');
});

it('caps entries at browse_max_entries and reports truncated', function (): void {
    configureListDirectory(maxEntries: 2);

    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed, ['ls_logs' => LIST_DIRECTORY_LS_FIXTURE]);

    $result = (new ResticWrapper($executor))->listDirectory($server, 'a08a0e4a', '/data', listDirectoryEnv());

    expect($result['truncated'])->toBeTrue()
        ->and($result['entries'])->toHaveCount(2)
        ->and(array_column($result['entries'], 'path'))->toBe(['/data/file.txt', '/data/dir1']);
});

it('maps a repository-lock failure to ResticRepositoryBusyException without leaking credentials', function (string $lockStderr): void {
    configureListDirectory();

    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed, [
        'ls_state_stopped' => '{"Running":false,"ExitCode":11}',
        'ls_logs' => $lockStderr,
    ]);

    $thrown = null;

    try {
        (new ResticWrapper($executor))->listDirectory($server, 'a08a0e4a', '/data', listDirectoryEnv());
    } catch (ResticRepositoryBusyException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ResticRepositoryBusyException::class);

    $message = (string) $thrown?->getMessage();

    foreach (listDirectoryFixtureSecrets() as $secret) {
        expect($message)->not->toContain($secret);
    }
})->with([
    // T1-verified restic 0.19.1 output (docker run restic/restic ls on a repo
    // held exclusively by a paused `prune`).
    'restic 0.19.1 exclusive lock' => '{"message_type":"exit_error","code":11,"message":"unable to create lock in backend: repository is already locked exclusively by PID 1 on deadbeef by root (UID 0, GID 0)\\nlock was created at 2026-10-14 14:10:59 (854.593339ms ago)\\nstorage ID ac431e3d\\nthe `unlock` command can be used to remove stale locks"}',
    'older backend lock exists' => "Fatal: unable to create lock in backend: lock on backend already exists\n",
]);

it('kills the ls container and throws a friendly timeout error carrying no raw stderr', function (): void {
    configureListDirectory(timeoutSeconds: 1, pollIntervalMs: 5);

    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed, [
        // Never stops → the poll loop runs out the budget.
        'ls_state_running' => '{"Running":true,"ExitCode":0}',
        'ls_state_stopped' => '{"Running":true,"ExitCode":0}',
        'ls_logs' => 'raw stderr that must not leak fixture-restic-password',
    ]);

    try {
        (new ResticWrapper($executor))->listDirectory($server, 'a08a0e4a', '/data', listDirectoryEnv());
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('restic ls timed out after 1s');

        foreach (listDirectoryFixtureSecrets() as $secret) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }

    // The probe killed the container on timeout and finally cleaned it up.
    expect(collect($executed)->contains(
        fn ($c) => str_contains($c, 'docker kill') && str_contains($c, 'stratum-restic-ls-')
    ))->toBeTrue()
        ->and(collect($executed)->contains(
            fn ($c) => str_contains($c, 'docker rm -f stratum-restic-ls-')
        ))->toBeTrue();
});

it('refuses a blank snapshot id before any host command', function (): void {
    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed);

    expect(fn () => (new ResticWrapper($executor))->listDirectory($server, "  \t ", '/data', listDirectoryEnv()))
        ->toThrow(InvalidArgumentException::class);

    expect($executed)->toBeEmpty();
});

it('reports a generic ls failure with a redacted tail and never the credential value', function (): void {
    configureListDirectory();

    $server = Server::factory()->create();
    $executed = [];
    $executor = cannedListDirectoryExecutor($executed, [
        'ls_state_stopped' => '{"Running":false,"ExitCode":1}',
        // A shell/docker error that repeats the command line must still be redacted.
        'ls_logs' => "Fatal: unable to open repository\n"
            ."docker run -d -e RESTIC_PASSWORD='fixture-restic-password' -e AWS_SECRET_ACCESS_KEY='fixture-aws-secret' restic/restic ls 'a08a0e4a' '/data' --json\n",
    ]);

    try {
        (new ResticWrapper($executor))->listDirectory($server, 'a08a0e4a', '/data', listDirectoryEnv());
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e)->not->toBeInstanceOf(ResticRepositoryBusyException::class)
            ->and($e->getMessage())->toContain('restic ls failed with exit code 1');

        foreach (listDirectoryFixtureSecrets() as $secret) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }
});
