<?php

use App\Models\Server;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Restore\ControlPlaneResticBrowser;
use App\Services\Restore\ResticProcessResult;
use App\Services\Restore\ResticProcessRunner;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;

uses()->group('restore');

function controlPlaneResticBrowserLsFixture(): string
{
    return <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611507,"message_type":"node","struct_type":"node"}
JSON;
}

function controlPlaneResticBrowserSnapshotFixture(): string
{
    return <<<'JSON'
[{"time":"2026-10-14T13:03:15.566626164Z","paths":["/srv/jellyfin","/var/tmp/stratum/1/2/dumps"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}]
JSON;
}

function controlPlaneResticBrowserEnv(): array
{
    return [
        'RESTIC_REPOSITORY' => 's3:test-bucket/repo',
        'RESTIC_PASSWORD' => 'fixture-restic-password',
        'AWS_ACCESS_KEY_ID' => 'AKIAFIXTUREACCESSKEY',
        'AWS_SECRET_ACCESS_KEY' => 'fixture-aws-secret',
        'B2_ACCOUNT_KEY' => 'fixture-b2-key',
    ];
}

function controlPlaneResticBrowserFixtureSecrets(): array
{
    return ['fixture-restic-password', 'fixture-aws-secret', 'fixture-b2-key'];
}

function configureControlPlane(int $timeoutSeconds = 30, int $maxEntries = 1000): void
{
    Config::set([
        'restore.browse_timeout_seconds' => $timeoutSeconds,
        'restore.browse_max_entries' => $maxEntries,
    ]);
}

/**
 * Canned ResticProcessRunner for testing.
 *
 * @param  list<array{args: list<string>, env: array<string, string>}>  $executedCalls
 * @param  array<string, mixed>  $overrides
 */
function cannedProcessRunner(array &$executedCalls, array $overrides = []): ResticProcessRunner
{
    $config = array_merge([
        'ls_result' => new ResticProcessResult(0, controlPlaneResticBrowserLsFixture(), ''),
        'snapshots_result' => new ResticProcessResult(0, controlPlaneResticBrowserSnapshotFixture(), ''),
    ], $overrides);

    return Mockery::mock(ResticProcessRunner::class, function ($mock) use ($config, &$executedCalls) {
        $mock->shouldReceive('run')
            ->andReturnUsing(function (array $args, array $env, int $timeout) use ($config, &$executedCalls) {
                $executedCalls[] = ['args' => $args, 'env' => $env];

                if (in_array('ls', $args)) {
                    return $config['ls_result'];
                }
                if (in_array('snapshots', $args)) {
                    return $config['snapshots_result'];
                }

                throw new RuntimeException('Unexpected command: '.implode(' ', $args));
            });
    });
}

function makeCannedRunner(array $overrides = []): ResticProcessRunner
{
    $config = array_merge([
        'ls_result' => new ResticProcessResult(0, controlPlaneResticBrowserLsFixture(), ''),
        'snapshots_result' => new ResticProcessResult(0, controlPlaneResticBrowserSnapshotFixture(), ''),
    ], $overrides);

    return Mockery::mock(ResticProcessRunner::class, function ($mock) use ($config) {
        $mock->shouldReceive('run')
            ->andReturnUsing(function (array $args, array $env, int $timeout) use ($config) {
                if (in_array('ls', $args)) {
                    return $config['ls_result'];
                }
                if (in_array('snapshots', $args)) {
                    return $config['snapshots_result'];
                }

                throw new RuntimeException('Unexpected command: '.implode(' ', $args));
            });
    });
}

beforeEach(function (): void {
    configureControlPlane();
    $this->server = Server::factory()->create();
});

it('listDirectory runs restic with --no-lock, -r, snapshot, dir, --json and returns parsed entries', function (): void {
    $executedCalls = [];
    $runner = cannedProcessRunner($executedCalls);
    $browser = new ControlPlaneResticBrowser($runner);

    $result = $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());

    expect($result['truncated'])->toBeFalse()
        ->and(array_column($result['entries'], 'path'))->toBe(['/data/file.txt', '/data/dir1', '/data/dir2'])
        ->and($result['entries'][0])->toMatchArray([
            'name' => 'file.txt',
            'type' => 'file',
            'size' => 10,
            'mtime' => '2026-10-07T22:54:29.074790526Z',
        ]);

    // Assert full arg array passed to runner
    $lsCall = collect($executedCalls)->first(fn (array $c) => in_array('ls', $c['args']));
    expect($lsCall['args'])->toBe([
        '--no-lock',
        '-r', 's3:test-bucket/repo',
        'ls', 'a08a0e4a', '/data',
        '--json',
    ]);

    // Credentials never appear in args passed to the runner seam (env-only)
    foreach ($lsCall['args'] as $arg) {
        foreach (controlPlaneResticBrowserFixtureSecrets() as $secret) {
            expect($arg)->not->toContain($secret);
        }
    }
});

it('snapshotRoots runs restic with --no-lock, -r, snapshot, --json and returns parsed paths', function (): void {
    $executedCalls = [];
    $runner = cannedProcessRunner($executedCalls);
    $browser = new ControlPlaneResticBrowser($runner);

    $roots = $browser->snapshotRoots($this->server, 'a08a0e4a', controlPlaneResticBrowserEnv());

    expect($roots)->toBe(['/srv/jellyfin', '/var/tmp/stratum/1/2/dumps']);

    $snapCall = collect($executedCalls)->first(fn (array $c) => in_array('snapshots', $c['args']));
    expect($snapCall['args'])->toBe([
        '--no-lock',
        '-r', 's3:test-bucket/repo',
        'snapshots', 'a08a0e4a',
        '--json',
    ]);

    // Credentials never appear in args passed to the runner seam (env-only)
    foreach ($snapCall['args'] as $arg) {
        foreach (controlPlaneResticBrowserFixtureSecrets() as $secret) {
            expect($arg)->not->toContain($secret);
        }
    }
});

it('maps repository lock contention stderr to ResticRepositoryBusyException', function (string $lockStderr): void {
    configureControlPlane();

    $runner = makeCannedRunner([
        'ls_result' => new ResticProcessResult(11, '', $lockStderr),
    ]);
    $browser = new ControlPlaneResticBrowser($runner);

    $thrown = null;
    try {
        $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());
    } catch (ResticRepositoryBusyException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ResticRepositoryBusyException::class);

    $message = (string) $thrown?->getMessage();
    foreach (controlPlaneResticBrowserFixtureSecrets() as $secret) {
        expect($message)->not->toContain($secret);
    }
})->with([
    'restic 0.19.1 exclusive lock' => '{"message_type":"exit_error","code":11,"message":"unable to create lock in backend: repository is already locked exclusively by PID 1 on deadbeef by root (UID 0, GID 0)\nlock was created at 2026-10-14 14:10:59 (854.593339ms ago)\nstorage ID ac431e3d\nthe `unlock` command can be used to remove stale locks"}',
    'older backend lock exists' => "Fatal: unable to create lock in backend: lock on backend already exists\n",
    'Is there another process hint' => "Fatal: Is there another process using the repository?\n",
]);

it('maps timeout to RuntimeException containing "timed out"', function (): void {
    configureControlPlane(timeoutSeconds: 1);

    $runner = makeCannedRunner([
        'ls_result' => ResticProcessResult::timeout('', 'raw stderr that must not leak'),
    ]);
    $browser = new ControlPlaneResticBrowser($runner);

    try {
        $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('timed out')
            ->and($e->getMessage())->toBe('restic ls timed out after 1s');

        foreach (controlPlaneResticBrowserFixtureSecrets() as $secret) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }
});

it('reports a generic ls failure with a redacted tail and never the credential value', function (): void {
    configureControlPlane();

    $runner = makeCannedRunner([
        'ls_result' => new ResticProcessResult(1, '', "Fatal: unable to open repository\nrestic --password=fixture-restic-password ls 'a08a0e4a' '/data' --json\n"),
    ]);
    $browser = new ControlPlaneResticBrowser($runner);

    try {
        $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e)->not->toBeInstanceOf(ResticRepositoryBusyException::class)
            ->and($e->getMessage())->toContain('restic ls failed with exit code 1');

        foreach (controlPlaneResticBrowserFixtureSecrets() as $secret) {
            expect($e->getMessage())->not->toContain($secret);
        }
    }
});

it('throws when RESTIC_REPOSITORY is missing from env', function (): void {
    configureControlPlane();

    $runner = makeCannedRunner([]);
    $browser = new ControlPlaneResticBrowser($runner);

    expect(fn () => $browser->listDirectory($this->server, 'a08a0e4a', '/data', []))
        ->toThrow(RuntimeException::class, 'RESTIC_REPOSITORY not set in environment');
});

it('caps entries at browse_max_entries and reports truncated via ResticLsParser', function (): void {
    configureControlPlane(maxEntries: 2);

    $executedCalls = [];
    $runner = cannedProcessRunner($executedCalls);
    $browser = new ControlPlaneResticBrowser($runner);

    $result = $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());

    expect($result['truncated'])->toBeTrue()
        ->and($result['entries'])->toHaveCount(2)
        ->and(array_column($result['entries'], 'path'))->toBe(['/data/file.txt', '/data/dir1']);
});

describe('RESTIC_CACHE_DIR handling', function (): void {
    beforeEach(function (): void {
        configureControlPlane();
        $this->server = Server::factory()->create();
    });

    it('listDirectory passes RESTIC_CACHE_DIR from config in the runner env', function (): void {
        $cacheDir = sys_get_temp_dir().'/stratum-test-cache-'.bin2hex(random_bytes(8));
        Config::set('restore.browse_cache_dir', $cacheDir);

        $executedCalls = [];
        $runner = cannedProcessRunner($executedCalls);
        $browser = new ControlPlaneResticBrowser($runner);

        $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());

        $lsCall = collect($executedCalls)->first(fn (array $c) => in_array('ls', $c['args']));
        expect($lsCall['env'])->toHaveKey('RESTIC_CACHE_DIR')
            ->and($lsCall['env']['RESTIC_CACHE_DIR'])->toBe($cacheDir);
    });

    it('snapshotRoots passes RESTIC_CACHE_DIR from config in the runner env', function (): void {
        $cacheDir = sys_get_temp_dir().'/stratum-test-cache-'.bin2hex(random_bytes(8));
        Config::set('restore.browse_cache_dir', $cacheDir);

        $executedCalls = [];
        $runner = cannedProcessRunner($executedCalls);
        $browser = new ControlPlaneResticBrowser($runner);

        $browser->snapshotRoots($this->server, 'a08a0e4a', controlPlaneResticBrowserEnv());

        $snapCall = collect($executedCalls)->first(fn (array $c) => in_array('snapshots', $c['args']));
        expect($snapCall['env'])->toHaveKey('RESTIC_CACHE_DIR')
            ->and($snapCall['env']['RESTIC_CACHE_DIR'])->toBe($cacheDir);
    });

    it('creates the cache directory if it does not exist before calling the runner', function (): void {
        $cacheDir = sys_get_temp_dir().'/stratum-test-cache-'.bin2hex(random_bytes(8));
        Config::set('restore.browse_cache_dir', $cacheDir);

        // Ensure it doesn't exist
        if (File::exists($cacheDir)) {
            File::deleteDirectory($cacheDir);
        }
        expect(File::exists($cacheDir))->toBeFalse();

        $executedCalls = [];
        $runner = cannedProcessRunner($executedCalls);
        $browser = new ControlPlaneResticBrowser($runner);

        $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());

        // Directory should now exist and be writable
        expect(File::exists($cacheDir))->toBeTrue()
            ->and(File::isDirectory($cacheDir))->toBeTrue()
            ->and(is_writable($cacheDir))->toBeTrue()
            // Runner should have been called
            ->and($executedCalls)->toHaveCount(1);

        // Cleanup
        File::deleteDirectory($cacheDir);
    });

    it('fails closed with RuntimeException if cache directory cannot be created (parent unwritable)', function (): void {
        $baseDir = sys_get_temp_dir().'/stratum-test-unwritable-'.bin2hex(random_bytes(4));
        $cacheDir = $baseDir.'/cache';
        Config::set('restore.browse_cache_dir', $cacheDir);

        // Create base dir and make it unwritable
        File::makeDirectory($baseDir, 0500, true);
        expect(is_writable($baseDir))->toBeFalse();

        $executedCalls = [];
        $runner = cannedProcessRunner($executedCalls);
        $browser = new ControlPlaneResticBrowser($runner);

        try {
            $browser->listDirectory($this->server, 'a08a0e4a', '/data', controlPlaneResticBrowserEnv());
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('Control-plane restic cache directory could not be prepared')
                ->and($e->getMessage())->toContain($cacheDir)
                // Runner should NOT have been called
                ->and($executedCalls)->toHaveCount(0);
        } finally {
            // Restore permissions for cleanup
            @chmod($baseDir, 0755);
            File::deleteDirectory($baseDir);
        }
    });
});
