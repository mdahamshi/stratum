<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Enums\SizeUnresolvedReason;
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
 * du / find / .backup-policy / df output between two discover() runs and observe
 * the update path. $dockerPs and $inspectOutput are by-reference too, so a test
 * can "remove" a container mid-sequence and observe stale handling.
 *
 * $sizes holds ONLY bind host-paths → `du -sb` output (named volumes are sized
 * via the once-per-run `docker system df -v` fixture in $dfOutput instead).
 */
function cannedDiscoveryExecutor(
    Server $server,
    array $paths,
    array &$sizes,
    array &$cacheHits,
    array &$counts,
    array &$backupPolicies,
    string &$dfOutput,
    string &$dockerPs,
    string &$inspectOutput,
    array &$executed,
    int $disconnectCount = 1,
): array {
    $cmd = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";

    $psCmd = 'docker ps -q';
    $inspectCmd = "docker inspect --format '{{json .}}' ".implode(' ', preg_split('/\s+/', trim($dockerPs)) ?: []);
    $dfCmd = 'docker system df -v';

    // Named volumes are sized by df-v (not du), so the du commands come from the
    // bind-only $sizes map. cache/count/.backup-policy still run for every
    // non-tmpfs, host_path-present item — volume items included.
    $duCommands = [];
    $cacheCommands = [];
    $countCommands = [];
    $backupPolicyCommands = [];

    foreach (array_keys($sizes) as $path) {
        $duCommands[$path] = 'du -sb '.$cmd($path);
    }

    foreach ($paths as $path) {
        $cacheCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::CACHE_DIR_FIND_COMMAND);
        $countCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::SIGNAL_COUNTS_COMMAND);
        $backupPolicyCommands[$path] = str_replace('{path}', $cmd($path), StorageDiscoveryService::BACKUP_POLICY_FILE_COMMAND);
    }

    $expectedCommands = [$psCmd, $inspectCmd, $dfCmd, ...array_values($duCommands)];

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
            $dfCmd,
            $duCommands,
            $cacheCommands,
            $countCommands,
            $backupPolicyCommands,
            &$dfOutput,
            &$dockerPs,
            &$inspectOutput,
            &$sizes,
            &$cacheHits,
            &$counts,
            &$backupPolicies,
            &$executed,
        ): CommandResult {
            $executed[] = $command;

            if ($command === $dfCmd) {
                return new CommandResult(0, $dfOutput);
            }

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

$dfOutput = <<<'TXT'
Images space usage:

REPOSITORY TAG IMAGE ID CREATED SIZE
postgres 16-alpine a1b2c3d4e5f6 2h 512 MB

Containers space usage:

CONTAINER ID IMAGE COMMAND LOCAL VOLUMES SIZE CREATED STATUS NAMES
e5b2f9c0a1d4 jellyfin "jellyfin" 2 11 MB 2h Up 2h jellyfin

Local Volumes space usage:

NAME LINKS SIZE
jellyfin_config 2 12 MB
jellyfin_cache 0 4 kB
pgdata 1 512 MB

Build Cache usage:

ID PARENT TYPE SIZE
q9h6f4k2m3j7 Source 11 MB
TXT;

$tmpfsFindmnt = [
    ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
        ['target' => '/dev/shm', 'source' => 'tmpfs', 'fstype' => 'tmpfs', 'options' => 'rw,nosuid,nodev'],
    ]],
];

beforeEach(function (): void {
    $this->server = Server::factory()->create();
});

it('discovers applications and storage items end to end', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['media'] => "10737418240\t{$paths['media']}\n",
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
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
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
        ->and($config->size_unresolved_reason)->toBeNull()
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
        ->and($cache->size_unresolved_reason)->toBeNull()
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
        ->and($media->size_unresolved_reason)->toBeNull()
        ->and($media->cache_dir_hits)->toBe([]);

    $pgdata = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/postgresql/data')->firstOrFail();
    expect($pgdata->application_id)->toBe($postgres->id)
        ->and($pgdata->name)->toBe('pgdata')
        ->and($pgdata->docker_volume_name)->toBe('pgdata')
        ->and($pgdata->mount_type)->toBe(MountType::VOLUME)
        ->and($pgdata->backup_policy_declaration)->toBeNull()
        ->and($pgdata->size_bytes)->toBe(536870912)
        ->and($pgdata->size_unresolved_reason)->toBeNull()
        ->and($pgdata->is_tmpfs)->toBeFalse();

    $devShm = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/dev/shm')->firstOrFail();
    expect($devShm->application_id)->toBe($postgres->id)
        ->and($devShm->host_path)->toBe('/dev/shm')
        ->and($devShm->docker_volume_name)->toBeNull()
        ->and($devShm->mount_type)->toBe(MountType::BIND)
        ->and($devShm->is_tmpfs)->toBeTrue()
        ->and($devShm->backup_policy_declaration)->toBeNull()
        ->and($devShm->size_bytes)->toBeNull()
        ->and($devShm->size_unresolved_reason)->toBe(SizeUnresolvedReason::TMPFS);

    $scratch = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/scratch')->firstOrFail();
    expect($scratch->application_id)->toBe($worker->id)
        ->and($scratch->host_path)->toBeNull()
        ->and($scratch->docker_volume_name)->toBeNull()
        ->and($scratch->mount_type)->toBe(MountType::TMPFS)
        ->and($scratch->is_tmpfs)->toBeTrue()
        ->and($scratch->backup_policy_declaration)->toBeNull()
        ->and($scratch->size_bytes)->toBeNull()
        ->and($scratch->size_unresolved_reason)->toBe(SizeUnresolvedReason::TMPFS);

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7);
});

it('never du/find on tmpfs mounts, which have no host-side data', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['media'] => "1\t{$paths['media']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    expect(collect($executed)->every(
        fn (string $command): bool => ! str_contains($command, '/scratch') && ! str_contains($command, '/dev/shm'),
    ))->toBeTrue()
        ->and($executor->shouldHaveReceived('disconnect')->once());
});

it('updates existing records on a re-run instead of duplicating', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $tmpfsFindmnt, 'df' => []],
    ]);

    $sizes = [
        $paths['media'] => "10737418240\t{$paths['media']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);
    $configId = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail()->id;

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(3);

    // /config is a named volume, so its re-run size change flows through the
    // df-v fixture (12 MB → 13 MB = 13631488), not the du map.
    $dfOutput = str_replace(' 12 MB', ' 13 MB', $dfOutput);
    $cacheHits[$paths['media']] = "tmp\n";
    $backupPolicies[$paths['media']] = "persistent\n";

    $service->discover($this->server);

    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(7)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and($config->id)->toBe($configId)
        ->and($config->size_bytes)->toBe(13631488)
        ->and($media->cache_dir_hits)->toBe(['tmp'])
        ->and($media->backup_policy_declaration)->toBe('persistent');
});

it('returns an empty collection and writes nothing when no containers run', function () use ($paths, $inspectOutput): void {
    $sizes = [];
    $cacheHits = [];
    $counts = [];
    $backupPolicies = [];
    $dfOutput = '';
    $executed = [];
    $emptyPs = '';

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $emptyPs, $inspectOutput, $executed,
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
    // Both mounts are named volumes — sized from df-v, so there is no du map.
    $sizes = [];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

NAME LINKS SIZE
vol_alpha 1 100 B
vol_beta 1 200 B
TXT;
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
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
    // Both mounts are named volumes — sized from df-v, so there is no du map.
    $sizes = [];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

NAME LINKS SIZE
vol_alpha 1 150 B
vol_beta 1 200 B
TXT;
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);

    expect(StorageItem::where('server_id', $this->server->id)->count())->toBe(2);

    $dockerPs = "alpha\n";
    $inspectOutput = strstr($fullInspect, "\n", true)."\n";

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
    // Both mounts are named volumes — sized from df-v, so there is no du map.
    $sizes = [];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

NAME LINKS SIZE
vol_alpha 1 100 B
vol_beta 1 200 B
TXT;
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 3,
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
    // Bind mounts — the per-item du path (named volumes are sized by df-v, which
    // is once-per-run and has its own fail-soft handling).
    $alphaPath = '/srv/data/alpha';
    $betaPath = '/srv/data/beta';

    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/alpha","Destination":"/opt/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/beta","Destination":"/var/lib/beta","Mode":"","RW":true,"Propagation":"rprivate"}]}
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
        ->and($alphaItem->size_unresolved_reason)->toBe(SizeUnresolvedReason::DU_TIMED_OUT)
        ->and($betaItem->size_bytes)->toBe(200)
        ->and($betaItem->size_unresolved_reason)->toBeNull();
});

it('sizes a null-mount_type legacy mount via du, never via df-v', function (): void {
    // A Docker mount Type that MountType::tryFrom can't map (e.g. Windows-style
    // "npipe") lands as mount_type = null — the analog of a pre-column legacy
    // StorageItem. It must fall through to the bind/du path, and must NOT trigger
    // a df-v invocation (null mount_type is not a named volume).
    $legacyPath = '/srv/legacy/data';
    $dockerPs = "legacy\n";

    $inspectOutput = <<<'TXT'
{"Id":"legacy","Name":"/legacy","Config":{"Hostname":"legacy","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"npipe","Name":"","Source":"/srv/legacy/data","Destination":"/data","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $legacyDu = 'du -sb '.$quote($legacyPath);
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($legacyDu, $legacyPath, $dockerPs, $inspectOutput, &$executed): CommandResult {
            $executed[] = $command;

            if ($command === $legacyDu) {
                return new CommandResult(0, "4096\t{$legacyPath}\n");
            }

            if ($command === 'docker ps -q') {
                return new CommandResult(0, $dockerPs);
            }

            if (str_starts_with($command, 'docker inspect --format')) {
                return new CommandResult(0, $inspectOutput);
            }

            // find/count/.backup-policy read back nothing meaningful; df-v is
            // NOT expected here and its absence is asserted below via $executed.
            return new CommandResult(0, '');
        });

    $executor->shouldReceive('disconnect')
        ->once()
        ->with($this->server);

    (new StorageDiscoveryService($executor))->discover($this->server);

    $item = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    expect($item->mount_type)->toBeNull()
        ->and($item->docker_volume_name)->toBeNull()
        ->and($item->size_bytes)->toBe(4096);

    // No volume items → df-v must never run.
    expect(collect($executed)->doesntContain('docker system df -v'))->toBeTrue();
});

it('leaves volume sizes unresolved for a run when docker system df -v times out, bind mounts still size', function (): void {
    // df -v traverses every volume's filesystem and can exceed the SSH deadline.
    // Fail-soft: the run continues — the bind mount still sizes via du, the
    // volume row stays unresolved, and nothing throws.
    $volPath = '/var/lib/docker/volumes/jellyfin_config/_data';
    $mediaPath = '/mnt/media/jellyfin';

    $dockerPs = "jellyfin\n";

    $inspectOutput = <<<'TXT'
{"Id":"jellyfin","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"jellyfin_config","Source":"/var/lib/docker/volumes/jellyfin_config/_data","Destination":"/config","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/mnt/media/jellyfin","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $mediaDu = 'du -sb '.$quote($mediaPath);
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($mediaDu, $mediaPath, $dockerPs, $inspectOutput, &$executed): CommandResult {
            $executed[] = $command;

            if ($command === 'docker system df -v') {
                throw new TimeoutException('SSH command timed out: docker system df -v');
            }

            if ($command === $mediaDu) {
                return new CommandResult(0, "10737418240\t{$mediaPath}\n");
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

    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();

    expect($config->size_bytes)->toBeNull()
        ->and($config->size_unresolved_reason)->toBe(SizeUnresolvedReason::DF_TIMED_OUT)
        ->and($media->size_bytes)->toBe(10737418240)
        ->and($media->size_unresolved_reason)->toBeNull();

    // df-v issued exactly once (seen in the timeout throw path).
    expect(collect($executed)->filter(fn (string $c): bool => $c === 'docker system df -v')->count())->toBe(1);
});

it('marks a path-style bind under /var/lib/docker/volumes/ as DOCKER_INTERNAL_PATH when du reports nothing', function (): void {
    // Case A from the diagnosis: a compose file bind-mounts the *volume dir itself*
    // (`/var/lib/docker/volumes/immich_db:/container/dest`). Docker inspects this as
    // `Type: bind` + `Name: ''`, so docker_volume_name is null and the du branch runs.
    // The dir is root-owned; `du` emits nothing parseable on stdout (Permission denied
    // on stderr), DuSizeParser returns null, and the volume isn't in df-v either. There
    // is no non-root data source — leave unsized but say why.
    $dbPath = '/var/lib/docker/volumes/immich_db';
    $dockerPs = "immich\n";

    $inspectOutput = <<<'TXT'
{"Id":"immich","Name":"/immich_server","Config":{"Hostname":"immich_server","Image":"ghcr.io/immich-app/immich-server:release","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/immich_db","Destination":"/var/lib/postgresql/data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/immich_redis","Destination":"/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $dbDu = 'du -sb '.$quote($dbPath);
    $redisPath = '/var/lib/docker/volumes/immich_redis';
    $redisDu = 'du -sb '.$quote($redisPath);
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($dbDu, $redisDu, $dockerPs, $inspectOutput, &$executed): CommandResult {
            $executed[] = $command;

            if ($command === $dbDu || $command === $redisDu) {
                // Root-owned dir: only stderr gets "Permission denied", stdout stays empty.
                return new CommandResult(0, '');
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

    $db = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/postgresql/data')->firstOrFail();
    $redis = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    expect($db->mount_type)->toBe(MountType::BIND)
        ->and($db->size_bytes)->toBeNull()
        ->and($db->size_unresolved_reason)->toBe(SizeUnresolvedReason::DOCKER_INTERNAL_PATH)
        ->and($redis->size_bytes)->toBeNull()
        ->and($redis->size_unresolved_reason)->toBe(SizeUnresolvedReason::DOCKER_INTERNAL_PATH);

    // No named volumes → df-v must never run.
    expect(collect($executed)->doesntContain('docker system df -v'))->toBeTrue();
});

it('marks a VOLUME row whose docker_volume_name is absent from the df-v map as VOLUME_MISSING_FROM_DF', function (): void {
    // A named volume that isn't in this run's df-v output (vanished between inspect
    // and df, or an unparseable row) stays unresolved — never falls back to du on the
    // root-locked path. df-v still runs exactly once for the run.
    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_present","Source":"/var/lib/docker/volumes/vol_present/_data","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_ghost","Source":"/var/lib/docker/volumes/vol_ghost/_data","Destination":"/var/lib/beta","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'alpha' => '/var/lib/docker/volumes/vol_present/_data',
        'beta' => '/var/lib/docker/volumes/vol_ghost/_data',
    ];
    // vol_present is in the df map; vol_ghost is not.
    $dfOutput = <<<'TXT'
Local Volumes space usage:

NAME LINKS SIZE
vol_present 1 100 B
TXT;
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];
    // Both mounts are named volumes — sized from df-v, so there is no du map.
    $sizes = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $present = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/data')->firstOrFail();
    $ghost = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect($present->size_bytes)->toBe(100)
        ->and($present->size_unresolved_reason)->toBeNull()
        ->and($ghost->size_bytes)->toBeNull()
        ->and($ghost->size_unresolved_reason)->toBe(SizeUnresolvedReason::VOLUME_MISSING_FROM_DF);

    // df-v issued exactly once for the run, never re-issued per volume item.
    expect(collect($executed)->filter(fn (string $c): bool => $c === 'docker system df -v')->count())->toBe(1);
});

it('marks a VOLUME row with a null docker_volume_name as VOLUME_NAME_NULL and never issues df-v', function (): void {
    // upsertMount only sets VOLUME with a non-empty name, but the guard runs for the
    // analogous legacy/malformed shape: a VOLUME-typed row with no name (e.g. a
    // "volume" mount carrying an empty Name). Leave unresolved, never throw — and
    // with no keyable volume name, hasVolume stays false so df-v never runs.
    $dockerPs = "alpha\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"","Source":"","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($dockerPs, $inspectOutput, &$executed): CommandResult {
            $executed[] = $command;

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

    $item = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/data')->firstOrFail();

    expect($item->mount_type)->toBe(MountType::VOLUME)
        ->and($item->docker_volume_name)->toBeNull()
        ->and($item->size_bytes)->toBeNull()
        ->and($item->size_unresolved_reason)->toBe(SizeUnresolvedReason::VOLUME_NAME_NULL);

    expect(collect($executed)->doesntContain('docker system df -v'))->toBeTrue();
});
