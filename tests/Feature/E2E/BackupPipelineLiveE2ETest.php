<?php

namespace Tests\Feature\E2E;

use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Jobs\CleanupOldBackupsJob;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Restore;
use App\Models\RestoreStatus;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use App\Services\Restore\RestoreRunner;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Support\CommandRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\Support\E2E\LiveRun;
use Tests\Support\E2E\LiveStack;
use Tests\Support\E2E\LocalDockerExecutor;

uses(RefreshDatabase::class);

/**
 * Tier B: the same pipeline as Tier A, run for real.
 *
 * Tier A proves Stratum builds and reacts to the right commands. It cannot prove
 * that restic accepts them, that pg_dump inside the container produces a dump
 * Postgres will restore, or that the S3 repository URL it computed actually
 * points at a working object store. This file answers those three questions by
 * replacing only the transport: `LocalDockerExecutor` runs the identical command
 * lines against the local docker daemon, and every domain service below it is
 * the production class.
 *
 * Real backends, thrown away afterwards: an S3-protocol server for the
 * destination (see `LiveStack` for why s3mock stands in for the brief's MinIO),
 * and a Postgres seeded with rows whose content is checked after the restore.
 *
 * Grouped `e2e-live` and excluded from the default suite in `phpunit.xml` — it
 * needs a docker daemon, pulls two images, and takes minutes. Run it deliberately:
 *
 *     ./vendor/bin/pest --group=e2e-live
 *
 * Deliberately NOT here, and the report says so: the SSH transport itself
 * (channel loss, read timeouts, command redaction at the seam) and the
 * scheduling/retention-notification paths. Those are Tier A's job, and running
 * them for real would only prove what a scripted wire already proves, slower.
 * `CleanupOldBackupsJob` IS here (T-B5) because `forget --prune` talks to the
 * repository, which is the part Tier A can only assert the shape of.
 */
uses()->group('e2e-live');

beforeAll(function (): void {
    LiveRun::boot();
});

afterAll(function (): void {
    LiveRun::shutdown();
});

/**
 * Every test in this file is gated on the live stack being reachable by real
 * restic, not merely on "a docker daemon exists" — see
 * `LiveStack::assertResticReachable()` for why that distinction is the whole
 * ball game on this host.
 */
function liveSkipReason(): ?string
{
    return LiveRun::$stack === null
        ? 'the live docker stack did not come up: '.LiveRun::$failure
        : null;
}

/**
 * Point the whole pipeline at the local docker daemon.
 *
 * Staging and restore roots move under the scratch directory: the production
 * defaults are absolute host paths, which is correct on a real target host and
 * litter in a test. Everything else — image names, retention windows, the
 * repository URL, the credentials — stays at its production value.
 */
function livePipeline(): LocalDockerExecutor
{
    config([
        'backup.staging_dir' => sys_get_temp_dir().'/stratum-e2e/live-staging',
        'restore.base_dir' => sys_get_temp_dir().'/stratum-e2e/live-restores',
    ]);

    $executor = new LocalDockerExecutor;
    app()->instance(ServerExecutor::class, $executor);

    return $executor;
}

/** The scenario-1 domain shape: one PERSISTENT path, a finalized plan, a real DB alongside it. */
function liveFixture(): array
{
    $stack = LiveRun::$stack;
    $user = User::factory()->create();

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => 's3',
        'endpoint' => $stack->endpoint,
        'bucket' => LiveStack::BUCKET,
        'access_key' => LiveStack::ACCESS_KEY,
        'secret_key' => LiveStack::SECRET_KEY,
        'repository' => '',
        'repository_password' => 'stratum-e2e-restic-password',
    ]);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $server->update(['preferred_backup_destination_id' => $destination->id]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => false,
    ]);

    $storageItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'live-payload',
        'mount_path' => LiveRun::$scratch,
        'host_path' => LiveRun::$scratch,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        // PERSISTENT/CONFIDENT -> REQUIRED is the backup-model §1 policy rule;
        // the Recovery Score arm in T-B4 reads these same two columns.
        'classification_id' => Classification::factory()->create([
            'data_nature' => DataNature::PERSISTENT,
            'tier' => Tier::CONFIDENT,
        ])->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
    ]);

    $backup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'destination_id' => $destination->id,
        'status' => BackupStatus::QUEUED,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    return [$server, $destination, $plan, $backup];
}

it('T-B1 backs up a real path and a real database to a real S3 repository', function (): void {
    $executor = livePipeline();
    [$server, $destination, $plan, $backup] = liveFixture();

    app(BackupRunner::class)->run($server, $destination, $plan, $backup);

    $fresh = $backup->fresh();

    expect($fresh->status)->toBe(BackupStatus::COMPLETED)
        ->and($fresh->snapshot_id)->not->toBeNull()
        ->and($fresh->manifest['snapshot']['total_files_processed'])->toBeGreaterThan(0)
        ->and($fresh->manifest['snapshot']['bytes_added'])->toBeGreaterThan(0)
        // Falsifiability: a run that archived nothing but still flipped to
        // COMPLETED would pass every assertion above except this one.
        ->and($fresh->manifest['snapshot']['total_files_processed'])->toBeGreaterThanOrEqual(3)
        // The real pg_dump ran against the real container: one dump, reported ok.
        ->and($fresh->manifest['db_dumps'])->toHaveCount(1)
        ->and($fresh->manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($fresh->manifest['db_dumps'][0]['path'])->not->toBeNull();

    // The snapshot exists in the object store, addressed by the repository URL
    // Stratum computed — not merely in the row it wrote about itself.
    $snapshots = localResticSnapshots($fresh->destination_id);
    expect($snapshots)->not->toBeEmpty()
        ->and(array_column($snapshots, 'short_id'))->toContain($fresh->snapshot_id)
        // Three seeded rows exist in the live database, so a snapshot with no
        // dump staged into it would be missing the database entirely.
        ->and(LiveRun::$stack->rowCount())->toBe(count(LiveRun::$seededLabels));

    // Scenario 6's live arm. The repository is brand new in this process, so the
    // real restic must have refused `cat config` and then initialised — asserted
    // on the recorded command log, in order, because a bare status check cannot
    // tell "probed then initialised" from "initialised without probing".
    $commands = $executor->commands();
    $probeIndex = null;
    $initIndex = null;

    foreach ($commands as $index => $command) {
        if ($probeIndex === null && str_contains($command, 'cat config')) {
            $probeIndex = $index;
        }

        if ($initIndex === null && preg_match('/\binit\b/', $command) === 1) {
            $initIndex = $index;
        }
    }

    expect($probeIndex)->not->toBeNull()
        ->and($initIndex)->not->toBeNull()
        ->and($initIndex)->toBeGreaterThan($probeIndex);

    LiveRun::$backupId = $fresh->id;
    LiveRun::$snapshotId = $fresh->snapshot_id;
})->skip(fn (): ?string => liveSkipReason());

it('T-B2 restores that snapshot to a fresh tree with the original content', function (): void {
    livePipeline();

    $backup = Backup::findOrFail(LiveRun::$backupId);
    $server = $backup->server;

    $original = trim(file_get_contents(LiveRun::$scratch.'/notes.txt'));
    $originalBlob = md5_file(LiveRun::$scratch.'/nested/deeper/blob.bin');

    $restore = Restore::create([
        'backup_id' => $backup->id,
        'server_id' => $server->id,
        'status' => RestoreStatus::QUEUED,
        // The snapshot carries both kinds of payload, so restore both: this is
        // what makes the content check below meaningful.
        'restore_databases' => true,
        'restore_persistent' => true,
        'target_path' => null,
    ]);

    app(RestoreRunner::class)->run($restore);

    $fresh = $restore->fresh();

    expect($fresh->status)->toBe(RestoreStatus::COMPLETED)
        ->and($fresh->target_path)->not->toBeNull()
        // Architecture rule 9, checked against a real filesystem rather than a
        // mock: the restore landed somewhere that is NOT the original tree.
        ->and($fresh->target_path)->not->toBe(LiveRun::$scratch)
        ->and(is_dir($fresh->target_path))->toBeTrue();

    $files = LiveRun::restoredFiles($fresh->target_path);

    $restoredNotes = null;
    $restoredBlob = null;

    foreach ($files as $relative => $absolute) {
        if (str_ends_with($relative, 'notes.txt')) {
            $restoredNotes = trim((string) file_get_contents($absolute));
        }

        if (str_ends_with($relative, 'blob.bin')) {
            $restoredBlob = md5_file($absolute);
        }
    }

    // Falsifiability: a restore that produced an empty tree, or a partial one,
    // leaves both null and fails these two lines.
    expect($restoredNotes)->toBe($original)
        ->and($restoredBlob)->toBe($originalBlob);

    // The dump has to be in the restored tree too, or the content check in T-B3
    // would be checking a file nothing ever restored.
    $dumps = array_filter(
        array_keys($files),
        fn (string $relative): bool => str_ends_with($relative, '.dump'),
    );

    expect($dumps)->toHaveCount(1);

    LiveRun::$restoredRoot = $fresh->target_path;
    LiveRun::$restoredDumpPath = $files[array_key_first($dumps)];
})->skip(fn (): ?string => liveSkipReason());

it('T-B3 the restored dump is a loadable Postgres archive holding the seeded rows', function (): void {
    $stack = LiveRun::$stack;
    $dump = LiveRun::$restoredDumpPath;

    expect($dump)->not->toBeNull()
        ->and(filesize($dump))->toBeGreaterThan(0);

    // `pg_restore --list` reads the archive TOC without a server: if the file
    // Stratum archived were not a real Postgres custom-format dump, this is
    // where it says so.
    $stack->putFile($dump, '/tmp/restored.dump');

    $listing = $stack->exec(['pg_restore', '--list', '/tmp/restored.dump']);

    expect($listing)->toContain('e2e_fixture');

    // The stronger half: load it into a fresh database in the live server and
    // compare CONTENT. Existence in a TOC proves nothing about the rows.
    $target = 'stratum_e2e_restored';

    $stack->psql('drop database if exists '.$target);
    $stack->psql('create database '.$target);

    $stack->exec(
        ['pg_restore', '--no-owner', '--no-privileges', '-d', $target, '/tmp/restored.dump'],
        env: ['PGPASSWORD' => LiveStack::POSTGRES_PASSWORD],
    );

    // Falsifiability: an empty archive, or one holding the wrong rows, lands here.
    expect($stack->rowCount($target))->toBe(count(LiveRun::$seededLabels))
        ->and($stack->labels($target))->toBe(LiveRun::$seededLabels);
})->skip(fn (): ?string => liveSkipReason());

it('T-B4 the Recovery Score components come from the real snapshot manifest', function (): void {
    $backup = Backup::findOrFail(LiveRun::$backupId);
    $server = $backup->server;

    $calculator = app(RecoveryScoreCalculator::class);

    // Every one of these reads `manifest['snapshot_paths']` / `db_dumps`, which
    // above came out of a real restic summary and a real pg_dump — so a green
    // here means the score's inputs survived the real pipeline, not a fixture.
    expect($calculator->dbDumpIntegrityScore($server))->toBe(20)
        ->and($calculator->persistentVolumesScore($server))->toBe(20)
        ->and($calculator->derivedExcludedScore($server))->toBe(10);

    $score = $calculator->calculate($server);

    expect($score)->not->toBeNull()
        ->and($score->total)->toBeGreaterThan(0);

    // Falsifiability: the same server with no COMPLETED backup at all must not
    // score the same, or the assertions above would be measuring nothing.
    $empty = Server::factory()->create(['user_id' => $server->user_id]);
    expect($calculator->dbDumpIntegrityScore($empty))->toBeNull()
        ->and($calculator->persistentVolumesScore($empty))->toBe(0);
})->skip(fn (): ?string => liveSkipReason());

it('T-B5 retention runs forget --prune against the real repository and keeps a fresh snapshot', function (): void {
    $executor = livePipeline();
    $backup = Backup::findOrFail(LiveRun::$backupId);
    $server = $backup->server;

    $backup->destination->update([
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 6,
    ]);

    app(CleanupOldBackupsJob::class)->handle(app(BackupRunner::class));

    // The command shape, on the wire that actually matters: a per-server host
    // filter, and --prune present. Tier A asserts this shape against a canned
    // restic; here it is real restic against real S3.
    $forget = array_values(array_filter(
        $executor->commands(),
        fn (string $command): bool => str_contains($command, 'forget'),
    ));

    expect($forget)->not->toBeEmpty()
        ->and($forget[0])->toContain('--prune')
        ->and($forget[0])->toContain('--host '.escapeshellarg('stratum-'.$server->id));

    // A one-day-old snapshot is inside every keep window, so it must survive —
    // and it is still listable in the repository afterwards.
    $survivors = array_column(localResticSnapshots($backup->destination_id), 'short_id');

    expect($survivors)->toContain(LiveRun::$snapshotId);
})->skip(fn (): ?string => liveSkipReason());

/**
 * Ask the real repository what snapshots it holds.
 *
 * Goes through the same `docker run` shape ResticWrapper builds, so a repository
 * URL or credential mistake fails here exactly as it would in production — but
 * the command is written by the test, so a failure here localises to the
 * destination, not to the pipeline.
 *
 * @return list<array<string, mixed>>
 */
function localResticSnapshots(int $destinationId): array
{
    $destination = BackupDestination::findOrFail($destinationId);

    $repository = 's3:'.preg_replace('#^https?://#', '', (string) $destination->endpoint).'/'.$destination->bucket;
    $env = [
        'RESTIC_REPOSITORY' => $repository,
        'RESTIC_PASSWORD' => (string) $destination->repository_password,
        'AWS_ACCESS_KEY_ID' => (string) $destination->access_key,
        'AWS_SECRET_ACCESS_KEY' => (string) $destination->secret_key,
    ];

    $envString = implode(' ', array_map(
        fn (string $key, string $value): string => '-e '.$key.'='.escapeshellarg($value),
        array_keys($env),
        array_values($env),
    ));

    $command = CommandRedactor::redact(sprintf(
        'docker run --rm %s restic/restic:latest snapshots --json --host %s',
        $envString,
        escapeshellarg('stratum-'.$destination->user_id),
    ));

    $process = Process::fromShellCommandline($command);
    $process->setTimeout(300);
    $process->run();

    if (! $process->isSuccessful()) {
        throw new \RuntimeException("restic snapshots failed: {$process->getErrorOutput()}");
    }

    return json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
}
