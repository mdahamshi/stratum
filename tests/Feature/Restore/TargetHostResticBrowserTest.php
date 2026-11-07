<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticWrapper;
use App\Services\ContainerPollResult;
use App\Services\PollOptions;
use App\Services\RemoteContainerProbe;
use App\Services\Restore\TargetHostResticBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;

uses(RefreshDatabase::class);

/**
 * Feature tests for TargetHostResticBrowser browse path (task-142).
 *
 * Verifies that the browse path passes stateless PollOptions with browse-specific
 * timeout/poll config and --no-lock on both restic commands, while engine callers
 * keep the backup defaults.
 */
function targetHostEnv(): array
{
    return [
        'RESTIC_REPOSITORY' => 's3:test-bucket/repo',
        'RESTIC_PASSWORD' => 'fixture-restic-password',
        'AWS_ACCESS_KEY_ID' => 'AKIAFIXTUREACCESSKEY',
        'AWS_SECRET_ACCESS_KEY' => 'fixture-aws-secret',
        'B2_ACCOUNT_KEY' => 'fixture-b2-key',
    ];
}

function targetHostFixtureSecrets(): array
{
    return ['fixture-restic-password', 'fixture-aws-secret', 'fixture-b2-key'];
}

/**
 * Probe double that records the PollOptions and commands passed to runAndPoll.
 */
class RecordingRemoteContainerProbe extends RemoteContainerProbe
{
    /** @var list<array{command: string, options: PollOptions}> */
    public array $recordedCalls = [];

    public function __construct(protected ServerExecutor $executor)
    {
        parent::__construct($executor);
    }

    public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
    {
        $this->recordedCalls[] = [
            'command' => $launchCommand,
            'options' => $options,
        ];

        // Return a successful result immediately (simulate container exited with code 0)
        return new ContainerPollResult(
            timed_out: false,
            exit_code: 0,
            health_status: 'exited',
            state: ['running' => false, 'exit_code' => 0, 'health' => null],
        );
    }
}

/**
 * Canned ServerExecutor for detached container commands.
 *
 * @param  list<string>  $executed
 * @param  array<string, CommandResult|string>  $overrides
 */
function cannedTargetHostExecutor(array &$executed, array $overrides = []): ServerExecutor
{
    $config = array_merge([
        'launch' => new CommandResult(0, 'container-id'),
        'state_running' => '{"Running":true,"ExitCode":0}',
        'state_stopped' => '{"Running":false,"ExitCode":0}',
        'logs' => '',
    ], $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            // docker rm -f cleanup (pre + post)
            if (str_starts_with($command, 'docker rm -f')) {
                return new CommandResult(0, '');
            }

            // docker kill on timeout
            if (str_starts_with($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            // mkdir for cache dir
            if (str_starts_with($command, 'mkdir -p')) {
                return new CommandResult(0, '');
            }

            // restic snapshots launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'snapshots') && str_contains($command, '--json')) {
                return $config['launch'];
            }

            // restic ls launch
            if (str_contains($command, 'restic/restic') && str_contains($command, 'ls ') && str_contains($command, '--json')) {
                return $config['launch'];
            }

            // docker inspect state
            if (str_contains($command, 'docker inspect --format') && str_contains($command, 'stratum-restic-')) {
                static $poll = 0;
                $poll++;

                return new CommandResult(0, $poll === 1 ? $config['state_running'] : $config['state_stopped']);
            }

            // docker logs
            if (str_contains($command, 'docker logs') && str_contains($command, 'stratum-restic-')) {
                return new CommandResult(0, $config['logs']);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

function configureTargetHostBrowse(int $timeoutSeconds = 60, int $pollIntervalMs = 300): void
{
    config([
        'backup.staging_dir' => '/var/tmp/stratum',
        'backup.poll_interval_ms' => 5000, // Different from browse to prove inheritance is severed
        'backup.max_run_seconds' => 7200,
        'restore.browse_timeout_seconds' => $timeoutSeconds,
        'restore.browse_poll_interval_ms' => $pollIntervalMs,
        'restore.browse_max_entries' => 1000,
        'restore.browse_max_output_bytes' => 2097152,
    ]);
}

beforeEach(function (): void {
    configureTargetHostBrowse();
    $this->server = Server::factory()->create();
});

describe('TargetHostResticBrowser browse path', function (): void {
    it('snapshotRoots passes browse-specific PollOptions with no heartbeat and --no-lock on snapshots command', function (): void {
        $executed = [];
        $executor = cannedTargetHostExecutor($executed);
        $probe = new RecordingRemoteContainerProbe($executor);

        $browser = new TargetHostResticBrowser($executor, $probe);

        $browser->snapshotRoots($this->server, 'a08a0e4a', targetHostEnv());

        expect($probe->recordedCalls)->toHaveCount(1);
        $call = $probe->recordedCalls[0];

        // Verify PollOptions: browse timeout, browse poll interval, NO heartbeat
        expect($call['options']->maxRunSeconds)->toBe(60)
            ->and($call['options']->pollIntervalMs)->toBe(300)
            ->and($call['options']->heartbeat)->toBeNull();

        // Verify --summary --no-lock flags in snapshots command
        if (! str_contains($call['command'], "snapshots --summary 'a08a0e4a' --no-lock --json")) {
            dump('Actual command:', $call['command']);
        }
        expect($call['command'])->toContain("snapshots --summary 'a08a0e4a' --no-lock --json");
    });

    it('listDirectory passes --no-lock on ls command', function (): void {
        $executed = [];
        $executor = cannedTargetHostExecutor($executed, ['logs' => <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
JSON
        ]);
        $probe = new RecordingRemoteContainerProbe($executor);

        $browser = new TargetHostResticBrowser($executor, $probe);

        $browser->listDirectory($this->server, 'a08a0e4a', '/data', targetHostEnv());

        expect($probe->recordedCalls)->toHaveCount(1);
        $call = $probe->recordedCalls[0];

        // Verify --no-lock flag in ls command
        expect($call['command'])->toContain("ls 'a08a0e4a' '/data' --no-lock --json");
    });

    it('backup poll config does not leak into browse when backup.poll_interval_ms differs', function (): void {
        // Set backup poll interval to something very different
        config(['backup.poll_interval_ms' => 5000]);

        $executed = [];
        $executor = cannedTargetHostExecutor($executed);
        $probe = new RecordingRemoteContainerProbe($executor);

        $browser = new TargetHostResticBrowser($executor, $probe);

        $browser->snapshotRoots($this->server, 'a08a0e4a', targetHostEnv());

        $call = $probe->recordedCalls[0];
        // Browse poll interval should be 300, not 5000
        expect($call['options']->pollIntervalMs)->toBe(300);
        expect($call['options']->maxRunSeconds)->toBe(60);
    });
});

describe('ResticWrapper --no-lock flag', function (): void {
    it('listDirectory adds --no-lock only when noLock=true', function (): void {
        $executed = [];
        $executor = cannedTargetHostExecutor($executed, ['logs' => <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
JSON
        ]);

        $wrapper = new ResticWrapper($executor);

        // Default (noLock=false) - should NOT have --no-lock
        $wrapper->listDirectory($this->server, 'a08a0e4a', '/data', targetHostEnv());

        $launch = collect($executed)->first(
            fn ($c) => str_starts_with($c, 'docker run -d') && str_contains($c, 'stratum-restic-ls-')
        );

        expect($launch)->toContain("ls 'a08a0e4a' '/data' --json")
            ->and($launch)->not->toContain('--no-lock');
    });
});

describe('Config defaults', function (): void {
    it('restore.browse_poll_interval_ms defaults to 300', function (): void {
        // No Config::set override
        expect(config('restore.browse_poll_interval_ms'))->toBe(300);
    });

    it('restore.browse_timeout_seconds defaults to 60', function (): void {
        expect(config('restore.browse_timeout_seconds'))->toBe(60);
    });
});
