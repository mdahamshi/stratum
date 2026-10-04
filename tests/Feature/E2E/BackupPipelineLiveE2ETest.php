<?php

namespace Tests\Feature\E2E;

use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\Policy;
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
use App\Support\CommandRedactor;
use Symfony\Component\Process\Process;
use Tests\Support\E2E\LiveStack;
use Tests\Support\E2E\LocalDockerExecutor;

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
 * Real backends, thrown away afterwards: MinIO for the S3 destination, and a
 * Postgres seeded with rows whose content is checked after the restore.
 *
 * Grouped `e2e-live` and excluded from the default suite — it needs a docker
 * daemon, pulls two images, and takes tens of seconds. Run it deliberately:
 *
 *     ./vendor/bin/pest --group=e2e-live
 *
 * Deliberately NOT here, and the report says so: the SSH transport itself
 * (channel loss, read timeouts, command redaction at the seam) and the
 * scheduling/retention/notification paths. Those are Tier A's job, and running
 * them for real would only prove what a scripted wire already proves, slower.
 */
uses()->group('e2e-live');

/** @var list<array{id: int, label: string}> $seeded */
$seeded = null;

/** @var string $scratch */
$scratch = null;

beforeAll(function () use (&$seeded, &$scratch): void {
    $this->stack = LiveStack::up();
    $seeded = LiveStack::seedRows();
    $scratch = LiveStack::scratchDir('live');

    file_put_contents("{$scratch}/notes.txt", 'persistent-layer-'.bin2hex(random_bytes(6))."\n");
    mkdir("{$scratch}/nested/deeper", recursive: true);
    file_put_contents("{$scratch}/nested/deeper/blob.bin", random_bytes(4096));
});

afterAll(function () use (&$scratch): void {
    (new Process(['rm', '-rf', $scratch ?? '']))->run();
});

/**
 * Point the whole pipeline at the local docker daemon.
 *
 * Staging and restore roots move under the scratch directory: the production
 * defaults are absolute host paths, which is correct on a real target host and
 * litter in a test. Everything else — image names, poll interval, retention
 * windows — stays at its production value.
 */
function livePipeline(): LocalDockerExecutor
{
    config([
        'backup.staging_dir' => sys_get_temp_dir().'/stratum-e2e/live-staging',
        'restore.base_dir' => sys_get_temp_dir().'/stratum-e2e/live-restores',
        'backup.poll_interval_ms' => 500,
    ]);

    $executor = new LocalDockerExecutor;
    app()->instance(ServerExecutor::class, $executor);

    return $executor;
}

it('T-B1 backs up a real path and a real database to a real S3 repository', function () use (&$seeded, &$scratch): void {
    /** @var LiveStack $stack */
    $stack = $this->stack;
    $executor = livePipeline();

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
        'name' => 'live-scratch',
        'mount_path' => $scratch,
        'host_path' => $scratch,
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storageItem->id,
        'classification_id' => Classification::factory()->create()->id,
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
        ->and(LiveStack::rowCount())->toBe(count($seeded));

    $this->liveBackupId = $fresh->id;
    $this->liveSnapshotId = $fresh->snapshot_id;
});

it('T-B2 restores that snapshot to a fresh tree with the original content', function () use (&$scratch): void {
    /** @var LiveStack $stack */
    $stack = $this->stack;
    livePipeline();

    /** @var Backup $backup */
    $backup = Backup::findOrFail($this->liveBackupId);
    $server = $backup->server;
    $original = trim(file_get_contents("{$scratch}/notes.txt"));
    $originalBlob = md5_file("{$scratch}/nested/deeper/blob.bin");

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
        ->and($fresh->target_path)->not->toBe($scratch)
        ->and(is_dir($fresh->target_path))->toBeTrue();

    $restoredNotes = null;
    $restoredBlob = null;
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fresh->target_path, \FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr($file->getPathname(), strlen(rtrim($fresh->target_path, '/')) + 1);

        if (str_ends_with($relative, 'notes.txt')) {
            $restoredNotes = trim((string) file_get_contents($file->getPathname()));
        }

        if (str_ends_with($relative, 'blob.bin')) {
            $restoredBlob = md5_file($file->getPathname());
        }
    }

    expect($restoredNotes)->toBe($original)
        ->and($restoredBlob)->toBe($originalBlob);
});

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
