<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;

/**
 * Manual re-classification trigger (build-order §2). ClassificationRunner runs
 * the REAL engine out of the container (AppServiceProvider binding) — never
 * mocked — and persists its output as append-only Classification rows.
 */
test('run returns 0 and persists nothing when the server has no storage items', function (): void {
    $server = Server::factory()->create();

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(0)
        ->and(Classification::count())->toBe(0);
});

test('run persists exactly one row per non-stale item with the engine result and skips stale items', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $jellyfin = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $customApp = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $unknownItem = StorageItem::factory()->forApplication($customApp, 'custom_data', '/data/custom')
        ->create(['server_id' => $server->id]);

    $staleItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => null,
        'mount_path' => '/gone',
        'is_stale' => true,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(2)
        ->and(Classification::count())->toBe(2);

    $configClassification = Classification::where('storage_item_id', $configItem->id)->first();

    expect($configClassification)->not->toBeNull()
        ->and($configClassification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($configClassification->tier)->toBe(Tier::CONFIDENT)
        ->and($configClassification->confidence)->toBe(99)
        ->and($configClassification->reason)->toBe('CONFIDENT via curated rule: jellyfin:/config');

    $unknownClassification = Classification::where('storage_item_id', $unknownItem->id)->first();

    expect($unknownClassification)->not->toBeNull()
        ->and($unknownClassification->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($unknownClassification->tier)->toBe(Tier::UNKNOWN)
        ->and($unknownClassification->confidence)->toBe(0)
        ->and($unknownClassification->reason)->toBe('UNKNOWN: no signal matched');

    expect(Classification::where('storage_item_id', $staleItem->id)->count())->toBe(0);
});

test('a pre-existing correction settles a previously unknown path at EXPLICIT instead of re-asking', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(1);

    $fresh = Classification::where('storage_item_id', $item->id)->first();

    expect($fresh)->not->toBeNull()
        ->and($fresh->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($fresh->tier)->toBe(Tier::EXPLICIT)
        ->and($fresh->confidence)->toBe(100)
        ->and($fresh->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown');
});

test('running twice appends a second set of rows, keeping the first set intact', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $jellyfin = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    $runner = app(ClassificationRunner::class);

    expect($runner->run($server))->toBe(1);
    expect($runner->run($server))->toBe(1);

    expect(Classification::count())->toBe(2);

    $rows = Classification::where('storage_item_id', $item->id)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->id)->not->toBe($rows[1]->id)
        ->and($rows[0]->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($rows[1]->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($rows[0]->reason)->toBe($rows[1]->reason);
});

test('another user correction never resolves this server items', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id]);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $other->id,
        'path_signature' => 'custom-app:/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(1);

    $fresh = Classification::where('storage_item_id', $item->id)->first();

    expect($fresh)->not->toBeNull()
        ->and($fresh->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($fresh->tier)->toBe(Tier::UNKNOWN)
        ->and($fresh->confidence)->toBe(0)
        ->and($fresh->reason)->toBe('UNKNOWN: no signal matched');
});

test('a classification carrying excludes persists and reloads with the same excludes', function (): void {
    $server = Server::factory()->create();
    $item = StorageItem::factory()->create(['server_id' => $server->id]);

    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'excludes' => [['path' => 'thumbs', 'reason' => 'Generated thumbnails']],
    ]);

    $reloaded = Classification::find($classification->id);

    expect($reloaded?->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails']]);
});

test('a PERSISTENT personal correction on an immich-server /data item keeps the curated thumbs exclude', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $immich = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'immich-server',
        'metadata' => ['labels' => []],
    ]);

    $item = StorageItem::factory()->forApplication($immich, 'immich_data', '/data')
        ->create([
            'server_id' => $server->id,
            'host_path' => '/mnt/photos',
        ]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'immich-server:/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(1);

    $latest = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($latest)->not->toBeNull()
        ->and($latest->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($latest->tier)->toBe(Tier::EXPLICIT)
        ->and($latest->confidence)->toBe(100)
        ->and($latest->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown')
        ->and($latest->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);

    $plan = app(BackupPlanBuilder::class)->build($server);

    $planItem = BackupPlanItem::where('plan_id', $plan->id)
        ->where('storage_item_id', $item->id)
        ->firstOrFail();

    expect($planItem->excludes)->toBe([['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);
});

test('a personal correction on a path with no curated rule keeps excludes null', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);

    $item = StorageItem::factory()->forApplication($application, 'custom_data', '/data')
        ->create(['server_id' => $server->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(1);

    $latest = Classification::where('storage_item_id', $item->id)->latest('id')->first();

    expect($latest)->not->toBeNull()
        ->and($latest->excludes)->toBeNull();
});

test('run classifies a stale item when a user correction exists for its path signature but still skips stale items without a correction', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $correctedApp = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'custom-app',
        'metadata' => ['labels' => []],
    ]);
    $correctedStaleItem = StorageItem::factory()->forApplication($correctedApp, 'stale_data', '/opt/app/data')
        ->create([
            'server_id' => $server->id,
            'is_stale' => true,
        ]);

    $uncorrectedStaleItem = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => null,
        'mount_path' => '/gone/uncorrected',
        'is_stale' => true,
    ]);

    $jellyfin = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'jellyfin',
        'metadata' => ['labels' => []],
    ]);
    $nonStaleItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $server->id]);

    UserClassificationCorrection::factory()->create([
        'user_id' => $user->id,
        'path_signature' => 'custom-app:/opt/app/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    $count = app(ClassificationRunner::class)->run($server);

    expect($count)->toBe(2)
        ->and(Classification::count())->toBe(2);

    $corrected = Classification::where('storage_item_id', $correctedStaleItem->id)->first();

    expect($corrected)->not->toBeNull()
        ->and($corrected->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($corrected->tier)->toBe(Tier::EXPLICIT)
        ->and($corrected->confidence)->toBe(100)
        ->and($corrected->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown');

    expect(Classification::where('storage_item_id', $uncorrectedStaleItem->id)->count())->toBe(0);

    $nonStale = Classification::where('storage_item_id', $nonStaleItem->id)->first();

    expect($nonStale)->not->toBeNull()
        ->and($nonStale->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($nonStale->tier)->toBe(Tier::CONFIDENT);
});
