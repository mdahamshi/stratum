<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Verification\UnverifiableSubjectDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array{0: Backup, 1: BackupPlan, 2: Application}
 */
function unverifiableDetectorFixture(array $manifest = []): array
{
    $server = Server::factory()->create();

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'manifest' => $manifest,
    ]);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'app',
    ]);

    return [$backup, $plan, $application];
}

it('detects an excluded PERSISTENT bind with the plan item reason', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture();

    $item = StorageItem::factory()->create([
        'server_id' => $application->server_id,
        'application_id' => $application->id,
        'name' => 'app-data',
        'mount_path' => '/srv/app-data',
        'host_path' => '/srv/app-data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'PERSISTENT / CONFIDENT — application data',
    ]);

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/snap/other'],
    );

    expect($detected)->toHaveCount(1)
        ->and($detected[0]['path'])->toBe('/srv/app-data')
        ->and($detected[0]['reason'])->toContain('PERSISTENT path /srv/app-data')
        ->and($detected[0]['reason'])->toContain('PERSISTENT / CONFIDENT — application data')
        ->and($detected[0]['reason'])->toContain('Provide it as an excluded-mount source when deploying the restored stack.');
});

it('does not detect excluded REGENERATABLE or DERIVED binds', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture();

    foreach ([DataNature::REGENERATABLE, DataNature::DERIVED] as $nature) {
        $item = StorageItem::factory()->create([
            'server_id' => $application->server_id,
            'application_id' => $application->id,
            'name' => strtolower($nature->value).'-data',
            'mount_path' => '/srv/'.strtolower($nature->value),
            'host_path' => '/srv/'.strtolower($nature->value),
            'docker_volume_name' => null,
            'mount_type' => MountType::BIND,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => $nature,
            'tier' => Tier::CONFIDENT,
        ]);
    }

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/snap/other'],
    );

    expect($detected)->toBe([]);
});

it('does not detect a PERSISTENT bind that is restored under a snapshot root', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture();

    $item = StorageItem::factory()->create([
        'server_id' => $application->server_id,
        'application_id' => $application->id,
        'name' => 'app-data',
        'mount_path' => '/srv/app-data',
        'host_path' => '/srv/app-data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/srv'],
    );

    expect($detected)->toBe([]);
});

it('detects an excluded PERSISTENT volume', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture();

    $item = StorageItem::factory()->create([
        'server_id' => $application->server_id,
        'application_id' => $application->id,
        'name' => 'dbvol',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/dbvol/_data',
        'docker_volume_name' => 'dbvol',
        'mount_type' => MountType::VOLUME,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => null,
    ]);

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/snap/other'],
    );

    expect($detected)->toHaveCount(1)
        ->and($detected[0]['path'])->toBe('/var/lib/docker/volumes/dbvol/_data')
        ->and($detected[0]['reason'])->toContain('PERSISTENT path /var/lib/docker/volumes/dbvol/_data is excluded from this backup')
        ->and($detected[0]['reason'])->toContain('Provide it as an excluded-mount source when deploying the restored stack.');
});

it('does not detect an excluded DB volume covered by an ok dump', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture([
        'db_dumps' => [
            ['container_name' => 'db', 'status' => 'ok'],
        ],
    ]);

    $application->update(['container_name' => 'db']);

    $item = StorageItem::factory()->create([
        'server_id' => $application->server_id,
        'application_id' => $application->id,
        'name' => 'dbvol',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/dbvol/_data',
        'docker_volume_name' => 'dbvol',
        'mount_type' => MountType::VOLUME,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => null,
    ]);

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/snap/other'],
    );

    expect($detected)->toBe([]);
});

it('resolves the newest classification row when multiple rows exist (append-only history)', function (): void {
    [$backup, $plan, $application] = unverifiableDetectorFixture();

    $item = StorageItem::factory()->create([
        'server_id' => $application->server_id,
        'application_id' => $application->id,
        'name' => 'app-data',
        'mount_path' => '/srv/app-data',
        'host_path' => '/srv/app-data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
    ]);

    // Older row first (lower id): PERSISTENT — would be flagged unverifiable if wrongly picked.
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 99,
        'reason' => 'Older persistent classification',
    ]);

    // Fresh (newest, higher id) row: NOT_BACKABLE / EXPLICIT — the real current resolution.
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::NOT_BACKABLE,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'Reclassified as not backable',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'reason' => 'not backable',
    ]);

    $detected = (new UnverifiableSubjectDetector)->detect(
        $backup,
        collect([$application]),
        ['/snap/other'],
    );

    expect($detected)->toBe([]);
});
