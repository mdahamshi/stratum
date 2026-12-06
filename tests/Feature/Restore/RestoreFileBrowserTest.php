<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Livewire\Restore\FileBrowser;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\ResticLsParser;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Restore\SnapshotBrowser;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses()->group('restore');

/**
 * T1-verified `restic ls --json <snapshot> /data` output (copied from
 * tests/Feature/Restore/ResticWrapperListDirectoryTest.php): snapshot header +
 * requested dir node + three direct children (one file, two dirs).
 */
function fileBrowserFileBrowserLsFixture(): string
{
    return <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611507,"message_type":"node","struct_type":"node"}
JSON;
}

/**
 * Empty directory: snapshot header + the requested dir node, no children.
 */
function fileBrowserFileBrowserEmptyFixture(): string
{
    return <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","paths":["/data"],"message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","message_type":"node","struct_type":"node"}
JSON;
}

/**
 * Canned ServerExecutor covering the browse command surface: `restic snapshots`
 * (for the snapshot roots) and `restic ls` (for a listing), both through the
 * detached-container poll idiom, plus the cache-dir pre-create and cleanup.
 *
 * @param  list<string>  $executed
 * @param  array<string, string>  $overrides
 */
function cannedBrowseExecutor(array &$executed, array $overrides = []): ServerExecutor
{
    $snapshotPaths = $overrides['snapshot_paths'] ?? ['/data'];
    $snapshotLogs = $overrides['snapshot_logs'] ?? json_encode([['id' => 'abc123', 'paths' => $snapshotPaths]]);
    $lsLogs = $overrides['ls_logs'] ?? '';
    $lsStopped = $overrides['ls_stopped'] ?? '{"Running":false,"ExitCode":0}';

    $snapPoll = 0;
    $lsPoll = 0;

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed, $snapshotLogs, $lsLogs, $lsStopped, &$snapPoll, &$lsPoll): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker rm -f') || str_starts_with($command, 'docker kill')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'stratum-restic-snap-')) {
                if (str_contains($command, 'docker run -d')) {
                    return new CommandResult(0, 'snap-container-id');
                }

                if (str_contains($command, 'docker inspect')) {
                    $snapPoll++;

                    return new CommandResult(0, $snapPoll === 1 ? '{"Running":true,"ExitCode":0}' : '{"Running":false,"ExitCode":0}');
                }

                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, $snapshotLogs);
                }
            }

            if (str_contains($command, 'stratum-restic-ls-')) {
                if (str_contains($command, 'docker run -d')) {
                    return new CommandResult(0, 'ls-container-id');
                }

                if (str_contains($command, 'docker inspect')) {
                    $lsPoll++;

                    return new CommandResult(0, $lsPoll === 1 ? '{"Running":true,"ExitCode":0}' : $lsStopped);
                }

                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, $lsLogs);
                }
            }

            throw new RuntimeException("Unexpected browse command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Mount the browser bound to the given fixtures and a canned executor.
 *
 * @param  list<string>  $executed
 * @param  array<string, string>  $overrides
 */
function browseComponent(Server $server, Backup $backup, array &$executed, array $overrides = []): Testable
{
    app()->instance(ServerExecutor::class, cannedBrowseExecutor($executed, $overrides));

    return Livewire::test(FileBrowser::class, [
        'serverId' => $server->id,
        'backupId' => $backup->id,
    ]);
}

/**
 * @param  list<string>  $executed
 */
function browseLsExecuted(array $executed): bool
{
    foreach ($executed as $command) {
        if (str_contains($command, 'restic/restic') && str_contains($command, ' ls ')) {
            return true;
        }
    }

    return false;
}

beforeEach(function (): void {
    Config::set([
        'backup.staging_dir' => '/var/tmp/stratum',
        'backup.poll_interval_ms' => 1,
        'restore.browse_poll_interval_ms' => 1,
        'restore.browse_timeout_seconds' => 30,
        'restore.browse_max_entries' => 1000,
        'restore.browse_max_output_bytes' => 2097152,
        'restore.browse_max_selected' => 50,
        'restore.browse_runtime' => 'target',
    ]);

    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Home']);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);
    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'abc123',
    ]);

    $this->actingAs($this->user);
});

it('forbids a non-owner with a 403 before any host command', function (): void {
    $intruder = User::factory()->create();
    $this->actingAs($intruder);

    $executed = [];

    Livewire::test(FileBrowser::class, [
        'serverId' => $this->server->id,
        'backupId' => $this->backup->id,
    ])
        ->call('browseDirectory', '/')
        ->assertForbidden();

    expect($executed)->toBeEmpty();
});

it('fails closed on a forged directory with no listDirectory execution', function (string $forged): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', $forged);

    expect($component->get('error'))->not->toBeNull()
        ->and($component->get('listing')['entries'])->toBeEmpty()
        ->and(browseLsExecuted($executed))->toBeFalse();
})->with([
    'relative path' => 'data',
    'dot-dot segment' => '/data/../etc',
    'outside snapshot roots' => '/etc',
]);

it('refuses an over-cap per-path selection server-side and shows a message', function (): void {
    Config::set('restore.browse_max_selected', 1);

    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');
    $component->call('toggleSelection', '/data/file.txt');
    $component->call('toggleSelection', '/data/dir1');

    expect($component->get('selectedPaths'))->toBe(['/data/file.txt']);
    $component->assertDispatched('toast', variant: 'error');
});

it('refuses a select-all that would breach the cap instead of trimming it', function (): void {
    Config::set('restore.browse_max_selected', 2);

    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');
    $component->call('toggleSelectAll');

    expect($component->get('selectedPaths'))->toBe([]);
    $component->assertDispatched('toast', variant: 'error');
});

it('keeps selections across directories, summaries them, and clears on demand', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');
    $component->call('toggleSelection', '/data/file.txt');
    $component->call('browseDirectory', '/data/dir1');
    $component->call('toggleSelection', '/data/dir1');

    expect($component->get('selectedPaths'))->toBe(['/data/file.txt', '/data/dir1']);
    $component->assertSee('2 paths selected');

    $component->call('clearSelection');

    expect($component->get('selectedPaths'))->toBe([]);
});

it('renders the truncated notice when the listing is cut at the cap', function (): void {
    Config::set('restore.browse_max_entries', 2);

    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    expect($component->get('listing')['truncated'])->toBeTrue()
        ->and($component->get('listing')['entries'])->toHaveCount(2);

    $component->assertSee('Listing truncated');
});

it('renders the empty state for an empty directory (distinct from an error)', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserEmptyFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    expect($component->get('listing')['entries'])->toBeEmpty()
        ->and($component->get('hasListed'))->toBeTrue()
        ->and($component->get('error'))->toBeNull();

    $component->assertSee('This directory is empty');
});

it('renders directories with the null sigma and files with their size', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    $fileEntry = collect($component->get('listing')['entries'])->firstWhere('type', 'file');
    $dirEntry = collect($component->get('listing')['entries'])->firstWhere('type', 'dir');

    expect($fileEntry['size'])->toBe(10)
        ->and($dirEntry['size'])->toBeNull()
        ->and($component->instance()->formatSize($dirEntry['size']))->toBe('—')
        ->and($component->instance()->formatSize(1536))->toBe('1.5 KB');

    $component->assertSee('—')
        ->assertDontSee('0 B');
});

it('shows a friendly busy toast when the repository is locked', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_stopped' => '{"Running":false,"ExitCode":11}',
        'ls_logs' => '{"message_type":"exit_error","code":11,"message":"unable to create lock in backend: repository is already locked exclusively by PID 1 on deadbeef by root (UID 0, GID 0)"}',
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertDispatched('toast', variant: 'error', text: 'Repository busy — try again shortly');
    expect($component->get('error'))->toBeNull();
});

it('shows a friendly timeout toast when the listing exceeds the browse budget', function (): void {
    Config::set('restore.browse_timeout_seconds', 1);

    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        // Never stops → the poll loop runs out the browse budget.
        'ls_stopped' => '{"Running":true,"ExitCode":0}',
        'ls_logs' => '',
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertDispatched('toast', variant: 'error', text: 'Listing timed out — please try again');
});

// ---------------------------------------------------------------------------
// control_plane mode tests — bind a canned SnapshotBrowser and assert ZERO
// ServerExecutor::execute invocations.
// ---------------------------------------------------------------------------

function fileBrowserControlPlaneLsFixture(): string
{
    return <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611507,"message_type":"node","struct_type":"node"}
JSON;
}

function fileBrowserControlPlaneSnapshotFixture(): string
{
    return <<<'JSON'
[{"time":"2026-10-14T13:03:15.566626164Z","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}]
JSON;
}

function fileBrowserControlPlaneBusyFixture(): string
{
    return '{"message_type":"exit_error","code":11,"message":"unable to create lock in backend: repository is already locked exclusively by PID 1 on deadbeef by root (UID 0, GID 0)"}';
}

/**
 * Canned SnapshotBrowser for control_plane mode tests.
 *
 * @param  list<string>  $browserCalls  Records method calls for assertion
 * @param  array<string, mixed>  $overrides
 */
function cannedControlPlaneBrowser(array &$browserCalls, array $overrides = []): SnapshotBrowser
{
    $config = array_merge([
        'list_result' => ResticLsParser::parseListing(fileBrowserControlPlaneLsFixture(), '/data', 1000),
        'roots_result' => ['/data'],
        'list_exception' => null,
        'roots_exception' => null,
    ], $overrides);

    return Mockery::mock(SnapshotBrowser::class, function ($mock) use ($config, &$browserCalls) {
        $mock->shouldReceive('listDirectory')
            ->andReturnUsing(function ($server, $snapshotId, $dir, $env) use ($config, &$browserCalls) {
                $browserCalls[] = ['listDirectory', $server, $snapshotId, $dir, $env];
                if ($config['list_exception'] !== null) {
                    throw $config['list_exception'];
                }

                return $config['list_result'];
            });

        $mock->shouldReceive('snapshotRoots')
            ->andReturnUsing(function ($server, $snapshotId, $env) use ($config, &$browserCalls) {
                $browserCalls[] = ['snapshotRoots', $server, $snapshotId, $env];
                if ($config['roots_exception'] !== null) {
                    throw $config['roots_exception'];
                }

                return $config['roots_result'];
            });
    });
}

/**
 * Mount the browser in control_plane mode with a canned SnapshotBrowser.
 *
 * @param  list<string>  $browserCalls
 * @param  array<string, mixed>  $overrides
 */
function browseComponentControlPlane(Server $server, Backup $backup, array &$browserCalls, array $overrides = []): Testable
{
    Config::set('restore.browse_runtime', 'control_plane');
    app()->instance(SnapshotBrowser::class, cannedControlPlaneBrowser($browserCalls, $overrides));

    // Ensure ServerExecutor is NOT called by binding a spy that fails if used
    $executed = [];
    app()->instance(ServerExecutor::class, Mockery::mock(ServerExecutor::class, function ($mock) use (&$executed) {
        $mock->shouldReceive('execute')
            ->andReturnUsing(function ($server, $command) use (&$executed) {
                $executed[] = $command;
                throw new RuntimeException("ServerExecutor::execute MUST NOT be called in control_plane mode: {$command}");
            });
        $mock->shouldReceive('disconnect')->zeroOrMoreTimes();
    }));

    return Livewire::test(FileBrowser::class, [
        'serverId' => $server->id,
        'backupId' => $backup->id,
    ]);
}

it('control_plane: browseDirectory renders expected entries with ZERO ServerExecutor::execute calls', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls);

    $component->call('browseDirectory', '/data');

    expect($component->get('listing')['entries'])->toHaveCount(3)
        ->and(array_column($component->get('listing')['entries'], 'path'))
        ->toBe(['/data/file.txt', '/data/dir1', '/data/dir2'])
        ->and($component->get('listing')['truncated'])->toBeFalse()
        ->and($component->get('hasListed'))->toBeTrue()
        ->and($component->get('error'))->toBeNull();

    // Assert the browser was called correctly (roots() calls snapshotRoots, then browseDirectory calls listDirectory)
    expect($browserCalls)->toHaveCount(2)
        ->and($browserCalls[0][0])->toBe('snapshotRoots')
        ->and($browserCalls[1][0])->toBe('listDirectory')
        ->and($browserCalls[1][2])->toBe('abc123')
        ->and($browserCalls[1][3])->toBe('/data');
});

it('control_plane: roots() returns snapshot roots with ZERO ServerExecutor::execute calls', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls);

    // Access the roots computed property
    $roots = $component->get('roots');

    expect($roots)->toBe(['/data']);

    // Assert the browser was called correctly
    expect($browserCalls)->toHaveCount(1)
        ->and($browserCalls[0][0])->toBe('snapshotRoots')
        ->and($browserCalls[0][2])->toBe('abc123');
});

it('control_plane: shows a friendly busy toast when the repository is locked', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls, [
        'list_exception' => new ResticRepositoryBusyException,
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertDispatched('toast', variant: 'error', text: 'Repository busy — try again shortly');
    expect($component->get('error'))->toBeNull();
});

it('control_plane: shows a friendly timeout toast when the listing times out', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls, [
        'list_exception' => new RuntimeException('restic ls timed out after 30s'),
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertDispatched('toast', variant: 'error', text: 'Listing timed out — please try again');
});

it('locks the whole browse body behind the triple-target root while navigation runs', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls);

    $component->call('browseDirectory', '/data');

    // One wire:target triple scopes the lock to the three navigation actions.
    $component->assertSee('wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"', escape: false);

    // The root container itself dims and blocks pointer events for that triple.
    $component->assertSee('class="w-full relative" wire:loading.class="opacity-50 pointer-events-none"', escape: false);

    // The breadcrumb nav keeps its own disabled-and-dimmed treatment (subsumed by the root lock).
    $component->assertSee('wire:loading.attr="disabled"', escape: false);

    // The inline crumb spinner is gone: the root lock subsumes it.
    $component->assertDontSee('browse-crumb-loading', escape: false);

    // Loading never swaps content out of the DOM.
    $component->assertDontSee('wire:loading.remove', escape: false);
});

it('covers the full body with one frosted scrim and floats a centered chip above it', function (): void {
    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls);

    $component->call('browseDirectory', '/data');

    // The scrim spans the whole browser body, is frosted, and eats clicks instead of
    // letting them fall through to the dimmed content beneath.
    $component->assertSee('data-test="browse-loading-state"', escape: false);
    $component->assertSee('class="absolute inset-0 bg-white/70 dark:bg-zinc-900/70 backdrop-blur-sm pointer-events-auto"', escape: false);

    // Both layers are scoped to the same navigation triple as the root lock.
    $component->assertSee('wire:target="browseDirectory,navigateToBreadcrumb,navigateToRoot"', escape: false);

    // One viewport-centered indicator chip floats above the disabled content: it never
    // swallows clicks, sits above the modal panel, and announces itself politely.
    $component->assertSee('class="fixed inset-0 flex items-center justify-center pointer-events-none z-[99]"', escape: false);
    $component->assertSee('aria-live="polite"', escape: false);
    $component->assertSee('Loading directory…', escape: false);

    // The listing-panel-only wire:target scope is gone.
    $component->assertDontSee('wire:target="browseDirectory"', escape: false);

    // Content stays mounted — no full-swap wire:loading.remove anywhere.
    $component->assertDontSee('wire:loading.remove', escape: false);

    // The old full-swap bordered box classes must be gone
    $component->assertDontSee('rounded-xl border border-zinc-200 bg-white py-16', escape: false);
    $component->assertDontSee('dark:border-zinc-700 dark:bg-zinc-800', escape: false);
});

it('control_plane: logs browse failure with snapshot and directory context when listDirectory throws non-timeout RuntimeException', function (): void {
    Log::spy();

    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls, [
        'list_exception' => new RuntimeException('restic ls failed with exit code 1: Fatal: unable to open repository: repository does not exist'),
    ]);

    $component->call('browseDirectory', '/data');

    Log::shouldHaveReceived('error')
        ->once()
        ->with('FileBrowser: browseDirectory failed', Mockery::on(function (array $context): bool {
            return $context['backup_id'] === $this->backup->id
                && $context['snapshot_id'] === $this->backup->snapshot_id
                && $context['directory'] === '/data'
                && str_contains($context['error'], 'restic ls failed with exit code 1');
        }));
});

it('control_plane: logs roots failure with snapshot context when snapshotRoots throws', function (): void {
    Log::spy();

    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls, [
        'roots_exception' => new RuntimeException('restic ls failed with exit code 1: Fatal: repository does not exist'),
    ]);

    // Access the roots computed property to trigger the exception
    $roots = $component->get('roots');

    Log::shouldHaveReceived('error')
        ->once()
        ->with('FileBrowser: roots failed', Mockery::on(function (array $context): bool {
            return $context['backup_id'] === $this->backup->id
                && $context['snapshot_id'] === $this->backup->snapshot_id
                && str_contains($context['error'], 'restic ls failed with exit code 1');
        }));
});

it('control_plane: logs unexpected Throwable in browseDirectory with context', function (): void {
    Log::spy();

    $browserCalls = [];
    $component = browseComponentControlPlane($this->server, $this->backup, $browserCalls, [
        'list_exception' => new Exception('Some unexpected error'),
    ]);

    $component->call('browseDirectory', '/data');

    Log::shouldHaveReceived('error')
        ->once()
        ->with('FileBrowser: browseDirectory failed', Mockery::on(function (array $context): bool {
            return $context['backup_id'] === $this->backup->id
                && $context['snapshot_id'] === $this->backup->snapshot_id
                && $context['directory'] === '/data'
                && $context['error'] === 'Some unexpected error';
        }));
});

it('caps the listing pane as a scroll region so a long listing does not clip the modal', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertSee('data-test="browse-listing-pane"', escape: false)
        ->assertSee('relative max-h-[55svh] overflow-y-auto md:max-h-[60vh]', escape: false);
});

it('keeps every listing column reachable with a mobile min width and wrapping names', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    $component->assertSee('min-w-[48rem] lg:min-w-full', escape: false)
        ->assertSee('w-[40%]', escape: false)
        ->assertSee('w-32', escape: false)
        ->assertSee('break-all', escape: false);
});

it('pins the trailing Actions cell to the right edge so row actions stay reachable', function (): void {
    $executed = [];
    $component = browseComponent($this->server, $this->backup, $executed, [
        'ls_logs' => fileBrowserFileBrowserLsFixture(),
    ]);

    $component->call('browseDirectory', '/data');

    // The trailing Actions cell pins to the right edge so the row's action stays
    // reachable while the table scrolls horizontally.
    $actionsCell = tableDom($component->html())
        ->query('(//*[@data-test="browse-listing-pane"]//tr[@data-flux-row])[1]/td[last()]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});
