<?php

use App\Enums\BackupStatus;
use App\Enums\Policy;
use App\Enums\RestoreStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\CleanupOldBackupsJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Services\Backup\BackupRunner;
use App\Services\Restore\RestoreRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\E2E\E2EFixture;
use Tests\Support\E2E\LaunchBehaviour;
use Tests\Support\E2E\WireFixtures;

uses(RefreshDatabase::class);

/**
 * Scenarios 16-20: what leaks, what survives, and what the score is derived
 * from.
 *
 * The secret-leak scenario (16) is the one that justifies a realistic wire: the
 * command text the executor records is exactly the text that ends up inside
 * failure messages, manifests, audit rows and notifications, so the sweep has to
 * be run against a run that really emitted those commands.
 */

/**
 * A completed S1-shaped backup: one PERSISTENT path, one bind-mounted Postgres,
 * a dump captured into the snapshot.
 *
 * @return array{0: E2EFixture, 1: Backup}
 */
function e2eCompletedBackup(): array
{
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        [
            'POSTGRES_USER' => 'jellyfin',
            'POSTGRES_DB' => 'jellyfin_prod',
            'POSTGRES_PASSWORD' => 'pg-secret-value',
            'PGDATA' => '/var/lib/postgresql/data/pgdata',
        ],
        [
            ['Source' => '/srv/jellyfin', 'Destination' => '/config'],
            ['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data'],
        ],
    );

    $backup = app(BackupRunner::class)->run(
        $fixture->server,
        $fixture->destination,
        $fixture->plan,
        $fixture->queueBackup(),
    );

    return [$fixture, $backup];
}

it('S16 leaks no secret into the manifest, audit rows, log output or notification body', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        [
            'POSTGRES_USER' => 'jellyfin',
            'POSTGRES_DB' => 'jellyfin_prod',
            'POSTGRES_PASSWORD' => 'pg-secret-value',
            'PGDATA' => '/var/lib/postgresql/data/pgdata',
        ],
        [
            ['Source' => '/srv/jellyfin', 'Destination' => '/config'],
            ['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data'],
        ],
    );

    // A failure whose message embeds the command that carried the credentials —
    // the case where a secret is most likely to survive into a row.
    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 backup/',
        LaunchBehaviour::exitsWithCode(1, "Fatal: unable to open repository: AccessDenied: authentication failed\n"),
    );

    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = json_encode([$event->level, $event->message, $event->context]);
    });

    $queued = $fixture->queueBackup();

    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable) {
        // The throw is expected; the row is the artefact under test.
    }

    $secrets = [
        'pg-secret-value',
        $fixture->destination->repository_password,
        $fixture->destination->secret_key,
        $fixture->destination->access_key,
    ];

    $restore = Restore::factory()->create([
        'server_id' => $fixture->server->id,
        'backup_id' => $queued->id,
        'status' => RestoreStatus::FAILED,
        'error' => 'Fatal: wrong password or no key found',
    ]);

    $verification = VerificationRun::factory()->create([
        'server_id' => $fixture->server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::FAILED,
        'results' => ['restorable' => false, 'note' => 'Fatal: authentication failed'],
    ]);

    // Everything an operator or an attacker can read back after the run.
    $surfaces = [
        'backup manifest' => json_encode($queued->fresh()->manifest),
        'restore error' => (string) $restore->fresh()->error,
        'verification results' => json_encode($verification->fresh()->results),
        'audit rows' => json_encode(AuditLog::query()->get()->map->toArray()->all()),
        'log output' => implode("\n", $logged),
    ];

    foreach ($surfaces as $surface => $contents) {
        foreach ($secrets as $secret) {
            expect($contents)
                ->not->toContain($secret, "secret [{$secret}] leaked into {$surface}");
        }
    }
});

it('S17 keeps a COMPLETED row COMPLETED when the success-path notification fails', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    // A Postgres container we CAN dump, plus one we cannot — the skipped dump is
    // what makes the success path send a notification at all.
    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret-value'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );
    $fixture->wire->host->withContainer(
        'pg-reports',
        'postgres:16-alpine',
        ['POSTGRES_DB' => 'reports'],
        [['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data']],
    );

    // The mail transport is down. This fires AFTER the snapshot succeeded.
    Event::listen(NotificationSent::class, function (): void {
        throw new RuntimeException('SMTP connection refused');
    });

    $queued = $fixture->queueBackup();

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // CORRECT BEHAVIOUR: the backup completed and its snapshot is in the
    // repository. A notification that could not be delivered is not a backup
    // failure, and re-running to "fix" it would duplicate a good snapshot.
    expect($thrown)->toBeNull()
        ->and($queued->fresh()->status)->toBe(BackupStatus::COMPLETED)
        ->and($queued->fresh()->snapshot_id)->not->toBeNull();
})->todo('P2-18: the skipped-dump notification is sent INSIDE BackupRunner::run() try block, after the COMPLETED write, so a mailer exception is caught by the same catch that marks runs failed and flips the row back to FAILED');

it('S17 records the actual behaviour when the success-path notification fails', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret-value'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );
    $fixture->wire->host->withContainer(
        'pg-reports',
        'postgres:16-alpine',
        ['POSTGRES_DB' => 'reports'],
        [['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data']],
    );

    Event::listen(NotificationSent::class, function (): void {
        throw new RuntimeException('SMTP connection refused');
    });

    $queued = $fixture->queueBackup();

    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable) {
        // Expected; the row is the artefact under test.
    }

    // The snapshot really did succeed — restic's container exited 0 and the run
    // wrote COMPLETED — and then a notification failure rewrote the row to
    // FAILED. The manifest is replaced by the error manifest, so the snapshot
    // summary is gone even though the snapshot is still in the repository and
    // the row still advertises its id.
    expect($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($queued->fresh()->manifest['error'])->toContain('SMTP connection refused')
        // Worse than a lost manifest: the row now claims to be a failure while
        // carrying a COMPLETE snapshot manifest and a snapshot_id. Anything that
        // reads status first sees FAILED; anything that reads the manifest sees a
        // good backup. The two views disagree about the same run.
        ->and($queued->fresh()->manifest['snapshot']['snapshot_id'])->not->toBeNull()
        ->and($queued->fresh()->manifest['db_dumps'])->not->toBeEmpty()
        ->and($queued->fresh()->snapshot_id)->not->toBeNull();
});

it('S18 prunes each server of a shared destination with its own --host filter', function (): void {
    [$fixture, $backup] = e2eCompletedBackup();

    // A second server sharing the SAME repository — the routine shape, since
    // retention is enforced per server inside one repo.
    $otherServer = Server::factory()->create([
        'user_id' => $fixture->user->id,
        'preferred_backup_destination_id' => $fixture->destination->id,
    ]);

    $fixture->destination->update(['keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12]);

    Backup::factory()->create([
        'server_id' => $otherServer->id,
        'destination_id' => $fixture->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'other1',
        'completed_at' => now(),
        'manifest' => [],
    ]);

    (new CleanupOldBackupsJob($fixture->user->id))->handle(app(BackupRunner::class));

    // One forget per server, each stamped with its OWN host filter — otherwise
    // one server's forget would prune every other server's snapshots.
    foreach ([$fixture->server, $otherServer] as $server) {
        $forget = $fixture->wire->only("/restic\/restic:0.19.1 forget .*--host 'stratum-{$server->id}'/", $server);

        expect($forget)->toMatch('/restic\/restic:0.19.1 forget /')
            ->and($forget)->toContain('--keep-daily 7 --keep-weekly 4 --keep-monthly 12 --prune --json')
            ->toContain("--host 'stratum-{$server->id}'");
    }
});

it('S18 keeps pruning the other servers when one repository is locked', function (): void {
    [$fixture, $backup] = e2eCompletedBackup();

    $otherServer = Server::factory()->create([
        'user_id' => $fixture->user->id,
        'preferred_backup_destination_id' => $fixture->destination->id,
    ]);

    $fixture->destination->update(['keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12]);

    Backup::factory()->create([
        'server_id' => $otherServer->id,
        'destination_id' => $fixture->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'other1',
        'completed_at' => now(),
        'manifest' => [],
    ]);

    // restic's real contention error: another process holds the repo lock.
    $fixture->wire->host->script(
        "/--host 'stratum-{$fixture->server->id}'/",
        LaunchBehaviour::exitsWithCode(1, "Fatal: unable to create lock in backend: lock on backend already exists\n"),
    );

    $thrown = null;
    try {
        (new CleanupOldBackupsJob($fixture->user->id))->handle(app(BackupRunner::class));
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // CORRECT BEHAVIOUR: one locked repo is one server's problem. The others
    // still get pruned, and the job reports the failure rather than dying.
    expect($fixture->wire->countMatching("/restic\/restic:0.19.1 forget .*--host 'stratum-{$otherServer->id}'/", $otherServer))->toBe(1)
        ->and($thrown)->toBeNull();
})->todo('P2-19: CleanupOldBackupsJob::cleanupDestination() re-throws inside its per-server loop, so one locked repository aborts retention for every remaining server sharing that destination for the rest of the day');

it('S18 records the actual behaviour when one repository is locked', function (): void {
    [$fixture, $backup] = e2eCompletedBackup();

    $otherServer = Server::factory()->create([
        'user_id' => $fixture->user->id,
        'preferred_backup_destination_id' => $fixture->destination->id,
    ]);

    $fixture->destination->update(['keep_daily' => 7, 'keep_weekly' => 4, 'keep_monthly' => 12]);

    Backup::factory()->create([
        'server_id' => $otherServer->id,
        'destination_id' => $fixture->destination->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'other1',
        'completed_at' => now(),
        'manifest' => [],
    ]);

    $fixture->wire->host->script(
        "/--host 'stratum-{$fixture->server->id}'/",
        LaunchBehaviour::exitsWithCode(1, "Fatal: unable to create lock in backend: lock on backend already exists\n"),
    );

    try {
        (new CleanupOldBackupsJob($fixture->user->id))->handle(app(BackupRunner::class));
    } catch (Throwable) {
        // Expected.
    }

    // The loop died on the FIRST server: the second one was never pruned.
    expect($fixture->wire->countMatching("/restic\/restic:0.19.1 forget .*--host 'stratum-{$fixture->server->id}'/", $fixture->server))->toBe(1)
        ->and($fixture->wire->countMatching("/restic\/restic:0.19.1 forget .*--host 'stratum-{$otherServer->id}'/", $otherServer))->toBe(0);
});

it('S19 restores the snapshot from scenario 1 into a fresh directory', function (): void {
    [$fixture, $backup] = e2eCompletedBackup();

    $restore = Restore::factory()->create([
        'server_id' => $fixture->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => null,
        'restore_persistent' => true,
        'restore_databases' => false,
        'started_at' => null,
        'completed_at' => null,
    ]);

    app(RestoreRunner::class)->run($restore);

    $target = $restore->fresh()->target_path;

    expect($restore->fresh()->status)->toBe(RestoreStatus::COMPLETED)
        // Never in place (architecture rule 9): the target is a NEW directory
        // derived from the restore id, and it is not any live mount path.
        ->and($target)->toBe($fixture->restoreBaseDir()."/{$fixture->server->id}/{$backup->id}/{$restore->id}")
        ->and($target)->not->toBe('/srv/jellyfin');

    // The restore ran on the SOURCE host with --target, not --include of the
    // original mount points.
    $command = $fixture->wire->only('/restic\/restic:0.19.1 restore/');

    expect($command)->toContain("--target '{$target}'")
        ->and($command)->toContain($backup->snapshot_id);
});

it('S19 tears down the partial tree of a FAILED restore on the executing host', function (): void {
    [$fixture, $backup] = e2eCompletedBackup();

    $restore = Restore::factory()->create([
        'server_id' => $fixture->server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::QUEUED,
        'target_path' => null,
        'restore_persistent' => true,
        'restore_databases' => false,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // restic gets 3/4 of the way through and dies.
    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 restore/',
        LaunchBehaviour::exitsWithCode(1, "Fatal: unable to load snapshot: data not found\n"),
    );

    try {
        app(RestoreRunner::class)->run($restore);
    } catch (Throwable) {
        // Expected.
    }

    $target = $restore->fresh()->target_path;

    expect($restore->fresh()->status)->toBe(RestoreStatus::FAILED)
        // The partial tree is a full-snapshot disk leak, and it is not the data
        // the user asked for, so it is removed.
        ->and($target)->not->toBeNull()
        ->and($fixture->wire->commands())->toContain("rm -rf '{$target}' 2>/dev/null || true");
});

/**
 * An S1-shaped run whose snapshot listing is doctored BEFORE the manifest is
 * written, which is the only way to show the component is derived from snapshot
 * content rather than from plan state: the plan is byte-identical in both arms.
 *
 * @return array{0: E2EFixture, 1: Backup}
 */
function e2eBackupWithSnapshotListing(callable $doctor): array
{
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret-value'],
        [
            ['Source' => '/srv/jellyfin', 'Destination' => '/config'],
            ['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data'],
        ],
    );

    $doctor($fixture);

    $backup = app(BackupRunner::class)->run(
        $fixture->server,
        $fixture->destination,
        $fixture->plan,
        $fixture->queueBackup(),
    );

    return [$fixture, $backup];
}

it('S20 derives the persistent-volumes component from snapshot content', function (): void {
    // CONTROL: both PERSISTENT paths are in the snapshot the run reported, so the
    // component is full marks.
    [$controlFixture, $controlBackup] = e2eBackupWithSnapshotListing(fn () => null);

    expect(app(RecoveryScoreCalculator::class)->persistentVolumesScore($controlFixture->server))->toBe(20)
        ->and($controlBackup->manifest['snapshot_paths'])->toContain('/srv/jellyfin');

    // ARM: the snapshot listing no longer contains /srv/jellyfin. Nothing about
    // the plan changed — same two REQUIRED items, same classifications.
    [$fixture, $backup] = e2eBackupWithSnapshotListing(
        fn (E2EFixture $f) => $f->wire->host->omitSnapshotPaths(['/srv/jellyfin']),
    );

    expect($backup->manifest['snapshot_paths'])->not->toContain('/srv/jellyfin')
        // The component follows the snapshot, not the plan.
        ->and(app(RecoveryScoreCalculator::class)->persistentVolumesScore($fixture->server))->toBe(0)
        ->and($fixture->plan->items()->where('policy', Policy::REQUIRED)->count())->toBe(2);
});

it('S20 derives the DB-dump-integrity component from snapshot content', function (): void {
    [$controlFixture, $controlBackup] = e2eBackupWithSnapshotListing(fn () => null);
    $calculator = app(RecoveryScoreCalculator::class);

    // CONTROL: the dump directory is among the snapshot paths, so the dumps are
    // provably inside the snapshot restic checksummed.
    expect($calculator->dbDumpIntegrityScore($controlFixture->server))->toBe(20)
        ->and($controlBackup->manifest['snapshot_paths'])
        ->toContain($controlFixture->stagingDirFor($controlBackup));

    // ARM: restic reported a snapshot with NO paths at all, so the dump directory
    // is provably NOT in it even though the dump itself reported status ok.
    [$fixture, $backup] = e2eBackupWithSnapshotListing(
        fn (E2EFixture $f) => $f->wire->host->script(
            '/restic\/restic:0.19.1 snapshots/',
            LaunchBehaviour::exitsCleanly(WireFixtures::resticSnapshotsLog('doctored', [])),
        ),
    );

    expect($backup->manifest['snapshot_paths'])->toBe([])
        ->and($backup->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($calculator->dbDumpIntegrityScore($fixture->server))->toBe(0);
});

it('S20 does not select an in-flight verification run as the latest', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    $passed = VerificationRun::factory()->create([
        'server_id' => $fixture->server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'completed_at' => now(),
    ]);

    // Started a moment AGO in wall-clock terms but created after $passed, so an
    // insertion-ordered query would also pick it. completed_at NULL. A plain
    // `orderBy('completed_at', 'desc')` picks this row on Postgres, because
    // NULL sorts first there.
    $inFlight = VerificationRun::factory()->create([
        'server_id' => $fixture->server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'completed_at' => null,
        'created_at' => now()->addSecond(),
    ]);

    $calculator = app(RecoveryScoreCalculator::class);
    $withPassedOnly = $calculator->verifiedRestoreScore($fixture->server);

    expect($withPassedOnly)->toBeGreaterThan(0)
        ->and($inFlight->completed_at)->toBeNull();

    // The same server, the same plan, the same passing restore test — plus an
    // in-flight RUNNING row with a NULL completed_at. On Postgres a plain
    // `orderBy('completed_at', 'desc')` picks THAT row, and the score collapses.
    // The score must not move.
    expect($calculator->verifiedRestoreScore($fixture->server))->toBe($withPassedOnly)
        ->and($passed->fresh()->completed_at)->not->toBeNull();
});
