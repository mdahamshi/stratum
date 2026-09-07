<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscoveryService;

/**
 * Build a canned ServerExecutor whose execute() is dispatched on the exact
 * commands StorageDiscoveryService emits for the given host paths.
 *
 * Outputs are read from by-reference maps at call time, so a test can mutate
 * du / find / .backup-policy output between two discover() runs and observe the
 * update path. $dockerPs and $inspectOutput are by-reference too, so a test can
 * "remove" a container mid-sequence and observe stale handling.
 */
function cannedDiscoveryExecutor(
    Server $server,
    array $paths,
    array &$sizes,
    array &$cacheHits,
    array &$counts,
    array &$backupPolicies,
    string &$dockerPs,
    string &$inspectOutput,
    array &$executed,
    int $disconnectCount = 1,
): array {
    $cmd = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";

    $psCmd = 'docker ps -q';
    $inspectCmd = "docker inspect --format '{{json .}}' ".implode(' ', preg_split('/\s+/', trim($dockerPs)) ?: []);

    $duCommands = [];
    $cacheCommands = [];
    $countCommands = [];
    $backupPolicyCommands = [];

    foreach ($paths as $path) {
        $duCommands[$path] = 'du -sb '.$cmd($path);
        $cacheCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::CACHE_DIR_FIND_COMMAND);
        $countCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::SIGNAL_COUNTS_COMMAND);
        $backupPolicyCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::BACKUP_POLICY_FILE_COMMAND);
    }

    $expectedCommands = [$psCmd, $inspectCmd, ...array_values($duCommands)];

    foreach ($paths as $path) {
        $expectedCommands[] = $cacheCommands[$path];
        $expectedCommands[] = $countCommands[$path];
    }

    foreach ($paths as $path) {
        $expectedCommands[] = $backupPolicyCommands[$path];
    }

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (
            $psCmd,
            $duCommands,
            $cacheCommands,
            $countCommands,
            $backupPolicyCommands,
            &$dockerPs,
            &$inspectOutput,
            &$sizes,
            &$cacheHits,
            &$counts,
            &$backupPolicies,
            &$executed,
        ): CommandResult {
            $executed[] = $command;

            foreach ($duCommands as $path => $expected) {
                if ($command === $expected) {
                    return new CommandResult(0, $sizes[$path]);
                }
            }

            foreach ($cacheCommands as $path => $expected) {
                if ($command === $expected) {
                    return new CommandResult(0, $cacheHits[$path]);
                }
            }

            foreach ($countCommands as $path => $expected) {
                if ($command === $expected) {
                    return new CommandResult(0, $counts[$path]);
                }
            }

            foreach ($backupPolicyCommands as $path => $expected) {
                if ($command === $expected) {
                    return new CommandResult(0, $backupPolicies[$path]);
                }
            }

            if ($command === $psCmd) {
                return new CommandResult(0, $dockerPs);
            }

            $containerIds = preg_split('/\s+/', trim($dockerPs)) ?: [];
            $inspectCmd = "docker inspect --format '{{json .}}' ".implode(' ', $containerIds);

            if ($command === $inspectCmd) {
                return new CommandResult(0, $inspectOutput);
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->times($disconnectCount)
        ->with($server);

    return [$executor, $expectedCommands];
}

$paths = [
    'config' => '/var/lib/docker/volumes/jellyfin_config/_data',
    'cache' => '/var/lib/docker/volumes/jellyfin_cache/_data',
    'media' => '/mnt/media/jellyfin',
    'pgdata' => '/var/lib/docker/volumes/pgdata/_data',
];

$dockerPs = "e5b2f9c0a1d4\n9d81b4a2c7e0\n3c44a6e1b92f\n";

$inspectOutput = <<<'TXT'
{"Id":"e5b2f9c0a1d4","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{"com.docker.compose.project":"media","com.docker.compose.service":"jellyfin"}},"Mounts":[{"Type":"volume","Name":"jellyfin_config","Source":"/var/lib/docker/volumes/jellyfin_config/_data","Destination":"/config","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"volume","Name":"jellyfin_cache","Source":"/var/lib/docker/volumes/jellyfin_cache/_data","Destination":"/cache","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/mnt/media/jellyfin","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"9d81b4a2c7e0","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16-alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"pgdata","Source":"/var/lib/docker/volumes/pgdata/_data","Destination":"/var/lib/postgresql/data","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/dev/shm","Destination":"/dev/shm","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"3c44a6e1b92f","Name":"/transcode-worker","Config":{"Hostname":"transcode-worker","Image":"ghcr.io/home/ffmpeg-worker:release","Labels":{"com.docker.stack.namespace":"jobs"}},"Mounts":[{"Type":"tmpfs","Name":"","Source":"","Destination":"/scratch","Mode":"rw","RW":true,"Propagation":""},{"Type":"tmpfs","Name":"","Source":"","Destination":"/tmp","Mode":"rw","RW":true,"Propagation":""}]}
TXT;

$tmpfsFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/dev/shm', 'source' => 'tmpfs', 'fstype' => 'tmpfs', 'options' => 'rw,nosuid,nodev'],
    ]],
];

beforeEach(function (): void {
    $this->server = Server::factory()->create();
});

it('discovers applications and storage items end to end', function () use ($paths, $dockerPs, $inspectOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['config'] => "12582912\t{$paths['config']}\n",
        $paths['cache'] => "4096\t{$paths['cache']}\n",
        $paths['media'] => "10737418240\t{$paths['media']}\n",
        $paths['pgdata'] => "536870912\t{$paths['pgdata']}\n",
    ];
    $cacheHits = [
        $paths['config'] => "cache\ntmp\n",
        $paths['cache'] => ".cache\n",
        $paths['media'] => '',
        $paths['pgdata'] => '',
    ];
    $counts = [
        $paths['config'] => "file_count=2481\nrecently_modified=12\n",
        $paths['cache'] => "file_count=3\nrecently_modified=0\n",
        $paths['media'] => "file_count=921\nrecently_modified=0\n",
        $paths['pgdata'] => "file_count=183\nrecently_modified=4\n",
    ];
    $backupPolicies = [
        $paths['config'] => "persistent\n",
        $paths['cache'] => "cache\n",
        $paths['media'] => '',
        $paths['pgdata'] => '',
    ];
    $executed = [];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    expect($items)->toHaveCount(7)
        ->and($executed)->toBe($expectedCommands);

    $jellyfin = Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')->firstOrFail();
    $postgres = Application::where('server_id', $this->server->id)->where('container_name', 'postgres')->firstOrFail();
    $worker = Application::where('server_id', $this->server->id)->where('container_name', 'transcode-worker')->firstOrFail();

    expect(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and($jellyfin->image)->toBe('lscr.io/linuxserver/jellyfin:latest')
        ->and($jellyfin->slug)->toBe('jellyfin')
        ->and($jellyfin->name)->toBe('Jellyfin')
        ->and($jellyfin->metadata['labels']['com.docker.compose.service'])->toBe('jellyfin')
        ->and($postgres->slug)->toBe('postgres')
        ->and($worker->slug)->toBe('ffmpeg-worker')
        ->and($items->pluck('application_id')->unique()->count())->toBe(3);

    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    expect($config->application_id)->toBe($jellyfin->id)
        ->and($config->name)->toBe('jellyfin_config')
        ->and($config->docker_volume_name)->toBe('jellyfin_config')
        ->and($config->host_path)->toBe($paths['config'])
        ->and($config->backup_policy_declaration)->toBe('persistent')
        ->and($config->mount_type)->toBe(MountType::VOLUME)
        ->and($config->size_bytes)->toBe(12582912)
        ->and($config->is_tmpfs)->toBeFalse()
        ->and($config->cache_dir_hits)->toBe(['cache', 'tmp'])
        ->and($config->file_count)->toBe(2481)
        ->and($config->recently_modified_file_count)->toBe(12);

    $cache = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/cache')->firstOrFail();
    expect($cache->application_id)->toBe($jellyfin->id)
        ->and($cache->name)->toBe('jellyfin_cache')
        ->and($cache->docker_volume_name)->toBe('jellyfin_cache')
        ->and($cache->mount_type)->toBe(MountType::VOLUME)
        ->and($cache->backup_policy_declaration)->toBe('cache')
        ->and($cache->size_bytes)->toBe(4096)
        ->and($cache->cache_dir_hits)->toBe(['.cache'])
        ->and($cache->file_count)->toBe(3);

    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();
    expect($media->application_id)->toBe($jellyfin->id)
        ->and($media->name)->toBe('jellyfin')
        ->and($media->docker_volume_name)->toBeNull()
        ->and($media->host_path)->toBe($paths['media'])
        ->and($media->mount_type)->toBe(MountType::BIND)
        ->and($media->backup_policy_declaration)->toBeNull()
        ->and($media->size_bytes)->toBe(10737418240)
        ->and($media->cache_dir_hits)->toBe([]);

    $pgdata = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/postgresql/data')->firstOrFail();
    expect($pgdata->application_id)->toBe($postgres->id)
        ->and($pgdata->name)->toBe('pgdata')
        ->and($pgdata->docker_volume_name)->toBe('pgdata')
        ->and($pgdata->mount_type)->toBe(MountType::VOLUME)
        ->and($pgdata->backup_policy_declaration)->toBeNull()
        ->and($pgdata->size_bytes)->toBe(536870912)
        ->and($pgdata->is_tmpfs)->toBeFalse();

    $devShm = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/dev/shm')->firstOrFail();
    expect($devShm->application_id)->toBe($postgres->id)
        ->and($devShm->host_path)->toBe('/dev/shm')
        ->and($devShm->docker_volume_name)->toBeNull()
        ->and($devShm->mount_type)->toBe(MountType::BIND)
        ->and($devShm->is_tmpfs)->toBeTrue()
        ->and($devShm->backup_policy_declaration)->toBeNull()
        ->and($devShm->size_bytes)->toBeNull();

    $scratch = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/scratch')->firstOrFail();
    expect($scratch->application_id)->toBe($worker->id)
        ->and($scratch->host_path)->toBeNull()
        ->and($scratch->docker_volume_name)->toBeNull()
        ->and($scratch->mount_type)->toBe(MountType::TMPFS)
        ->and($scratch->is_tmpfs)->toBeTrue()
        ->and($scratch->backup_policy_declaration)->toBeNull()
        ->and($scratch->size_bytes)->toBeNull();

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7);
});

it('never du/find on tmpfs mounts, which have no host-side data', function () use ($paths, $dockerPs, $inspectOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['config'] => "1\t{$paths['config']}\n",
        $paths['cache'] => "1\t{$paths['cache']}\n",
        $paths['media'] => "1\t{$paths['media']}\n",
        $paths['pgdata'] => "1\t{$paths['pgdata']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    expect(collect($executed)->every(
        fn (string $command): bool => ! str_contains($command, '/scratch') && ! str_contains($command, '/dev/shm'),
    ))->toBeTrue()
        ->and($executor->shouldHaveReceived('disconnect')->once());
});

it('updates existing records on a re-run instead of duplicating', function () use ($paths, $dockerPs, $inspectOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['config'] => "12582912\t{$paths['config']}\n",
        $paths['cache'] => "4096\t{$paths['cache']}\n",
        $paths['media'] => "10737418240\t{$paths['media']}\n",
        $paths['pgdata'] => "536870912\t{$paths['pgdata']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);
    $configId = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail()->id;

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(3);

    $sizes[$paths['config']] = "13000000\t{$paths['config']}\n";
    $cacheHits[$paths['media']] = "tmp\n";
    $backupPolicies[$paths['media']] = "persistent\n";

    $service->discover($this->server);

    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and($config->id)->toBe($configId)
        ->and($config->size_bytes)->toBe(13000000)
        ->and($media->cache_dir_hits)->toBe(['tmp'])
        ->and($media->backup_policy_declaration)->toBe('persistent');
});

it('returns an empty collection and writes nothing when no containers run', function () use ($paths, $inspectOutput): void {
    $sizes = [];
    $cacheHits = [];
    $counts = [];
    $backupPolicies = [];
    $executed = [];
    $emptyPs = '';

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $emptyPs, $inspectOutput, $executed,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    expect($items)->toHaveCount(0)
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(0)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(0);
});

it('keeps two containers sharing a mount_path as separate items, not collapsed', function (): void {
    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_alpha","Source":"/var/lib/docker/volumes/vol_alpha/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_beta","Source":"/var/lib/docker/volumes/vol_beta/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'alpha' => '/var/lib/docker/volumes/vol_alpha/_data',
        'beta' => '/var/lib/docker/volumes/vol_beta/_data',
    ];
    $sizes = [
        $paths['alpha'] => "100\t{$paths['alpha']}\n",
        $paths['beta'] => "200\t{$paths['beta']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $alpha = Application::where('server_id', $this->server->id)->where('container_name', 'alpha')->firstOrFail();
    $beta = Application::where('server_id', $this->server->id)->where('container_name', 'beta')->firstOrFail();

    $items = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->get();

    expect($items)->toHaveCount(2)
        ->and($items->pluck('application_id')->all())->toBe([$alpha->id, $beta->id])
        ->and($items->pluck('is_stale'))->each->toBeFalse();

    $alphaItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->where('application_id', $alpha->id)->firstOrFail();
    $betaItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->where('application_id', $beta->id)->firstOrFail();

    expect($alphaItem->host_path)->toBe($paths['alpha'])
        ->and($alphaItem->size_bytes)->toBe(100)
        ->and($betaItem->host_path)->toBe($paths['beta'])
        ->and($betaItem->size_bytes)->toBe(200)
        ->and($alphaItem->id)->not->toBe($betaItem->id);
});

it('stales items whose container disappears and leaves remaining items untouched', function (): void {
    $dockerPs = "alpha\nbeta\n";

    $fullInspect = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_alpha","Source":"/var/lib/docker/volumes/vol_alpha/_data","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_beta","Source":"/var/lib/docker/volumes/vol_beta/_data","Destination":"/var/lib/beta","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;
    $inspectOutput = $fullInspect;

    $paths = [
        'alpha' => '/var/lib/docker/volumes/vol_alpha/_data',
        'beta' => '/var/lib/docker/volumes/vol_beta/_data',
    ];
    $sizes = [
        $paths['alpha'] => "100\t{$paths['alpha']}\n",
        $paths['beta'] => "200\t{$paths['beta']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(2);

    $dockerPs = "alpha\n";
    $inspectOutput = strstr($fullInspect, "\n", true)."\n";
    $sizes[$paths['alpha']] = "150\t{$paths['alpha']}\n";

    $service->discover($this->server);

    $alphaItem = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/opt/data')->firstOrFail();
    $betaItem = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(2)
        ->and($betaItem->is_stale)->toBeTrue()
        ->and($alphaItem->is_stale)->toBeFalse()
        ->and($alphaItem->size_bytes)->toBe(150);
});

it('un-stales a reappearing container on a later run', function (): void {
    $alphaInspect = '{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_alpha","Source":"/var/lib/docker/volumes/vol_alpha/_data","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}';

    $betaInspect = '{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_beta","Source":"/var/lib/docker/volumes/vol_beta/_data","Destination":"/var/lib/beta","Driver":"local","Mode":"","RW":true,"Propagation":""}]}';

    $dockerPs = "alpha\nbeta\n";
    $inspectOutput = $alphaInspect."\n".$betaInspect."\n";

    $paths = [
        'alpha' => '/var/lib/docker/volumes/vol_alpha/_data',
        'beta' => '/var/lib/docker/volumes/vol_beta/_data',
    ];
    $sizes = [
        $paths['alpha'] => "100\t{$paths['alpha']}\n",
        $paths['beta'] => "200\t{$paths['beta']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dockerPs, $inspectOutput, $executed, disconnectCount: 3,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);

    $dockerPs = "alpha\n";
    $inspectOutput = $alphaInspect."\n";

    $service->discover($this->server);

    $staleBeta = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect($staleBeta->is_stale)->toBeTrue();

    $dockerPs = "alpha\nbeta\n";
    $inspectOutput = $alphaInspect."\n".$betaInspect."\n";

    $service->discover($this->server);

    $betaItem = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect($betaItem->is_stale)->toBeFalse()
        ->and($betaItem->size_bytes)->toBe(200)
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(2);
});

it('leaves an item unresolved when its per-item command times out and continues with the rest', function (): void {
    $alphaPath = '/var/lib/docker/volumes/vol_alpha/_data';
    $betaPath = '/var/lib/docker/volumes/vol_beta/_data';

    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_alpha","Source":"/var/lib/docker/volumes/vol_alpha/_data","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_beta","Source":"/var/lib/docker/volumes/vol_beta/_data","Destination":"/var/lib/beta","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $alphaDu = 'du -sb '.$quote($alphaPath);
    $betaDu = 'du -sb '.$quote($betaPath);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($alphaDu, $betaDu, $betaPath, $dockerPs, $inspectOutput): CommandResult {
            if ($command === $alphaDu) {
                throw new TimeoutException("SSH command timed out: {$alphaDu}");
            }

            if ($command === $betaDu) {
                return new CommandResult(0, "200\t{$betaPath}\n");
            }

            if ($command === 'docker ps -q') {
                return new CommandResult(0, $dockerPs);
            }

            if (str_starts_with($command, 'docker inspect --format')) {
                return new CommandResult(0, $inspectOutput);
            }

            return new CommandResult(0, '');
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with($this->server);

    (new StorageDiscoveryService($executor))->discover($this->server);

    $alphaItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/data')->firstOrFail();
    $betaItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect($alphaItem->size_bytes)->toBeNull()
        ->and($betaItem->size_bytes)->toBe(200);
});
