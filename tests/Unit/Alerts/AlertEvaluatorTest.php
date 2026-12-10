<?php

use App\Enums\AlertType;
use App\Enums\DataNature;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Application;
use App\Models\Classification;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\StorageItemSizeSnapshot;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Measurements\StorageMeasurementStore;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->measurements = new StorageMeasurementStore;
    $this->evaluator = new AlertEvaluator($this->measurements);
});

describe('Roadmap mockup reproduction', function (): void {
    it('reproduces "Jellyfin cache grew 35 GB in 24 hours ⚠" verbatim', function (): void {
        // Seed a Jellyfin cache storage item classified as DERIVED
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'jellyfin',
            'slug' => 'jellyfin',
        ]);

        $jellyfinCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Jellyfin cache',
            'mount_path' => '/cache',
            'host_path' => '/var/lib/docker/volumes/jellyfin_cache/_data',
            'size_bytes' => 35_000_000_000, // 35 GB current size
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        // Classification: DERIVED (cache)
        Classification::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        // Size history: 24 hours ago it was 0 GB, now 35 GB (exact GiB for verbatim match)
        // 35 GiB = 35 * 1024^3 = 37580963840 bytes
        $dayAgo = Carbon::now()->subHours(24);
        // A 1-byte anchor is a live measurement; 0 is the absent-mount signature the fix now rejects.
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 1,
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 35 * (1024 ** 3) + 1,
            'recorded_at' => Carbon::now(),
        ]);
        $jellyfinCache->update(['size_bytes' => 35 * (1024 ** 3)]);

        $alerts = $this->evaluator->evaluateVolumeGrowth($this->server);

        expect($alerts)->toHaveCount(1);
        $alert = $alerts->first();
        expect($alert->message)->toBe('Jellyfin cache grew 35 GB in 24 hours ⚠')
            ->and($alert->alert_type)->toBe(AlertType::VOLUME_GROWTH)
            ->and($alert->storage_item_id)->toBe($jellyfinCache->id)
            ->and($alert->context['growth_bytes'])->toBe(35 * (1024 ** 3))
            ->and($alert->context['window_hours'])->toBe(24)
            ->and($alert->context['data_nature'])->toBe('derived');
    });

    it('reproduces "Disk at 85% — build cache: +21 GB, logs: +4 GB" verbatim', function (): void {
        // Seed a server with a root mount at 85% usage
        $mountTarget = '/';

        // Current disk usage: 85% used
        $totalBytes = 100_000_000_000; // 100 GB
        $usedBytes = 85_000_000_000;   // 85 GB
        DiskUsageSnapshot::factory()->create([
            'server_id' => $this->server->id,
            'mount_target' => $mountTarget,
            'used_bytes' => $usedBytes,
            'total_bytes' => $totalBytes,
            'recorded_at' => Carbon::now(),
        ]);

        // Seed two storage items on this mount with growth history
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'build-app',
            'slug' => 'build',
        ]);

        // Build cache: grew 21 GB in 24h (exact GiB for verbatim match)
        // 21 GiB = 21 * 1024^3 = 22548578304 bytes
        $buildCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'build cache',
            'mount_path' => '/build/cache',
            'host_path' => $mountTarget,
            'size_bytes' => 50 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        $dayAgo = Carbon::now()->subHours(24);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 29 * (1024 ** 3), // 21 GB less
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 50 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        // Logs: grew 4 GB in 24h (exact GiB for verbatim match)
        // 4 GiB = 4 * 1024^3 = 4294967296 bytes
        $logs = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'logs',
            'mount_path' => '/var/log',
            'host_path' => $mountTarget,
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $logs->id,
            'size_bytes' => 6 * (1024 ** 3), // 4 GB less
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $logs->id,
            'size_bytes' => 10 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $alerts = $this->evaluator->evaluateDiskUsage($this->server);

        expect($alerts)->toHaveCount(1);
        $alert = $alerts->first();
        expect($alert->message)->toBe('Disk at 85% — build cache: +21 GB, logs: +4 GB')
            ->and($alert->alert_type)->toBe(AlertType::DISK_USAGE)
            ->and($alert->storage_item_id)->toBeNull()
            ->and($alert->context['used_pct'])->toBe(85)
            ->and($alert->context['mount'])->toBe('/')
            ->and($alert->context['contributions'])->toHaveCount(2)
            ->and($alert->context['contributions'][0]['label'])->toBe('build cache')
            ->and($alert->context['contributions'][0]['growth_bytes'])->toBe(21 * (1024 ** 3))
            ->and($alert->context['contributions'][1]['label'])->toBe('logs')
            ->and($alert->context['contributions'][1]['growth_bytes'])->toBe(4 * (1024 ** 3));
    });
});

describe('Volume growth alert deduplication', function (): void {
    it('a second evaluate() inside the dedup window creates no duplicate', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'jellyfin',
            'slug' => 'jellyfin',
        ]);

        $jellyfinCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Jellyfin cache',
            'mount_path' => '/cache',
            'host_path' => '/var/lib/docker/volumes/jellyfin_cache/_data',
            'size_bytes' => 35 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        $dayAgo = Carbon::now()->subHours(24);
        // A 1-byte anchor is a live measurement; 0 is the absent-mount signature the fix now rejects.
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 1,
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 35 * (1024 ** 3) + 1,
            'recorded_at' => Carbon::now(),
        ]);

        // First evaluation
        $alerts1 = $this->evaluator->evaluateVolumeGrowth($this->server);
        expect($alerts1)->toHaveCount(1);

        // Second evaluation within dedup window (6 hours)
        $alerts2 = $this->evaluator->evaluateVolumeGrowth($this->server);
        expect($alerts2)->toHaveCount(0);

        // Total alerts in DB should be 1
        expect(Alert::query()->where('server_id', $this->server->id)->count())->toBe(1);
    });
});

describe('Volume growth edge cases', function (): void {
    it('no volume growth alert when the window anchor is a zero-size sample', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'photos',
            'slug' => 'photos',
        ]);

        $photos = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Photos',
            'mount_path' => '/photos',
            'host_path' => '/mnt/photos',
            'size_bytes' => 148_944_785_550,
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $photos->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        $base = Carbon::now();

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $photos->id,
            'size_bytes' => 148_695_916_098,
            'recorded_at' => $base->copy()->subHours(26),
        ]);

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $photos->id,
            'size_bytes' => 0,
            'recorded_at' => $base->copy()->subHours(24)->subMinute(),
        ]);

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $photos->id,
            'size_bytes' => 148_944_785_550,
            'recorded_at' => $base,
        ]);

        $alerts = $this->evaluator->evaluateVolumeGrowth($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('null growth (short history) creates no growth alert', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'jellyfin',
            'slug' => 'jellyfin',
        ]);

        $jellyfinCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Jellyfin cache',
            'mount_path' => '/cache',
            'host_path' => '/var/lib/docker/volumes/jellyfin_cache/_data',
            'size_bytes' => 35 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        // Only ONE snapshot (no history) → null growth
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 35 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $alerts = $this->evaluator->evaluateVolumeGrowth($this->server);
        expect($alerts)->toHaveCount(0);
    });

    it('growth below threshold creates no alert', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $pgData = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $pgData->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        // Growth of 500 MB — below PERSISTENT threshold (1 GB global + 5 GB specific)
        $dayAgo = Carbon::now()->subHours(24);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $pgData->id,
            'size_bytes' => 9 * (1024 ** 3) + 500_000_000,
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $pgData->id,
            'size_bytes' => 10 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $alerts = $this->evaluator->evaluateVolumeGrowth($this->server);
        expect($alerts)->toHaveCount(0);
    });
});

describe('Disk usage alert edge cases', function (): void {
    it('a disk below threshold creates no disk alert', function (): void {
        $mountTarget = '/';

        // 80% used — below 85% threshold
        DiskUsageSnapshot::factory()->create([
            'server_id' => $this->server->id,
            'mount_target' => $mountTarget,
            'used_bytes' => 80 * (1024 ** 3),
            'total_bytes' => 100 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $alerts = $this->evaluator->evaluateDiskUsage($this->server);
        expect($alerts)->toHaveCount(0);
    });

    it('disk usage deduplication works within the dedup window', function (): void {
        $mountTarget = '/';

        DiskUsageSnapshot::factory()->create([
            'server_id' => $this->server->id,
            'mount_target' => $mountTarget,
            'used_bytes' => 85 * (1024 ** 3),
            'total_bytes' => 100 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'build-app',
            'slug' => 'build',
        ]);

        $buildCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'build cache',
            'mount_path' => '/build/cache',
            'host_path' => $mountTarget,
            'size_bytes' => 50 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        $dayAgo = Carbon::now()->subHours(24);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 29 * (1024 ** 3),
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 50 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        // First evaluation
        $alerts1 = $this->evaluator->evaluateDiskUsage($this->server);
        expect($alerts1)->toHaveCount(1);

        // Second evaluation within dedup window (6 hours)
        $alerts2 = $this->evaluator->evaluateDiskUsage($this->server);
        expect($alerts2)->toHaveCount(0);

        expect(Alert::query()->where('server_id', $this->server->id)->count())->toBe(1);
    });
});

describe('Combined evaluate()', function (): void {
    it('evaluate() returns both volume growth and disk usage alerts', function (): void {
        // Setup volume growth (Jellyfin cache) - exact GiB for verbatim match
        $jellyfinApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'jellyfin',
            'slug' => 'jellyfin',
        ]);

        $jellyfinCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $jellyfinApp->id,
            'name' => 'Jellyfin cache',
            'mount_path' => '/cache',
            'host_path' => '/var/lib/docker/volumes/jellyfin_cache/_data',
            'size_bytes' => 35 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        $dayAgo = Carbon::now()->subHours(24);
        // A 1-byte anchor is a live measurement; 0 is the absent-mount signature the fix now rejects.
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 1,
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $jellyfinCache->id,
            'size_bytes' => 35 * (1024 ** 3) + 1,
            'recorded_at' => Carbon::now(),
        ]);

        // Setup disk usage (root mount at 85%)
        $mountTarget = '/';
        DiskUsageSnapshot::factory()->create([
            'server_id' => $this->server->id,
            'mount_target' => $mountTarget,
            'used_bytes' => 85 * (1024 ** 3), // 85 GiB
            'total_bytes' => 100 * (1024 ** 3), // 100 GiB
            'recorded_at' => Carbon::now(),
        ]);

        $buildApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'build-app',
            'slug' => 'build',
        ]);

        // Build cache and logs are classified as PERSISTENT so their growth (21 GB, 4 GB)
        // is below the PERSISTENT volume-growth threshold (6 GB) — wait, 21 > 6 and 4 < 6.
        // To avoid spurious volume-growth alerts while still contributing to disk-usage
        // named causes, we mark them as not-backable (excluded from volume-growth scan).
        // This is a test-only workaround; in real usage such paths would be classified.
        $buildCache = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $buildApp->id,
            'name' => 'build cache',
            'mount_path' => '/build/cache',
            'host_path' => $mountTarget,
            'size_bytes' => 50 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => true, // excluded from volume-growth evaluation
        ]);

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 29 * (1024 ** 3), // 21 GiB less
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $buildCache->id,
            'size_bytes' => 50 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $logs = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $buildApp->id,
            'name' => 'logs',
            'mount_path' => '/var/log',
            'host_path' => $mountTarget,
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => false,
            'is_not_backable' => true, // excluded from volume-growth evaluation
        ]);

        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $logs->id,
            'size_bytes' => 6 * (1024 ** 3), // 4 GiB less
            'recorded_at' => $dayAgo,
        ]);
        StorageItemSizeSnapshot::factory()->create([
            'storage_item_id' => $logs->id,
            'size_bytes' => 10 * (1024 ** 3),
            'recorded_at' => Carbon::now(),
        ]);

        $alerts = $this->evaluator->evaluate($this->server);

        // Both mockup lines must be present verbatim
        $messages = $alerts->pluck('message')->toArray();
        expect($messages)->toContain('Jellyfin cache grew 35 GB in 24 hours ⚠')
            ->and($messages)->toContain('Disk at 85% — build cache: +21 GB, logs: +4 GB');
    });
});

describe('Required mount gone alert', function (): void {
    it('creates alert for stale PERSISTENT item with mount, server, and stale_since in message', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(1);
        $alert = $alerts->first();
        expect($alert->alert_type)->toBe(AlertType::REQUIRED_MOUNT_GONE)
            ->and($alert->storage_item_id)->toBe($staleItem->id)
            ->and($alert->message)->toContain('PostgreSQL data')
            ->and($alert->message)->toContain($this->server->name)
            ->and($alert->message)->toContain($staleItem->stale_since->format('Y-m-d'))
            ->and($alert->message)->toContain($staleItem->host_path ?? $staleItem->mount_path)
            ->and($alert->context['data_nature'])->toBe('persistent')
            ->and($alert->context['mount'])->toBe($staleItem->host_path ?? $staleItem->mount_path);
    });

    it('creates alert for stale REGENERATABLE item', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'redis',
            'slug' => 'redis',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Redis cache',
            'mount_path' => '/data',
            'host_path' => '/var/lib/docker/volumes/redis_data/_data',
            'size_bytes' => 5 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(1),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::REGENERATABLE,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(1);
        $alert = $alerts->first();
        expect($alert->alert_type)->toBe(AlertType::REQUIRED_MOUNT_GONE)
            ->and($alert->context['data_nature'])->toBe('regeneratable');
    });

    it('does not alert for stale DERIVED item', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'jellyfin',
            'slug' => 'jellyfin',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'Jellyfin cache',
            'mount_path' => '/cache',
            'host_path' => '/var/lib/docker/volumes/jellyfin_cache/_data',
            'size_bytes' => 35 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::DERIVED,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('does not alert for stale NOT_BACKABLE item', function (): void {
        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'Device node',
            'mount_path' => '/dev/sda',
            'host_path' => '/dev/sda',
            'size_bytes' => 100 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => true,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::NOT_BACKABLE,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('does not alert for stale UNRESOLVED item', function (): void {
        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'Unknown data',
            'mount_path' => '/unknown',
            'host_path' => '/var/lib/docker/volumes/unknown/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::UNRESOLVED,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('does not alert for non-stale PERSISTENT item', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $item = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => false,
            'stale_since' => null,
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $item->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('deduplicates within the configured dedup_hours (24h)', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        // First evaluation
        $alerts1 = $this->evaluator->evaluateRequiredMountGone($this->server);
        expect($alerts1)->toHaveCount(1);

        // Second evaluation within dedup window (24 hours)
        $alerts2 = $this->evaluator->evaluateRequiredMountGone($this->server);
        expect($alerts2)->toHaveCount(0);

        // Total alerts in DB should be 1
        expect(Alert::query()->where('server_id', $this->server->id)->count())->toBe(1);
    });

    it('allows new alert after dedup window expires', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        // Manually create an old alert outside the dedup window (25 hours ago)
        Alert::factory()->create([
            'server_id' => $this->server->id,
            'alert_type' => AlertType::REQUIRED_MOUNT_GONE,
            'storage_item_id' => $staleItem->id,
            'message' => 'Old alert',
            'dedup_key' => "required_mount_gone:{$staleItem->id}",
            'created_at' => Carbon::now()->subHours(25),
        ]);

        // First evaluation should create a new alert since the old one is outside the window
        $alerts1 = $this->evaluator->evaluateRequiredMountGone($this->server);
        expect($alerts1)->toHaveCount(1);

        // Second evaluation within dedup window should deduplicate
        $alerts2 = $this->evaluator->evaluateRequiredMountGone($this->server);
        expect($alerts2)->toHaveCount(0);

        // Total alerts in DB should be 2 (the old one + the new one)
        expect(Alert::query()->where('server_id', $this->server->id)->count())->toBe(2);
    });
});

describe('Combined evaluate() includes required mount gone', function (): void {
    it('evaluate() returns required mount gone alerts alongside others', function (): void {
        // Setup required mount gone (stale PERSISTENT)
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluate($this->server);

        $types = $alerts->pluck('alert_type')->map->value->toArray();
        expect($types)->toContain(AlertType::REQUIRED_MOUNT_GONE->value);
    });
});

describe('Required mount gone alert timezone', function (): void {
    it('formats stale_since in the user local timezone', function (): void {
        $user = User::factory()->create(['timezone' => 'Asia/Jerusalem']);
        $server = Server::factory()->create(['user_id' => $user->id]);

        $app = Application::factory()->create([
            'server_id' => $server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::parse('2026-01-15 22:30:00', 'UTC'),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $measurements = new StorageMeasurementStore;
        $evaluator = new AlertEvaluator($measurements);

        $alerts = $evaluator->evaluateRequiredMountGone($server);

        expect($alerts)->toHaveCount(1);
        $alert = $alerts->first();
        expect($alert->message)->toContain('2026-01-16');
    });
});

describe('Required mount gone alert excludes excluded applications', function (): void {
    it('produces no REQUIRED_MOUNT_GONE alert for a stale PERSISTENT item on an excluded application', function (): void {
        $excludedApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'excluded',
            'slug' => 'excluded',
            'compose_project' => null,
            'compose_working_dir' => null,
            'backup_excluded_at' => now(),
        ]);

        $excludedItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $excludedApp->id,
            'name' => 'Excluded data',
            'mount_path' => '/excluded',
            'host_path' => '/var/lib/docker/volumes/excluded/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $excludedItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('still produces an alert for a non-excluded stale PERSISTENT item', function (): void {
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
            'compose_project' => null,
            'compose_working_dir' => null,
            'backup_excluded_at' => null,
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(1);
    });

    it('excludes excluded app but keeps non-excluded when both present', function (): void {
        $excludedApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'excluded',
            'slug' => 'excluded',
            'compose_project' => null,
            'compose_working_dir' => null,
            'backup_excluded_at' => now(),
        ]);

        $excludedItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $excludedApp->id,
            'name' => 'Excluded data',
            'mount_path' => '/excluded',
            'host_path' => '/var/lib/docker/volumes/excluded/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $excludedItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
            'compose_project' => null,
            'compose_working_dir' => null,
            'backup_excluded_at' => null,
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(1)
            ->and($alerts->first()->storage_item_id)->toBe($staleItem->id);
    });
});

describe('Required mount gone alert excludes archived applications', function (): void {
    it('produces no REQUIRED_MOUNT_GONE alert for a stale PERSISTENT item on an archived application', function (): void {
        $archivedApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'dismissed',
            'slug' => 'dismissed',
            'compose_project' => null,
            'compose_working_dir' => null,
            'archived_at' => now(),
        ]);

        $archivedItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $archivedApp->id,
            'name' => 'Dismissed data',
            'mount_path' => '/dismissed',
            'host_path' => '/var/lib/docker/volumes/dismissed/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $archivedItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0);
    });

    it('still produces an alert for a stale PERSISTENT item on a non-archived application', function (): void {
        $activeApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'postgres',
            'slug' => 'postgres',
            'compose_project' => null,
            'compose_working_dir' => null,
            'archived_at' => null,
        ]);

        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $activeApp->id,
            'name' => 'PostgreSQL data',
            'mount_path' => '/var/lib/postgresql/data',
            'host_path' => '/var/lib/docker/volumes/pg_data/_data',
            'size_bytes' => 10 * (1024 ** 3),
            'is_stale' => true,
            'stale_since' => Carbon::now()->subDays(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(1);
    });
});

describe('Dismissed coverage-gap alerts', function (): void {
    it('a dismissed required_mount_gone key produces no new alert on the next evaluation', function (): void {
        $staleItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'name' => 'pg_data',
            'host_path' => '/var/lib/postgresql/data',
            'mount_path' => '/var/lib/postgresql/data',
            'is_stale' => true,
            'stale_since' => Carbon::now()->subHours(2),
            'is_not_backable' => false,
        ]);

        Classification::factory()->create([
            'storage_item_id' => $staleItem->id,
            'data_nature' => DataNature::PERSISTENT,
        ]);

        AlertDismissal::query()->create([
            'server_id' => $this->server->id,
            'dedup_key' => "required_mount_gone:{$staleItem->id}",
        ]);

        $alerts = $this->evaluator->evaluateRequiredMountGone($this->server);

        expect($alerts)->toHaveCount(0)
            ->and(Alert::query()->where('server_id', $this->server->id)->count())->toBe(0);
    });
});
