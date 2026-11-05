<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\DiskUsageSnapshot;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\StorageItemSizeSnapshot;
use App\Services\Measurements\StorageMeasurementCollector;
use App\Services\Measurements\StorageMeasurementStore;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create(['connection_status' => 'connected']);
    $this->application = Application::factory()->create(['server_id' => $this->server->id]);
});

function makeFakeExecutor(array $stubs): ServerExecutor
{
    return new class($stubs) implements ServerExecutor
    {
        /** @var array<string, callable> */
        private array $stubs;

        /** @var array<int, string> */
        public array $calls = [];

        /** @param  array<string, callable>  $stubs  command-string => fn(server,command,timeout?) => CommandResult */
        public function __construct(array $stubs)
        {
            $this->stubs = $stubs;
        }

        public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
        {
            $this->calls[] = $command;

            foreach ($this->stubs as $pattern => $handler) {
                if (str_contains($command, $pattern)) {
                    return $handler($server, $command, $timeoutSeconds);
                }
            }

            return new CommandResult(1, '', 'unmatched command: '.$command);
        }

        public function disconnect(Server $server): void
        {
            //
        }
    };
}

it('records item sizes for bind mounts and disk usage via the store', function (): void {
    $bindItem = StorageItem::factory()->forApplication($this->application, 'test-bind', '/data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data',
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
        'is_not_backable' => false,
        'is_stale' => false,
    ]);

    $volumeItem = StorageItem::factory()->forApplication($this->application, 'test-volume', '/var/lib/docker/volumes/vol1/_data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/var/lib/docker/volumes/vol1/_data',
        'docker_volume_name' => 'vol1',
        'mount_type' => MountType::VOLUME,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, "1073741824\t/mnt/data\n", ''),
        'docker system df' => fn () => new CommandResult(0, "Local Volumes space usage:\nVOLUME NAME                LINKS     SIZE\nvol1                1         2.15 GB\n", ''),
        'df -B1' => fn () => new CommandResult(0, "Filesystem     1B-blocks      Used Available Capacity Mounted on\n/dev/sda1      1000000000000 500000000000 500000000000 50% /mnt/data\n", ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);

    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(1)
        ->and($result['volumes_measured'])->toBe(1)
        ->and($result['mounts_measured'])->toBe(1);

    $bindSnap = StorageItemSizeSnapshot::where('storage_item_id', $bindItem->id)->first();
    expect($bindSnap->size_bytes)->toBe(1073741824);

    $volSnap = StorageItemSizeSnapshot::where('storage_item_id', $volumeItem->id)->first();
    expect($volSnap->size_bytes)->toBeGreaterThan(0);

    $diskSnap = DiskUsageSnapshot::where('server_id', $this->server->id)->where('mount_target', '/mnt/data')->first();
    expect($diskSnap)->not->toBeNull()
        ->and($diskSnap->used_bytes)->toBe(500000000000)
        ->and($diskSnap->total_bytes)->toBe(1000000000000);
});

it('skips stale items', function (): void {
    StorageItem::factory()->forApplication($this->application, 'stale-bind', '/data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/stale',
        'mount_type' => MountType::BIND,
        'is_stale' => true,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, '', ''),
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(0)
        ->and($result['volumes_measured'])->toBe(0)
        ->and($executor->calls)->not->toContain('du -sb');
});

it('skips tmpfs items', function (): void {
    StorageItem::factory()->forApplication($this->application, 'tmpfs', '/tmp')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/tmpfs',
        'mount_type' => MountType::TMPFS,
        'is_tmpfs' => true,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, '', ''),
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(0)
        ->and($result['volumes_measured'])->toBe(0)
        ->and($executor->calls)->not->toContain('du -sb');
});

it('skips not-backable items', function (): void {
    StorageItem::factory()->forApplication($this->application, 'device', '/dev/sda')->create([
        'server_id' => $this->server->id,
        'host_path' => '/dev/sda',
        'mount_type' => MountType::BIND,
        'is_not_backable' => true,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, '', ''),
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(0)
        ->and($result['volumes_measured'])->toBe(0)
        ->and($executor->calls)->not->toContain('du -sb');
});

it('fail-soft on du timeout leaves bind sizes unrecorded', function (): void {
    $bindItem = StorageItem::factory()->forApplication($this->application, 'test-bind', '/data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data',
        'mount_type' => MountType::BIND,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => throw new TimeoutException('du timed out'),
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(0)
        ->and($result['volumes_measured'])->toBe(0)
        ->and($result['mounts_measured'])->toBe(0);

    expect(StorageItemSizeSnapshot::where('storage_item_id', $bindItem->id)->count())->toBe(0);
});

it('fail-soft on docker df timeout leaves volume sizes unrecorded', function (): void {
    $volumeItem = StorageItem::factory()->forApplication($this->application, 'test-volume', '/var/lib/docker/volumes/vol1/_data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/var/lib/docker/volumes/vol1/_data',
        'docker_volume_name' => 'vol1',
        'mount_type' => MountType::VOLUME,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'docker system df' => fn () => throw new TimeoutException('df -v timed out'),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['volumes_measured'])->toBe(0);
    expect(StorageItemSizeSnapshot::where('storage_item_id', $volumeItem->id)->count())->toBe(0);
});

it('fail-soft on df timeout leaves disk usage unrecorded', function (): void {
    $executor = makeFakeExecutor([
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => throw new TimeoutException('df timed out'),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['mounts_measured'])->toBe(0);
    expect(DiskUsageSnapshot::where('server_id', $this->server->id)->count())->toBe(0);
});

it('records multiple bind mounts in one batched du call', function (): void {
    $item1 = StorageItem::factory()->forApplication($this->application, 'bind1', '/data1')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data1',
        'mount_type' => MountType::BIND,
        'is_stale' => false,
    ]);

    $item2 = StorageItem::factory()->forApplication($this->application, 'bind2', '/data2')->create([
        'server_id' => $this->server->id,
        'host_path' => '/mnt/data2',
        'mount_type' => MountType::BIND,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, "1000000000\t/mnt/data1\n2000000000\t/mnt/data2\n", ''),
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(2);

    $snap1 = StorageItemSizeSnapshot::where('storage_item_id', $item1->id)->first();
    $snap2 = StorageItemSizeSnapshot::where('storage_item_id', $item2->id)->first();
    expect($snap1->size_bytes)->toBe(1000000000)
        ->and($snap2->size_bytes)->toBe(2000000000);
});

it('sizes a bind at a Docker volume root from df-v and keeps it out of the du batch', function (): void {
    $item = StorageItem::factory()->forApplication($this->application, 'app-data', '/opt/app/data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/var/lib/docker/volumes/app_data/_data',
        'docker_volume_name' => null,
        'mount_type' => MountType::BIND,
        'is_tmpfs' => false,
        'is_not_backable' => false,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'du -sb' => fn () => new CommandResult(0, '', ''),
        'docker system df' => fn () => new CommandResult(0, "Local Volumes space usage:\nVOLUME NAME   LINKS   SIZE\napp_data 1 100 B\n", ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['items_measured'])->toBe(0)
        ->and($result['volumes_measured'])->toBe(1);

    $snap = StorageItemSizeSnapshot::where('storage_item_id', $item->id)->first();
    expect($snap)->not->toBeNull()
        ->and($snap->size_bytes)->toBe(100);

    // Root-locked volume roots never enter the batched du.
    expect(collect($executor->calls)->filter(fn (string $c): bool => str_starts_with($c, 'du -sb'))->isEmpty())->toBeTrue();
});

it('records multiple volumes in one docker df -v call', function (): void {
    $vol1 = StorageItem::factory()->forApplication($this->application, 'vol1', '/var/lib/docker/volumes/vol1/_data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/var/lib/docker/volumes/vol1/_data',
        'docker_volume_name' => 'vol1',
        'mount_type' => MountType::VOLUME,
        'is_stale' => false,
    ]);

    $vol2 = StorageItem::factory()->forApplication($this->application, 'vol2', '/var/lib/docker/volumes/vol2/_data')->create([
        'server_id' => $this->server->id,
        'host_path' => '/var/lib/docker/volumes/vol2/_data',
        'docker_volume_name' => 'vol2',
        'mount_type' => MountType::VOLUME,
        'is_stale' => false,
    ]);

    $executor = makeFakeExecutor([
        'docker system df' => fn () => new CommandResult(0, "Local Volumes space usage:\nVOLUME NAME                LINKS     SIZE\nvol1                1         1.0 GB\nvol2                1         2.0 GB\n", ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['volumes_measured'])->toBe(2);

    $snap1 = StorageItemSizeSnapshot::where('storage_item_id', $vol1->id)->first();
    $snap2 = StorageItemSizeSnapshot::where('storage_item_id', $vol2->id)->first();
    expect($snap1->size_bytes)->toBe(1073741824)
        ->and($snap2->size_bytes)->toBe(2147483648);
});

it('handles empty df output gracefully', function (): void {
    $executor = makeFakeExecutor([
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, '', ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['mounts_measured'])->toBe(0);
});

it('parses df output with various filesystem names', function (): void {
    $executor = makeFakeExecutor([
        'docker system df' => fn () => new CommandResult(0, '', ''),
        'df -B1' => fn () => new CommandResult(0, "Filesystem     1B-blocks      Used Available Capacity Mounted on\n/dev/mapper/vg0-root  500000000000 250000000000 250000000000 50% /\n/dev/sdb1      2000000000000 1000000000000 1000000000000 50% /mnt/data\ntmpfs          1000000000  50000000   950000000  5% /run\n", ''),
    ]);

    $store = new StorageMeasurementStore;
    $collector = new StorageMeasurementCollector($executor, $store);
    $result = $collector->collect($this->server);

    expect($result['mounts_measured'])->toBe(3);

    $snapshots = DiskUsageSnapshot::where('server_id', $this->server->id)->get();
    expect($snapshots)->toHaveCount(3);
    $targets = $snapshots->pluck('mount_target')->sort()->values()->all();
    expect($targets)->toBe(['/', '/mnt/data', '/run']);
    $rootSnapshot = $snapshots->firstWhere('mount_target', '/');
    expect($rootSnapshot->filesystem)->toBe('/dev/mapper/vg0-root');
});
