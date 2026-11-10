<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Livewire\Restore\FileBrowser;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use App\Support\ShellQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Task 19g — hostile sweep over the browse/restore surface.
 *
 * Every test drives a REAL production class (ResticWrapper, RestoreRunner,
 * FileBrowser, the restores.create wizard) over a canned ServerExecutor. The
 * executor is the only thing faked: the class under test is never mocked.
 *
 * Enumerated cases (1)–(6) from the task brief live in the file-level comment
 * of the report alongside their red-state demonstrations.
 */
const ADV_RESTIC_PW = 'fixture-restic-password';
const ADV_AWS_SECRET = 'fixture-aws-secret';
const ADV_B2_KEY = 'fixture-b2-key';

const ADV_SNAPSHOT = 'abc123';

/**
 * The browse surface: `restic snapshots` (roots) + `restic ls` (listing),
 * both via the detached-container poll idiom, plus cache-dir pre-create and
 * container cleanup. Mirrors cannedBrowseExecutor in RestoreFileBrowserTest.
 *
 * @param  list<string>  $executed
 * @param  array<string, string>  $overrides
 */
function advBrowseExecutor(array &$executed, array $overrides = []): ServerExecutor
{
    $snapshotLogs = $overrides['snapshot_logs'] ?? json_encode([['id' => ADV_SNAPSHOT, 'paths' => ['/data']]]);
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
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    return $executor;
}

/**
 * The restore surface: snapshots probe → (optional ls) → restore launch →
 * poll → logs → cleanup. Mirrors cannedRestoreExecutor in RestoreRunnerTest.
 *
 * @param  list<string>  $snapshotPaths
 * @param  list<string>  $executed
 * @param  array<string, CommandResult|string>  $overrides
 */
function advRestoreExecutor(array &$executed, array $snapshotPaths, array $overrides = []): ServerExecutor
{
    $config = array_merge([
        'snapshots_logs' => json_encode([['id' => ADV_SNAPSHOT, 'paths' => array_values($snapshotPaths)]]),
        'restore_logs' => 'restore finished',
        'snapshots_state_stopped' => '{"Running":false,"ExitCode":0}',
        'restore_state_stopped' => '{"Running":false,"ExitCode":0}',
        'ls_logs' => '',
        'ls_state_stopped' => '{"Running":false,"ExitCode":0}',
    ], $overrides);

    $snapPoll = 0;
    $restorePoll = 0;
    $lsPoll = 0;

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use (&$executed, $config, &$snapPoll, &$restorePoll, &$lsPoll): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }
            if (str_starts_with($command, 'docker rm -f') || str_contains($command, '--entrypoint rm')) {
                return new CommandResult(0, '');
            }

            if (str_contains($command, 'stratum-restic-snap-')) {
                if (str_contains($command, 'docker run -d')) {
                    return new CommandResult(0, 'snapshots-container-id');
                }
                if (str_contains($command, 'docker inspect')) {
                    $snapPoll++;

                    return new CommandResult(0, $snapPoll === 1 ? '{"Running":true,"ExitCode":0}' : $config['snapshots_state_stopped']);
                }
                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, $config['snapshots_logs']);
                }
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, ' ls ')) {
                return new CommandResult(0, 'ls-container-id');
            }

            if (str_contains($command, 'stratum-restic-ls-')) {
                if (str_contains($command, 'docker inspect')) {
                    $lsPoll++;

                    return new CommandResult(0, $lsPoll === 1 ? '{"Running":true,"ExitCode":0}' : $config['ls_state_stopped']);
                }
                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, $config['ls_logs']);
                }
            }

            if (str_contains($command, 'restic/restic') && str_contains($command, 'restore --json '.ADV_SNAPSHOT)) {
                return new CommandResult(0, 'restore-container-id');
            }

            if (str_contains($command, 'stratum-restic-restore-')) {
                if (str_contains($command, 'docker inspect')) {
                    $restorePoll++;

                    return new CommandResult(0, $restorePoll === 1 ? '{"Running":true,"ExitCode":0}' : $config['restore_state_stopped']);
                }
                if (str_contains($command, 'docker logs')) {
                    return new CommandResult(0, $config['restore_logs']);
                }
            }

            throw new RuntimeException("Unexpected restore command: {$command}");
        });
    $executor->shouldReceive('disconnect')->zeroOrMoreTimes();

    return $executor;
}

function advMakeRunner(ServerExecutor $executor): RestoreRunner
{
    $fakeRootTree = new RootTree($executor);

    return new RestoreRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreTreeRetention($executor, $fakeRootTree),
        app(AuditLogger::class),
    );
}

function advBrowseConfiguration(): void
{
    Config::set([
        'backup.staging_dir' => '/var/tmp/stratum',
        'restore.browse_timeout_seconds' => 30,
        'restore.browse_poll_interval_ms' => 1,
        'restore.browse_max_entries' => 1000,
        'restore.browse_max_output_bytes' => 2097152,
        'restore.browse_max_selected' => 50,
        'restore.base_dir' => '/var/tmp/test-restores',
        'restore.browse_runtime' => 'target',
    ]);
}

/**
 * @param  list<string>  $secrets
 */
function advAssertNoSecretLeak(array $secrets, string $haystack): void
{
    foreach ($secrets as $secret) {
        expect($haystack)->not->toContain($secret);
    }
}

/**
 * Every occurrence of a credential value inside an executed command must be the
 * `-e KEY='value'` assignment that is the documented way credentials reach the
 * container. Any other occurrence (a bare value in an argument, path, or log
 * echo) is a leak.
 *
 * @param  array<string, string>  $keyValue  key => secret value
 * @param  list<string>  $executed
 */
function advAssertCredentialsOnlyInEnvAssignments(array $keyValue, array $executed): void
{
    foreach ($executed as $command) {
        foreach ($keyValue as $key => $value) {
            if (! str_contains($command, $value)) {
                continue;
            }

            // Strip every legitimate `-e KEY='value'` (and redacted `-e KEY=***`)
            // assignment, then assert the raw value is gone from what remains.
            $stripped = preg_replace('/-e\s+'.preg_quote($key, '/')."='?[^']*'?/", '', $command) ?? $command;

            expect($stripped)->not->toContain($value);
        }
    }
}

// ---------------------------------------------------------------------------
// (1) injection end-to-end
// ---------------------------------------------------------------------------

it('(1) carries every hostile selected path as a single-quoted literal and glob-escapes * and [', function (): void {
    advBrowseConfiguration();

    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $hostilePaths = [
        '/data/file with spaces',
        "/data/file'with'quotes",
        '/data/$(echo hack)',
        '/data/file;echo hack',
        '/data/file`echo hack`',
        '/data/file*[test]',
    ];

    $executed = [];
    $executor = advRestoreExecutor($executed, $hostilePaths);
    $runner = advMakeRunner($executor);

    $restore->update(['include_paths' => $hostilePaths, 'restore_databases' => false, 'restore_persistent' => true]);

    $runner->run($restore->fresh());

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::COMPLETED);

    $restoreCmd = collect($executed)->first(fn (string $c): bool => str_contains($c, 'restore') && str_contains($c, ADV_SNAPSHOT));
    expect($restoreCmd)->toBeString();

    // Space is carried inside single quotes (ShellQuote shape).
    expect($restoreCmd)->toContain("--include '/data/file with spaces'");
    // Single quote is closed-and-escaped as '\'' — the POSIX form ShellQuote emits.
    expect($restoreCmd)->toContain("--include '/data/file'\\''with'\\''quotes'");
    // $() and ; and backticks are neutralised by the single quotes, not expanded.
    expect($restoreCmd)->toContain("--include '/data/\$(echo hack)'");
    expect($restoreCmd)->toContain("--include '/data/file;echo hack'");
    expect($restoreCmd)->toContain("--include '/data/file`echo hack`'");
    // * and [ ] are backslash-escaped first (task-135 glob-literal form), then quoted.
    expect($restoreCmd)->toContain("--include '/data/file\\*\\[test\\]'");

    // Exactly one --include per selected path — no phantom include argument.
    expect(substr_count((string) $restoreCmd, '--include'))->toBe(count($hostilePaths));

    // The raw command never interpolates a hostile path unquoted.
    expect($restoreCmd)->not->toContain('--include /data/file with spaces')
        ->and($restoreCmd)->not->toContain('--include /data/$(echo hack)');
});

// ---------------------------------------------------------------------------
// (2) forged ids
// ---------------------------------------------------------------------------

it('(2) a foreign backupId/serverId on the browse action is forbidden before any host command', function (): void {
    advBrowseConfiguration();

    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $owner->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);

    $intruder = User::factory()->create();
    $this->actingAs($intruder);

    $executed = [];
    app()->instance(ServerExecutor::class, advBrowseExecutor($executed, ['ls_logs' => '{}']));

    Livewire::test(FileBrowser::class, [
        'serverId' => $server->id,
        'backupId' => $backup->id,
    ])
        ->call('browseDirectory', '/data')
        ->assertForbidden();

    expect($executed)->toBeEmpty();
});

it('(2) a foreign backupId/serverId on the wizard confirmRestore fails closed with zero rows and zero jobs', function (): void {
    advBrowseConfiguration();
    Queue::fake();

    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $owner->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);

    $intruder = User::factory()->create();
    $this->actingAs($intruder);

    Livewire::test('pages::restores.create')
        ->set('serverId', $server->id)
        ->set('backupId', $backup->id)
        ->call('openConfirm')
        ->assertDispatched('toast', variant: 'error');

    Livewire::test('pages::restores.create')
        ->set('serverId', $server->id)
        ->set('backupId', $backup->id)
        ->call('confirmRestore')
        ->assertDispatched('toast', variant: 'error');

    expect(Restore::where('server_id', $server->id)->count())->toBe(0);
    Queue::assertNotPushed(RunRestoreJob::class);
});

// ---------------------------------------------------------------------------
// (3) payload bounding
// ---------------------------------------------------------------------------

it('(3) refuses a browse selection forced above the cap through direct component state', function (): void {
    advBrowseConfiguration();
    Config::set('restore.browse_max_selected', 2);

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $user->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);
    $this->actingAs($user);

    $executed = [];
    app()->instance(ServerExecutor::class, advBrowseExecutor($executed));

    // Force three paths in through raw component state, bypassing toggleSelection.
    Livewire::test(FileBrowser::class, ['serverId' => $server->id, 'backupId' => $backup->id])
        ->set('selectedPaths', ['/data/file.txt', '/data/dir1', '/data/dir2'])
        ->call('applySelection')
        ->assertNotDispatched('apply-selection')
        ->assertDispatched('toast', variant: 'error');
});

it('(3) refuses a forged over-cap selection at the wizard carry step', function (): void {
    advBrowseConfiguration();
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $user->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);
    $this->actingAs($user);

    $forged = array_map(fn (int $i): string => "/data/path-{$i}", range(1, 51));

    $component = Livewire::test('pages::restores.create')
        ->set('serverId', $server->id)
        ->set('backupId', $backup->id)
        ->call('applyBrowseSelection', $forged)
        ->assertDispatched('toast', variant: 'error');

    expect($component->get('selectedBrowsePaths'))->toBe([]);
    expect(Restore::where('backup_id', $backup->id)->count())->toBe(0);
});

it('(3) refuses an over-cap include_paths list at the runner before any restore command', function (): void {
    advBrowseConfiguration();

    [$server, $destination, $backup, $restore] = createRestorableFixtures();

    $forged = array_map(fn (int $i): string => "/data/path-{$i}", range(1, 51));

    $executed = [];
    $executor = advRestoreExecutor($executed, $forged);
    $runner = advMakeRunner($executor);

    $restore->update(['include_paths' => $forged, 'restore_databases' => false, 'restore_persistent' => true]);

    try {
        $runner->run($restore->fresh());
        $this->fail('Expected InvalidArgumentException');
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('browse_max_selected');
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and(collect($executed)->filter(fn (string $c): bool => str_contains($c, 'restore '.ADV_SNAPSHOT))->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// (4) credential-leak sweep
// ---------------------------------------------------------------------------

it('(4) never leaks a fixture credential into a browse exception or a non-env command position', function (): void {
    advBrowseConfiguration();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 'b2',
        'bucket' => 'test-bucket',
        'access_key' => 'AKIAFIXTUREACCESSKEY',
        'secret_key' => ADV_B2_KEY,
    ]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);
    $this->actingAs($user);

    $executed = [];
    $executor = advBrowseExecutor($executed, [
        'snapshot_logs' => json_encode([['id' => ADV_SNAPSHOT, 'paths' => ['/data']]]),
        'ls_stopped' => '{"Running":false,"ExitCode":1}',
        'ls_logs' => "Fatal: unable to open repository\n"
            ."docker run -d -e RESTIC_PASSWORD='".ADV_RESTIC_PW."' -e B2_ACCOUNT_KEY='".ADV_B2_KEY."' restic/restic ls '".ADV_SNAPSHOT."' '/data' --json\n",
    ]);

    try {
        (new ResticWrapper($executor))->listDirectory($server, ADV_SNAPSHOT, '/data', [
            'RESTIC_REPOSITORY' => 'b2:test-bucket:repo',
            'RESTIC_PASSWORD' => ADV_RESTIC_PW,
            'B2_ACCOUNT_ID' => 'AKIAFIXTUREACCESSKEY',
            'B2_ACCOUNT_KEY' => ADV_B2_KEY,
        ]);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        advAssertNoSecretLeak([ADV_RESTIC_PW, ADV_B2_KEY], $e->getMessage());
        advAssertNoSecretLeak(['fixture-aws-secret'], $e->getMessage());
    }

    advAssertCredentialsOnlyInEnvAssignments(
        ['RESTIC_PASSWORD' => ADV_RESTIC_PW, 'B2_ACCOUNT_KEY' => ADV_B2_KEY],
        $executed,
    );
});

it('(4) never leaks a fixture credential into a restore exception, row error, or non-env command position', function (): void {
    advBrowseConfiguration();

    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    $destination->update(['secret_key' => ADV_AWS_SECRET]);

    $executed = [];
    $executor = advRestoreExecutor($executed, ['/srv/jellyfin'], [
        'restore_state_stopped' => '{"Running":false,"ExitCode":1}',
        'restore_logs' => "Fatal: restore failed\n"
            ."docker run -d -e RESTIC_PASSWORD='".ADV_RESTIC_PW."' -e AWS_SECRET_ACCESS_KEY='".ADV_AWS_SECRET."' restic/restic restore ".ADV_SNAPSHOT." --target '/x' --include '/srv/jellyfin'\n",
    ]);
    $runner = advMakeRunner($executor);

    $restore->update(['include_paths' => ['/srv/jellyfin'], 'restore_databases' => false, 'restore_persistent' => true]);

    try {
        $runner->run($restore->fresh());
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        advAssertNoSecretLeak([ADV_RESTIC_PW, ADV_AWS_SECRET], $e->getMessage());
    }

    $restore->refresh();
    expect($restore->status)->toBe(RestoreStatus::FAILED);
    advAssertNoSecretLeak([ADV_RESTIC_PW, ADV_AWS_SECRET], (string) $restore->error);

    advAssertCredentialsOnlyInEnvAssignments(
        ['RESTIC_PASSWORD' => ADV_RESTIC_PW, 'AWS_SECRET_ACCESS_KEY' => ADV_AWS_SECRET],
        $executed,
    );
});

// ---------------------------------------------------------------------------
// (5) browse timeout
// ---------------------------------------------------------------------------

it('(5) a browse timeout removes the ls container and leaves no restore row', function (): void {
    advBrowseConfiguration();
    Config::set('restore.browse_timeout_seconds', 1);

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $user->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);
    $this->actingAs($user);

    $executed = [];
    app()->instance(ServerExecutor::class, advBrowseExecutor($executed, [
        // Never stops → the poll loop runs out the browse budget.
        'ls_stopped' => '{"Running":true,"ExitCode":0}',
    ]));

    $rowCountBefore = Restore::count();

    Livewire::test(FileBrowser::class, ['serverId' => $server->id, 'backupId' => $backup->id])
        ->call('browseDirectory', '/data')
        ->assertDispatched('toast', variant: 'error', text: 'Listing timed out — please try again');

    // The container was force-removed (cleanup in the wrapper's finally).
    expect(collect($executed)->contains(
        fn (string $c): bool => str_contains($c, 'docker rm -f') && str_contains($c, 'stratum-restic-ls-')
    ))->toBeTrue();

    // Browse is stateless: no row was ever created.
    expect(Restore::count())->toBe($rowCountBefore);
});

// ---------------------------------------------------------------------------
// (6) malformed ls output mid-poll
// ---------------------------------------------------------------------------

it('(6) malformed ls output throws a RuntimeException and leaves no row or stale component state', function (): void {
    advBrowseConfiguration();

    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, BackupDestination::factory()->create(['user_id' => $user->id]))->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => ADV_SNAPSHOT,
    ]);
    $this->actingAs($user);

    // Wrapper level: malformed JSON mid-stream must surface as a RuntimeException.
    $executedWrapper = [];
    $wrapperExecutor = advBrowseExecutor($executedWrapper, ['ls_logs' => "{not valid json\n{also bad"]);
    try {
        (new ResticWrapper($wrapperExecutor))->listDirectory($server, ADV_SNAPSHOT, '/data', [
            'RESTIC_REPOSITORY' => 's3:test-bucket/repo',
            'RESTIC_PASSWORD' => ADV_RESTIC_PW,
        ]);
        $this->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('Malformed line');
    }

    // Component level: the bad stream fails closed, creates no row, leaves no stale listing.
    $executedComponent = [];
    app()->instance(ServerExecutor::class, advBrowseExecutor($executedComponent, ['ls_logs' => "{not valid json\n{also bad"]));

    $rowCountBefore = Restore::count();

    $component = Livewire::test(FileBrowser::class, ['serverId' => $server->id, 'backupId' => $backup->id])
        ->call('browseDirectory', '/data');

    expect($component->get('error'))->toBe('Failed to list directory.')
        ->and($component->get('listing')['entries'])->toBeEmpty()
        ->and($component->get('hasListed'))->toBeFalse();

    expect(Restore::count())->toBe($rowCountBefore);
});
