<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Enums\SizeUnresolvedReason;
use App\Exceptions\DiscoveryFailedException;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\StorageDiscovery\MountTypeDetector;
use App\Services\StorageDiscoveryService;
use App\Support\StratumOwnedContainer;
use Carbon\Carbon;

/**
 * Build a canned ServerExecutor whose execute() is dispatched on the exact
 * batched commands StorageDiscoveryService emits for the given host paths.
 *
 * Discovery now batches: one `du -sb`, one cache-dir `find`, one file-count
 * `find`, one `.backup-policy` for-loop, and one `stat -c '%F|%n'` file-type
 * probe replace the old per-item round trips. The helper reassembles the
 * per-path fixtures below into those batched payloads:
 *   - $sizes (bind-only) → the single multi-path du payload, one line per path
 *   - $cacheHits (relative names) → prefixed with each path, as `-printf '%p'` emits
 *   - $counts (label format) → expanded into `%T@|%p` file records; the
 *     "recently_modified" count gets a fresh mtime, the rest an old one, so the
 *     PHP-side grouping/counting yields the same per-item numbers as the old
 *     remote `wc -l` pairs
 *   - $backupPolicies → wrapped in the loop's `[P:<path>]` sentinels
 *   - $fileTypes (bind candidates only) → batched `stat` output, one
 *     `<type>|<path>` line per path
 *
 * Outputs are read from by-reference maps at call time, so a test can mutate
 * du / find / .backup-policy / stat / df output between two discover() runs and observe
 * the update path. $dockerPs and $inspectOutput are by-reference too, so a test
 * can "remove" a container mid-sequence and observe stale handling.
 *
 * $sizes holds ONLY bind host-paths → `du -sb` output (named volumes are sized
 * via the once-per-run `docker system df -v` fixture in $dfOutput instead).
 *
 * $psExitCode / $inspectExitCode are by-reference so a test can turn a healthy
 * first run into a daemon-down (or inspect-failure) second run with the same
 * mock. A non-zero code returns real `docker` stderr and empty stdout, which is
 * what a transient Docker daemon blip actually produces.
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
    bool $expectsDf = true,
    array &$executedTimeouts = [],
    array $fileTypes = [],
    int &$psExitCode = 0,
    int &$inspectExitCode = 0,
    array &$imageDigests = [],
): array {
    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $join = static fn (array $paths): string => implode(' ', array_map($quote, $paths));

    // Verbatim `docker` stderr for an unreachable daemon socket — the shape a
    // daemon-down blip actually reports on a real host. The same message is
    // what `docker inspect` prints when the daemon dies between `ps` and it.
    $daemonDownStderr = 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?';

    $psCmd = 'docker ps -q';
    $inspectCmd = "docker inspect --format '{{json .}}' ".implode(' ', preg_split('/\s+/', trim($dockerPs)) ?: []);
    $dfCmd = 'docker system df -v';

    // Named volumes are sized by df-v (not du), so the du batch covers the
    // bind-only $sizes keys. cache/count/.backup-policy batches run for every
    // non-tmpfs, host_path-present item — volume items included.
    //
    // Those signal batches re-derive their target paths from the *current*
    // $inspectOutput on every call, mirroring the service's item filter
    // (host_path set, not tmpfs). That keeps output correct when a test shrinks
    // $dockerPs/$inspectOutput mid-sequence: the service stops asking about the
    // vanished container's paths, and the helper stops answering for them.
    $duCmd = $sizes === [] ? null : str_replace('{paths}', $join(array_keys($sizes)), StorageDiscoveryService::BATCHED_DU_COMMAND);
    $cacheCmd = $paths === [] ? null : str_replace('{paths}', $join($paths), StorageDiscoveryService::BATCHED_CACHE_DIR_FIND_COMMAND);
    $countCmd = $paths === [] ? null : str_replace('{paths}', $join($paths), StorageDiscoveryService::BATCHED_SIGNAL_COUNTS_COMMAND);
    $policyCmd = $paths === [] ? null : str_replace('{paths}', $join($paths), StorageDiscoveryService::BATCHED_POLICY_FILE_COMMAND);
    // stat batch uses the same bind candidate set as du ($sizes keys)
    $statCmd = $sizes === [] ? null : str_replace('{paths}', $join(array_keys($sizes)), StorageDiscoveryService::BATCHED_FILE_TYPE_COMMAND);

    $currentImageIds = static function () use (&$inspectOutput): array {
        $ids = [];
        $seen = [];

        foreach (preg_split('/\r?\n/', trim($inspectOutput)) ?: [] as $line) {
            $json = json_decode($line, true);

            if (! is_array($json)) {
                continue;
            }

            $imageId = $json['Image'] ?? null;

            if (is_string($imageId) && preg_match('/^sha256:[a-f0-9]{64}$/', $imageId) === 1 && ! isset($seen[$imageId])) {
                $seen[$imageId] = true;
                $ids[] = $imageId;
            }
        }

        return $ids;
    };

    $imageInspectCmdFor = static fn (array $imageIds): ?string => $imageIds === []
        ? null
        : "docker image inspect --format '{{.Id}} {{json .RepoDigests}}' ".implode(' ', $imageIds);

    $imageInspectOutput = static function (array $imageIds) use (&$imageDigests): string {
        $lines = [];

        foreach ($imageIds as $imageId) {
            $lines[] = $imageId.' '.(json_encode($imageDigests[$imageId] ?? []) ?: '[]');
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    };

    $expectedCommands = [$psCmd, $inspectCmd];

    $initialImageInspectCmd = $imageInspectCmdFor($currentImageIds());

    if ($initialImageInspectCmd !== null) {
        $expectedCommands[] = $initialImageInspectCmd;
    }

    if ($expectsDf) {
        $expectedCommands[] = $dfCmd;
    }

    foreach ([$duCmd, $cacheCmd, $countCmd, $policyCmd, $statCmd] as $cmd) {
        if ($cmd !== null) {
            $expectedCommands[] = $cmd;
        }
    }

    // Re-derive the signal/policy path set from the current inspect payload.
    // The 'source === ""' entries are Docker tmpfs mounts (no host path) and the
    // MountTypeDetector catches bind mounts of a host tmpfs (e.g. /dev/shm) the
    // same way StorageDiscoveryService filters items before batching.
    $currentMountPaths = static function (Server $srv) use (&$inspectOutput): array {
        $findmnt = HostFact::where('server_id', $srv->id)->first()?->disk_layout['findmnt'] ?? null;
        $paths = [];
        $seen = [];

        foreach (preg_split('/\r?\n/', trim($inspectOutput)) ?: [] as $line) {
            $json = json_decode($line, true);
            if (! is_array($json)) {
                continue;
            }

            $config = is_array($json['Config'] ?? null) ? $json['Config'] : [];
            $labels = is_array($config['Labels'] ?? null) ? $config['Labels'] : [];
            $composeProject = $labels['com.docker.compose.project'] ?? null;

            if (StratumOwnedContainer::isOwned(
                $labels,
                ltrim((string) ($json['Name'] ?? ''), '/'),
                is_string($composeProject) ? $composeProject : null,
            )) {
                continue;
            }

            foreach ($json['Mounts'] ?? [] as $mount) {
                $source = (string) ($mount['Source'] ?? '');

                if ($source === '' || MountTypeDetector::detect((string) ($mount['Type'] ?? ''), $source, $findmnt)) {
                    continue;
                }

                if (! isset($seen[$source])) {
                    $seen[$source] = true;
                    $paths[] = $source;
                }
            }
        }

        return $paths;
    };

    $cacheDirsOutput = static function (array $currentPaths) use (&$cacheHits): string {
        $lines = [];

        foreach ($currentPaths as $path) {
            foreach (preg_split('/\r?\n/', trim($cacheHits[$path] ?? '')) ?: [] as $hit) {
                if ($hit !== '') {
                    $lines[] = $path.'/'.$hit;
                }
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    };

    $countsOutput = static function (array $currentPaths) use (&$counts): string {
        $recentMtime = time() - 3600;
        $oldMtime = time() - 3 * 86400;
        $lines = [];

        foreach ($currentPaths as $path) {
            $total = 0;
            $recent = 0;

            foreach (preg_split('/\r?\n/', $counts[$path] ?? '') ?: [] as $line) {
                $parts = explode('=', trim($line), 2);

                if (count($parts) === 2 && ctype_digit(trim($parts[1]))) {
                    match ($parts[0]) {
                        'file_count' => $total = (int) trim($parts[1]),
                        'recently_modified' => $recent = (int) trim($parts[1]),
                        default => null,
                    };
                }
            }

            for ($i = 0; $i < $total; $i++) {
                $lines[] = ($i < $recent ? $recentMtime : $oldMtime).'|'.$path.'/f'.$i;
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    };

    $policiesOutput = static function (array $currentPaths) use (&$backupPolicies): string {
        $parts = [];

        foreach ($currentPaths as $path) {
            $parts[] = '[P:'.$path.']';
            $parts[] = $backupPolicies[$path] ?? '';
        }

        return implode("\n", $parts)."\n";
    };

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command, $timeout = null) use (
            $psCmd,
            $dfCmd,
            $duCmd,
            $statCmd,
            $currentMountPaths,
            $currentImageIds,
            $imageInspectCmdFor,
            $imageInspectOutput,
            $cacheDirsOutput,
            $countsOutput,
            $policiesOutput,
            $daemonDownStderr,
            &$psExitCode,
            &$inspectExitCode,
            &$dfOutput,
            &$dockerPs,
            &$inspectOutput,
            &$sizes,
            &$cacheHits,
            &$counts,
            &$backupPolicies,
            &$fileTypes,
            &$executed,
            &$executedTimeouts,
        ): CommandResult {
            $executed[] = $command;
            $executedTimeouts[] = [$command, $timeout];

            if ($command === $psCmd) {
                return $psExitCode === 0
                    ? new CommandResult(0, $dockerPs)
                    : new CommandResult($psExitCode, '', $daemonDownStderr);
            }

            if ($command === $dfCmd) {
                return new CommandResult(0, $dfOutput);
            }

            if ($command === $duCmd) {
                $output = '';

                foreach (array_keys($sizes) as $path) {
                    $output .= $sizes[$path];
                }

                return new CommandResult(0, $output);
            }

            // Current-path refs always follow du/df: a container may vanish
            // between runs, so $inspectOutput drives the command targets.
            $currentInspectCmd = "docker inspect --format '{{json .}}' ".implode(' ', preg_split('/\s+/', trim($dockerPs)) ?: []);

            if ($command === $currentInspectCmd) {
                return $inspectExitCode === 0
                    ? new CommandResult(0, $inspectOutput)
                    : new CommandResult($inspectExitCode, '', $daemonDownStderr);
            }

            $imageIds = $currentImageIds();
            $currentImageInspectCmd = $imageInspectCmdFor($imageIds);

            if ($command === $currentImageInspectCmd) {
                return new CommandResult(0, $imageInspectOutput($imageIds));
            }

            $currentPaths = $currentMountPaths($srv);
            $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
            $currentJoined = implode(' ', array_map($quote, $currentPaths));

            $currentCacheCmd = $currentPaths === [] ? null : str_replace('{paths}', $currentJoined, StorageDiscoveryService::BATCHED_CACHE_DIR_FIND_COMMAND);
            $currentCountCmd = $currentPaths === [] ? null : str_replace('{paths}', $currentJoined, StorageDiscoveryService::BATCHED_SIGNAL_COUNTS_COMMAND);
            $currentPolicyCmd = $currentPaths === [] ? null : str_replace('{paths}', $currentJoined, StorageDiscoveryService::BATCHED_POLICY_FILE_COMMAND);

            if ($command === $currentCacheCmd) {
                return new CommandResult(0, $cacheDirsOutput($currentPaths));
            }

            if ($command === $currentCountCmd) {
                return new CommandResult(0, $countsOutput($currentPaths));
            }

            if ($command === $currentPolicyCmd) {
                return new CommandResult(0, $policiesOutput($currentPaths));
            }

            // stat command uses the bind-only $sizes keys, same as du
            if ($command === $statCmd) {
                $output = '';

                foreach (array_keys($sizes) as $path) {
                    $output .= ($fileTypes[$path] ?? 'directory').'|'.$path."\n";
                }

                return new CommandResult(0, $output);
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
{"Id":"e5b2f9c0a1d4","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{"com.docker.compose.project":"media","com.docker.compose.service":"jellyfin","com.docker.compose.project.working_dir":"/home/user/media","com.docker.compose.project.config_files":"docker-compose.yml,docker-compose.override.yml"},"Env":["PUID=1000","PGID=1000","TZ=Etc/UTC"]},"Mounts":[{"Type":"volume","Name":"jellyfin_config","Source":"/var/lib/docker/volumes/jellyfin_config/_data","Destination":"/config","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"volume","Name":"jellyfin_cache","Source":"/var/lib/docker/volumes/jellyfin_cache/_data","Destination":"/cache","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/mnt/media/jellyfin","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"9d81b4a2c7e0","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16-alpine","Labels":{},"Env":["POSTGRES_PASSWORD=secret","PGDATA=/var/lib/postgresql/data"]},"Mounts":[{"Type":"volume","Name":"pgdata","Source":"/var/lib/docker/volumes/pgdata/_data","Destination":"/var/lib/postgresql/data","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/dev/shm","Destination":"/dev/shm","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"3c44a6e1b92f","Name":"/transcode-worker","Config":{"Hostname":"transcode-worker","Image":"ghcr.io/home/ffmpeg-worker:release","Labels":{"com.docker.stack.namespace":"jobs"},"Env":[]},"Mounts":[{"Type":"tmpfs","Name":"","Source":"","Destination":"/scratch","Mode":"rw","RW":true,"Propagation":""},{"Type":"tmpfs","Name":"","Source":"","Destination":"/dev/shm","Mode":"rw","RW":true,"Propagation":""}]}
TXT;

$dfOutput = <<<'TXT'
Images space usage:

REPOSITORY TAG IMAGE ID CREATED SIZE
postgres 16-alpine a1b2c3d4e5f6 2h 512 MB

Containers space usage:

CONTAINER ID IMAGE COMMAND LOCAL VOLUMES SIZE CREATED STATUS NAMES
e5b2f9c0a1d4 jellyfin "jellyfin" 2 11 MB 2h Up 2h jellyfin

Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
jellyfin_config 2 12 MB
jellyfin_cache 0 4 kB
pgdata 1 512 MB

Build Cache usage:

CACHE ID   CACHE TYPE   SIZE   CREATED   LAST USED   USAGE   SHARED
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

afterEach(function (): void {
    Carbon::setTestNow();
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
    $executedTimeouts = [];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, executedTimeouts: $executedTimeouts,
    );

    config(['application_naming.words' => ['sunshine']]);

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    expect($items)->toHaveCount(7)
        ->and($executed)->toBe($expectedCommands);

    // Every command runs in the default window except the batched du, which gets
    // the wide 10-minute filesystem-walk window.
    expect(collect($executedTimeouts)->every(
        fn (array $entry): bool => str_starts_with($entry[0], 'du -sb')
            ? $entry[1] === StorageDiscoveryService::DU_TIMEOUT_SECONDS
            : $entry[1] === null,
    ))->toBeTrue();

    $jellyfin = Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')->firstOrFail();
    $postgres = Application::where('server_id', $this->server->id)->where('container_name', 'postgres')->firstOrFail();
    $worker = Application::where('server_id', $this->server->id)->where('container_name', 'transcode-worker')->firstOrFail();

    expect(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and($jellyfin->image)->toBe('lscr.io/linuxserver/jellyfin:latest')
        ->and($jellyfin->slug)->toBe('jellyfin')
        ->and($jellyfin->name)->toBe('jellyfin-sunshine')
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

    $devShm = StorageItem::where('server_id', $this->server->id)->where('application_id', $postgres->id)->where('mount_path', '/dev/shm')->firstOrFail();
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

it('names a discovered application from the OCI image title', function (): void {
    $dockerPs = "acme-app\n";

    $inspectOutput = <<<'TXT'
{"Id":"acme-app","Name":"/acme-app","Config":{"Hostname":"acme-app","Image":"ghcr.io/acme/acme-app:latest","Labels":{"org.opencontainers.image.title":"Babble"},"Env":[]},"Mounts":[]}
TXT;

    $paths = [];
    $sizes = [];
    $cacheHits = [];
    $counts = [];
    $backupPolicies = [];
    $dfOutput = '';
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, expectsDf: false,
    );

    config(['application_naming.words' => ['sunshine']]);

    (new StorageDiscoveryService($executor))->discover($this->server);

    $application = Application::where('server_id', $this->server->id)->where('container_name', 'acme-app')->firstOrFail();

    expect($application->name)->toBe('babble-sunshine')
        ->and($application->metadata['labels']['org.opencontainers.image.title'])->toBe('Babble');
});

it('upserts captured runtime_env on the Application record', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $jellyfin = Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')->firstOrFail();
    $postgres = Application::where('server_id', $this->server->id)->where('container_name', 'postgres')->firstOrFail();
    $worker = Application::where('server_id', $this->server->id)->where('container_name', 'transcode-worker')->firstOrFail();

    // jellyfin has Env in the inspect fixture
    expect($jellyfin->runtime_env)->toBe(['PUID=1000', 'PGID=1000', 'TZ=Etc/UTC'])
        // postgres has Env in the inspect fixture
        ->and($postgres->runtime_env)->toBe(['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'])
        // transcode-worker has empty Env in the inspect fixture
        ->and($worker->runtime_env)->toBe([]);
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

it('surfaces a failed docker ps as a scan failure instead of an empty host, and stales nothing', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
    $psExitCode = 0;

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2, psExitCode: $psExitCode,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);

    $discoveredIds = StorageItem::where('server_id', $this->server->id)->pluck('id')->all();
    $executed = [];
    $psExitCode = 1;

    // A daemon blip is not an empty host: the run must fail loudly (the scan
    // owner turns this into FAILED + last_scan_error) instead of returning an
    // empty collection the job would read as "nothing to back up".
    expect(fn () => $service->discover($this->server))
        ->toThrow(DiscoveryFailedException::class, 'Cannot connect to the Docker daemon');

    expect($executed)->toBe(['docker ps -q'])
        ->and(collect(StorageItem::where('server_id', $this->server->id)->pluck('id')->all())->sort()->values()->all())->toBe(collect($discoveredIds)->sort()->values()->all())
        ->and(StorageItem::where('server_id', $this->server->id)->where('is_stale', true)->count())->toBe(0)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and($executor->shouldHaveReceived('disconnect')->twice());
});

it('aborts the run on a failed docker inspect without mass-staling the fleet', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
    $inspectExitCode = 0;

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2, inspectExitCode: $inspectExitCode,
    );

    $service = new StorageDiscoveryService($executor);

    $service->discover($this->server);

    $discoveredIds = StorageItem::where('server_id', $this->server->id)->pluck('id')->all();
    $executed = [];
    $inspectExitCode = 1;

    // The daemon died between `ps` and `inspect`: there is no parsed container
    // set, so the run must abort BEFORE markAbsentItemsStale — every discovered
    // mount still exists and must not be soft-staled by a transient blip.
    expect($service->discover($this->server))->toHaveCount(0);

    expect($executed)->toBe([
        'docker ps -q',
        "docker inspect --format '{{json .}}' e5b2f9c0a1d4 9d81b4a2c7e0 3c44a6e1b92f",
    ])
        ->and(collect(StorageItem::where('server_id', $this->server->id)->pluck('id')->all())->sort()->values()->all())->toBe(collect($discoveredIds)->sort()->values()->all())
        ->and(StorageItem::where('server_id', $this->server->id)->where('is_stale', true)->count())->toBe(0)
        ->and(StorageItem::where('server_id', $this->server->id)->whereNotNull('stale_since')->count())->toBe(0)
        ->and($executor->shouldHaveReceived('disconnect')->twice());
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

VOLUME NAME   LINKS   SIZE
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
        ->and(collect($items->pluck('application_id')->all())->sort()->values()->all())->toBe(collect([$alpha->id, $beta->id])->sort()->values()->all())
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

VOLUME NAME   LINKS   SIZE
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

VOLUME NAME   LINKS   SIZE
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

it('falls back to per-item du when the batched du times out, isolating the slow path', function (): void {
    // A single enormous host path (e.g. a multi-GB database dir) can exceed the
    // SSH read deadline for the whole batched du. Fail-soft: the batch falls back
    // to per-item du so only the offending path is left unresolved — never the
    // whole run, and never a guessed size.
    $alphaPath = '/srv/data/alpha';
    $betaPath = '/srv/data/beta';

    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/alpha","Destination":"/opt/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/beta","Destination":"/var/lib/beta","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";

    // The batched du covers both paths; the per-item fallback then re-runs
    // alpha (still slow → DU_TIMED_OUT) and beta (fast → sized).
    $batchedDu = str_replace('{paths}', $quote($alphaPath).' '.$quote($betaPath), StorageDiscoveryService::BATCHED_DU_COMMAND);
    $alphaDu = 'du -sb '.$quote($alphaPath);
    $betaDu = 'du -sb '.$quote($betaPath);
    $executed = [];
    $executedTimeouts = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command, $timeout = null) use ($batchedDu, $alphaDu, $betaDu, $betaPath, $dockerPs, $inspectOutput, &$executed, &$executedTimeouts): CommandResult {
            $executed[] = $command;
            $executedTimeouts[] = [$command, $timeout];

            if ($command === $batchedDu || $command === $alphaDu) {
                throw new TimeoutException('SSH command timed out: '.$command);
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

    // Exactly one batched attempt, then one per-path fallback each.
    expect(collect($executed)->filter(fn (string $c): bool => $c === $batchedDu)->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => $c === $alphaDu)->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => $c === $betaDu)->count())->toBe(1);

    // The batched du gets the wide 10-minute window; the per-item fallbacks a
    // tighter 2 minutes each, so a slow straggler is isolated without being
    // babysat for ten minutes per item.
    expect(collect($executedTimeouts)->firstWhere('0', $batchedDu)[1])->toBe(StorageDiscoveryService::DU_TIMEOUT_SECONDS)
        ->and(collect($executedTimeouts)->firstWhere('0', $alphaDu)[1])->toBe(StorageDiscoveryService::DU_FALLBACK_TIMEOUT_SECONDS)
        ->and(collect($executedTimeouts)->firstWhere('0', $betaDu)[1])->toBe(StorageDiscoveryService::DU_FALLBACK_TIMEOUT_SECONDS);
});

it('falls back to per-item stat when the batched stat times out', function (): void {
    // A batched stat timeout should fall back to per-item stat commands so each
    // mount still gets its file type probed — fail-soft like the du fallback.
    $sockPath = '/var/run/docker.sock';
    $dataPath = '/srv/app/data';

    $dockerPs = "app\n";

    $inspectOutput = <<<'TXT'
{"Id":"app","Name":"/app","Config":{"Hostname":"app","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/run/docker.sock","Destination":"/var/run/docker.sock","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/srv/app/data","Destination":"/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";

    $batchedStat = str_replace('{paths}', $quote($sockPath).' '.$quote($dataPath), StorageDiscoveryService::BATCHED_FILE_TYPE_COMMAND);
    $sockStat = str_replace('{path}', $quote($sockPath), StorageDiscoveryService::FILE_TYPE_COMMAND);
    $dataStat = str_replace('{path}', $quote($dataPath), StorageDiscoveryService::FILE_TYPE_COMMAND);
    $executed = [];

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($batchedStat, $sockStat, $dataStat, $sockPath, $dataPath, $dockerPs, $inspectOutput, &$executed): CommandResult {
            $executed[] = $command;

            if ($command === $batchedStat) {
                throw new TimeoutException('SSH command timed out: '.$command);
            }

            if ($command === $sockStat) {
                return new CommandResult(0, "socket|{$sockPath}\n");
            }

            if ($command === $dataStat) {
                return new CommandResult(0, "directory|{$dataPath}\n");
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

    $sockItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/run/docker.sock')->firstOrFail();
    $dataItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    expect($sockItem->is_not_backable)->toBeTrue()
        ->and($dataItem->is_not_backable)->toBeFalse();

    // Exactly one batched attempt, then one per-item fallback each.
    expect(collect($executed)->filter(fn (string $c): bool => $c === $batchedStat)->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => $c === $sockStat)->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => $c === $dataStat)->count())->toBe(1);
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
    $legacyDu = str_replace('{paths}', $quote($legacyPath), StorageDiscoveryService::BATCHED_DU_COMMAND);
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
    $mediaDu = str_replace('{paths}', $quote($mediaPath), StorageDiscoveryService::BATCHED_DU_COMMAND);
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

it('marks a bind to a Docker volume root as DF_TIMED_OUT when docker system df -v times out', function (): void {
    // A root-locked bind has no du fallback: if the once-per-run df-v times out,
    // its size is unresolvable for this run — same reason a named volume gets.
    // An ordinary bind in the same run still sizes via du.
    $volumePath = '/var/lib/docker/volumes/app_data/_data';
    $mediaPath = '/mnt/media';

    $dockerPs = "alpha\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/opt/app/data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/mnt/media","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";
    $mediaDu = str_replace('{paths}', $quote($mediaPath), StorageDiscoveryService::BATCHED_DU_COMMAND);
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

    $appData = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/app/data')->firstOrFail();
    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();

    expect($appData->size_bytes)->toBeNull()
        ->and($appData->size_unresolved_reason)->toBe(SizeUnresolvedReason::DF_TIMED_OUT)
        ->and($media->size_bytes)->toBe(10737418240)
        ->and($media->size_unresolved_reason)->toBeNull();

    // df-v issued exactly once (seen in the timeout throw path), and the
    // volume-root bind stayed out of the du batch.
    expect(collect($executed)->filter(fn (string $c): bool => $c === 'docker system df -v')->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'du -sb') && str_contains($c, 'app_data'))->isEmpty())->toBeTrue();
});

it('sizes a path-style bind under /var/lib/docker/volumes/ from df-v, or DOCKER_INTERNAL_PATH when the volume is absent', function (): void {
    // Case A from the diagnosis: a compose file bind-mounts the *volume dir itself*
    // (`/var/lib/docker/volumes/immich_db:/container/dest`). Docker inspects this as
    // `Type: bind` + `Name: ''`, so docker_volume_name is null — but the path is a
    // root-locked Docker volume root, so it is sized from the once-per-run df-v map
    // via DockerVolumePath, never `du`. Neither volume appears in this run's df-v
    // output, so both stay unsized with DOCKER_INTERNAL_PATH.
    $dockerPs = "immich\n";

    $inspectOutput = <<<'TXT'
{"Id":"immich","Name":"/immich_server","Config":{"Hostname":"immich_server","Image":"ghcr.io/immich-app/immich-server:release","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/immich_db","Destination":"/var/lib/postgresql/data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/immich_redis","Destination":"/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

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

    $db = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/postgresql/data')->firstOrFail();
    $redis = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    expect($db->mount_type)->toBe(MountType::BIND)
        ->and($db->docker_volume_name)->toBeNull()
        ->and($db->size_bytes)->toBeNull()
        ->and($db->size_unresolved_reason)->toBe(SizeUnresolvedReason::DOCKER_INTERNAL_PATH)
        ->and($redis->size_bytes)->toBeNull()
        ->and($redis->size_unresolved_reason)->toBe(SizeUnresolvedReason::DOCKER_INTERNAL_PATH);

    // The bind-to-volume-root branch still needs the df-v map: exactly once.
    expect(collect($executed)->filter(fn (string $c): bool => $c === 'docker system df -v')->count())->toBe(1);

    // Root-locked volume roots never enter the batched du.
    expect(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'du -sb'))->isEmpty())->toBeTrue();
});

it('sizes a bind at a Docker volume _data directory from the df-v map', function (): void {
    // The same root-locked path can be expressed as the volume's `_data` directory.
    // It must be recognized as a volume root, sized from df-v, and kept out of `du`.
    $path = '/var/lib/docker/volumes/app_data/_data';
    $dockerPs = "alpha\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/opt/app/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_data 1 100 B
TXT;

    $paths = [$path];
    // The bind is excluded from du, but still gets the batched stat probe; the
    // empty du fixture lets the canned executor answer that command shape too.
    $sizes = [$path => ''];
    $cacheHits = [$path => ''];
    $counts = [$path => "file_count=0\nrecently_modified=0\n"];
    $backupPolicies = [$path => ''];
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $item = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/app/data')->firstOrFail();

    expect($item->mount_type)->toBe(MountType::BIND)
        ->and($item->docker_volume_name)->toBeNull()
        ->and($item->size_bytes)->toBe(100)
        ->and($item->size_unresolved_reason)->toBeNull();

    // df-v once, and the volume-root bind never enters the batched du.
    expect(collect($executed)->filter(fn (string $c): bool => $c === 'docker system df -v')->count())->toBe(1)
        ->and(collect($executed)->filter(fn (string $c): bool => str_starts_with($c, 'du -sb'))->isEmpty())->toBeTrue();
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

VOLUME NAME   LINKS   SIZE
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

it('attributes each batched signal hit to the longest matching mount prefix in a single round trip', function (): void {
    // Two containers bind overlapping host paths: one mounts /mnt/media, the
    // other mounts /mnt/media/jellyfin (deeper). Batching must assign each hit
    // to ITS OWN mount by longest host-path prefix — never to the shorter
    // parent — with ONE cache-find, ONE count-find and ONE policy loop for the
    // whole run.
    $dockerPs = "m\nj\n";

    $inspectOutput = <<<'TXT'
{"Id":"m","Name":"/media-host","Config":{"Hostname":"media-host","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/mnt/media","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"j","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/mnt/media/jellyfin","Destination":"/library","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $paths = [
        'media' => '/mnt/media',
        'jellyfin' => '/mnt/media/jellyfin',
    ];

    $sizes = [
        $paths['media'] => "900\t{$paths['media']}\n",
        $paths['jellyfin'] => "500\t{$paths['jellyfin']}\n",
    ];
    $cacheHits = [
        $paths['media'] => "tv\n",
        $paths['jellyfin'] => "cache\n",
    ];
    $counts = [
        $paths['media'] => "file_count=2\nrecently_modified=1\n",
        $paths['jellyfin'] => "file_count=1\nrecently_modified=0\n",
    ];
    $backupPolicies = [
        $paths['media'] => "persistent\n",
        $paths['jellyfin'] => "cache\n",
    ];
    $dfOutput = '';
    $executed = [];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, expectsDf: false,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    // ps + inspect + du + cache + counts + policy + stat = seven round trips in total,
    // even though the two mounts share a prefix.
    expect($executed)->toBe($expectedCommands)
        ->and(count($executed))->toBe(7);

    $media = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/media')->firstOrFail();
    $jellyfin = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/library')->firstOrFail();

    expect($media->size_bytes)->toBe(900)
        ->and($media->cache_dir_hits)->toBe(['tv'])
        ->and($media->file_count)->toBe(2)
        ->and($media->recently_modified_file_count)->toBe(1)
        ->and($media->backup_policy_declaration)->toBe('persistent')
        ->and($jellyfin->size_bytes)->toBe(500)
        ->and($jellyfin->cache_dir_hits)->toBe(['cache'])
        ->and($jellyfin->file_count)->toBe(1)
        ->and($jellyfin->recently_modified_file_count)->toBe(0)
        ->and($jellyfin->backup_policy_declaration)->toBe('cache');
});

it('falls back to per-item signal discovery when the batched find times out', function (): void {
    // A single huge mount can push the batched cache/count finds (and the policy
    // loop) past the SSH deadline. Fail-soft: per-item fallback, so the other
    // mounts still get their signals and nothing aborts.
    $alphaPath = '/srv/data/alpha';
    $betaPath = '/srv/data/beta';

    $dockerPs = "alpha\nbeta\n";

    $inspectOutput = <<<'TXT'
{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/alpha","Destination":"/opt/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/srv/data/beta","Destination":"/var/lib/beta","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $quote = static fn (string $path): string => "'".str_replace("'", "'\\''", $path)."'";

    $batchedCache = str_replace('{paths}', $quote($alphaPath).' '.$quote($betaPath), StorageDiscoveryService::BATCHED_CACHE_DIR_FIND_COMMAND);
    $batchedCount = str_replace('{paths}', $quote($alphaPath).' '.$quote($betaPath), StorageDiscoveryService::BATCHED_SIGNAL_COUNTS_COMMAND);
    $batchedPolicy = str_replace('{paths}', $quote($alphaPath).' '.$quote($betaPath), StorageDiscoveryService::BATCHED_POLICY_FILE_COMMAND);
    $batchedDu = str_replace('{paths}', $quote($alphaPath).' '.$quote($betaPath), StorageDiscoveryService::BATCHED_DU_COMMAND);

    $alphaCache = str_replace('{path}', $quote($alphaPath), StorageDiscoveryService::CACHE_DIR_FIND_COMMAND);
    $alphaCount = str_replace('{path}', $quote($alphaPath), StorageDiscoveryService::SIGNAL_COUNTS_COMMAND);
    $alphaPolicy = str_replace('{path}', $quote($alphaPath), StorageDiscoveryService::BACKUP_POLICY_FILE_COMMAND);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($server, $command) use ($batchedCache, $batchedCount, $batchedPolicy, $batchedDu, $alphaCache, $alphaCount, $alphaPolicy, $alphaPath, $dockerPs, $inspectOutput): CommandResult {
            if (in_array($command, [$batchedCache, $batchedCount, $batchedPolicy], true)) {
                throw new TimeoutException('SSH command timed out: '.$command);
            }

            if ($command === $alphaCache) {
                return new CommandResult(0, "cache\n");
            }

            if ($command === $alphaCount) {
                return new CommandResult(0, "file_count=1\nrecently_modified=0\n");
            }

            if ($command === $alphaPolicy) {
                return new CommandResult(0, "persistent\n");
            }

            if ($command === $batchedDu) {
                return new CommandResult(0, "1337\t{$alphaPath}\n");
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

    $alpha = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/opt/data')->firstOrFail();
    $beta = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/lib/beta')->firstOrFail();

    expect($alpha->cache_dir_hits)->toBe(['cache'])
        ->and($alpha->file_count)->toBe(1)
        ->and($alpha->recently_modified_file_count)->toBe(0)
        ->and($alpha->backup_policy_declaration)->toBe('persistent')
        // The empty per-item stdout for beta leaves its signals untouched (null),
        // matching the pre-batching per-item semantics — never a fabricated zero.
        ->and($beta->cache_dir_hits)->toBe([])
        ->and($beta->file_count)->toBeNull()
        ->and($beta->recently_modified_file_count)->toBeNull()
        ->and($beta->backup_policy_declaration)->toBeNull();
});

it('records is_not_backable from batched stat probe: socket, symlink, and directory', function (): void {
    // Regression test for GF-13d: batched stat -c '%F|%n' probe marks
    // non-directory bind-mount roots as is_not_backable = true.
    $dockerPs = "app\n";

    $inspectOutput = <<<'TXT'
{"Id":"app","Name":"/app","Config":{"Hostname":"app","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/var/run/docker.sock","Destination":"/var/run/docker.sock","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/etc/localtime","Destination":"/etc/localtime","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/srv/app/data","Destination":"/data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $paths = [
        'sock' => '/var/run/docker.sock',
        'localtime' => '/etc/localtime',
        'data' => '/srv/app/data',
    ];

    $sizes = [
        $paths['sock'] => "0\t{$paths['sock']}\n",
        $paths['localtime'] => "0\t{$paths['localtime']}\n",
        $paths['data'] => "1024\t{$paths['data']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $dfOutput = '';
    $executed = [];

    $fileTypes = [
        $paths['sock'] => 'socket',
        $paths['localtime'] => 'regular file',
        $paths['data'] => 'directory',
    ];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, expectsDf: false, fileTypes: $fileTypes,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    // ps + inspect + du + cache + counts + policy + stat = 7 round trips
    expect($executed)->toBe($expectedCommands)
        ->and(count($executed))->toBe(7);

    $sock = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/var/run/docker.sock')->firstOrFail();
    $localtime = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/etc/localtime')->firstOrFail();
    $data = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    expect($sock->is_not_backable)->toBeTrue()
        ->and($localtime->is_not_backable)->toBeTrue()
        ->and($data->is_not_backable)->toBeFalse();
});

it('records mount_scope from findmnt fstype: shared_remote for nfs/cifs/smb/9p/virtiofs/sshfs, local otherwise', function (): void {
    // Real findmnt fixture shape (from DiskLayoutParserTest.php and ConnectionProbeTest.php):
    // findmnt -J outputs { "filesystems": [ { "target": "...", "source": "...", "fstype": "...", "options": "...", "children": [...] } ] }
    // The HostFact.disk_layout['findmnt'] stores the parsed .filesystems array.
    $dockerPs = "app\n";

    $inspectOutput = <<<'TXT'
{"Id":"app","Name":"/app","Config":{"Hostname":"app","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/mnt/nfs-share/data","Destination":"/nfs-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/mnt/cifs-share/data","Destination":"/cifs-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/mnt/local-ext4/data","Destination":"/local-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/mnt/zfs-pool/data","Destination":"/zfs-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/dev/shm/work","Destination":"/tmpfs-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"volume","Name":"app_config","Source":"/var/lib/docker/volumes/app_config/_data","Destination":"/config","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    // Real findmnt fixture matching the inspect output above
    $findmntFixture = [
        ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
            ['target' => '/mnt/nfs-share', 'source' => '192.168.1.100:/export', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
            ['target' => '/mnt/cifs-share', 'source' => '//server/share', 'fstype' => 'cifs', 'options' => 'rw,vers=3.0'],
            ['target' => '/mnt/local-ext4', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'options' => 'rw,relatime'],
            ['target' => '/mnt/zfs-pool', 'source' => 'zpool/data', 'fstype' => 'zfs', 'options' => 'rw,xattr'],
            ['target' => '/dev/shm', 'source' => 'tmpfs', 'fstype' => 'tmpfs', 'options' => 'rw,nosuid,nodev'],
            ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime'],
        ]],
    ];

    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $findmntFixture, 'df' => []],
    ]);

    $paths = [
        'nfs' => '/mnt/nfs-share/data',
        'cifs' => '/mnt/cifs-share/data',
        'local' => '/mnt/local-ext4/data',
        'zfs' => '/mnt/zfs-pool/data',
        'tmpfs' => '/dev/shm/work',
        'volume' => '/var/lib/docker/volumes/app_config/_data',
    ];

    // tmpfs mounts are excluded from du (MountTypeDetector filters them out)
    $sizes = [
        $paths['nfs'] => "1024\t{$paths['nfs']}\n",
        $paths['cifs'] => "2048\t{$paths['cifs']}\n",
        $paths['local'] => "4096\t{$paths['local']}\n",
        $paths['zfs'] => "8192\t{$paths['zfs']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_config 1 12 MB
TXT;
    $executed = [];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    // Verify mount_scope for each item
    $nfsItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/nfs-data')->firstOrFail();
    $cifsItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/cifs-data')->firstOrFail();
    $localItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/local-data')->firstOrFail();
    $zfsItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/zfs-data')->firstOrFail();
    $tmpfsItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/tmpfs-data')->firstOrFail();
    $volumeItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();

    // Shared remote filesystems → shared_remote
    expect($nfsItem->mount_scope)->toBe('shared_remote')
        ->and($cifsItem->mount_scope)->toBe('shared_remote');

    // Local filesystems → local
    expect($localItem->mount_scope)->toBe('local')
        ->and($zfsItem->mount_scope)->toBe('local');

    // tmpfs mount → local (is_tmpfs handles tmpfs semantics separately)
    expect($tmpfsItem->mount_scope)->toBe('local')
        ->and($tmpfsItem->is_tmpfs)->toBeTrue();

    // Volume mount (no host path) → local
    expect($volumeItem->mount_scope)->toBe('local');
});

it('records mount_scope for nested mounts: deepest match wins', function (): void {
    // Nested mounts: /mnt (ext4) → /mnt/nfs (nfs)
    // A bind mount at /mnt/nfs/data should match the nfs mount (shared_remote)
    // A bind mount at /mnt/local/data should match the ext4 mount (local)
    $dockerPs = "app\n";

    $inspectOutput = <<<'TXT'
{"Id":"app","Name":"/app","Config":{"Hostname":"app","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/mnt/nfs/data","Destination":"/nfs-data","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/mnt/local/data","Destination":"/local-data","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $nestedFindmnt = [
        ['target' => '/mnt', 'source' => '/dev/sdb1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
            ['target' => '/mnt/nfs', 'source' => '192.168.1.100:/export', 'fstype' => 'nfs', 'options' => 'rw,vers=4'],
        ]],
    ];

    HostFact::factory()->create([
        'server_id' => $this->server->id,
        'disk_layout' => ['lsblk' => [], 'findmnt' => $nestedFindmnt, 'df' => []],
    ]);

    $paths = [
        'nfs' => '/mnt/nfs/data',
        'local' => '/mnt/local/data',
    ];

    $sizes = [
        $paths['nfs'] => "1024\t{$paths['nfs']}\n",
        $paths['local'] => "2048\t{$paths['local']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $dfOutput = '';
    $executed = [];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, expectsDf: false,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    $nfsItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/nfs-data')->firstOrFail();
    $localItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/local-data')->firstOrFail();

    // Deepest match wins: /mnt/nfs (nfs) for /mnt/nfs/data
    expect($nfsItem->mount_scope)->toBe('shared_remote');
    // /mnt (ext4) for /mnt/local/data
    expect($localItem->mount_scope)->toBe('local');
});

it('stamps stale_since on the is_stale transition and clears it when the mount reappears', function (): void {
    // stale_since is a TRANSITION fact: the moment a row first goes stale, not a
    // "is stale right now" mirror. A mount still present in the same run must get
    // NEITHER column, and a re-appearing mount must have its window closed.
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

VOLUME NAME   LINKS   SIZE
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

    $betaItem = fn () => StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/var/lib/beta')->firstOrFail();

    $alphaItem = fn () => StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/opt/data')->firstOrFail();

    // Run 1 — both mounts present: nothing is stale, so nothing is stamped.
    Carbon::setTestNow(Carbon::create(2026, 9, 20, 8, 0, 0, 'UTC'));
    $service->discover($this->server);

    expect($alphaItem()->is_stale)->toBeFalse()
        ->and($alphaItem()->stale_since)->toBeNull()
        ->and($betaItem()->is_stale)->toBeFalse()
        ->and($betaItem()->stale_since)->toBeNull();

    // Run 2 — beta's container leaves the docker ps set: a real false→true
    // transition, so it gets stamped with the moment it went.
    $wentStaleAt = Carbon::create(2026, 9, 21, 9, 30, 0, 'UTC');
    Carbon::setTestNow($wentStaleAt);
    $dockerPs = "alpha\n";
    $inspectOutput = $alphaInspect."\n";

    $service->discover($this->server);

    expect($betaItem()->is_stale)->toBeTrue()
        ->and($betaItem()->stale_since?->toDateTimeString())->toBe($wentStaleAt->toDateTimeString())
        // The still-present mount in the SAME run gets neither column written.
        ->and($alphaItem()->is_stale)->toBeFalse()
        ->and($alphaItem()->stale_since)->toBeNull();

    // Run 3 — beta reappears: the un-stale upsert closes the window, so the
    // next transition (if any) starts a fresh one.
    Carbon::setTestNow(Carbon::create(2026, 9, 22, 10, 0, 0, 'UTC'));
    $dockerPs = "alpha\nbeta\n";
    $inspectOutput = $alphaInspect."\n".$betaInspect."\n";

    $service->discover($this->server);

    expect($betaItem()->is_stale)->toBeFalse()
        ->and($betaItem()->stale_since)->toBeNull()
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(2);
});

it('does not re-stamp stale_since for a mount that stays absent across runs', function (): void {
    // The transition is the fact. A row already stale in an earlier run keeps
    // the timestamp from THAT run — a bulk re-stamp on every scan would push
    // stale_since forward forever and the outage could never age.
    $alphaInspect = '{"Id":"alpha","Name":"/alpha","Config":{"Hostname":"alpha","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_alpha","Source":"/var/lib/docker/volumes/vol_alpha/_data","Destination":"/opt/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}';

    $betaInspect = '{"Id":"beta","Name":"/beta","Config":{"Hostname":"beta","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"volume","Name":"vol_beta","Source":"/var/lib/docker/volumes/vol_beta/_data","Destination":"/var/lib/beta","Driver":"local","Mode":"","RW":true,"Propagation":""}]}';

    $dockerPs = "alpha\nbeta\n";
    $inspectOutput = $alphaInspect."\n".$betaInspect."\n";

    $paths = [
        'alpha' => '/var/lib/docker/volumes/vol_alpha/_data',
        'beta' => '/var/lib/docker/volumes/vol_beta/_data',
    ];
    $sizes = [];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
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

    $betaItem = fn () => StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/var/lib/beta')->firstOrFail();

    Carbon::setTestNow(Carbon::create(2026, 9, 20, 8, 0, 0, 'UTC'));
    $service->discover($this->server);

    $wentStaleAt = Carbon::create(2026, 9, 21, 9, 30, 0, 'UTC');
    Carbon::setTestNow($wentStaleAt);
    $dockerPs = "alpha\n";
    $inspectOutput = $alphaInspect."\n";

    $service->discover($this->server);

    expect($betaItem()->stale_since?->toDateTimeString())->toBe($wentStaleAt->toDateTimeString());

    // Still absent two days later — is_stale stays true, stale_since does NOT move.
    Carbon::setTestNow(Carbon::create(2026, 9, 23, 11, 0, 0, 'UTC'));
    $service->discover($this->server);

    expect($betaItem()->is_stale)->toBeTrue()
        ->and($betaItem()->stale_since?->toDateTimeString())->toBe($wentStaleAt->toDateTimeString());
});

it('correctly handles symlinks: symlink-to-directory is backable, symlink-to-file is not backable', function (): void {
    // Test symlink pointing to a directory
    $symlinkToDirPath = '/symlink/to/dir';
    $targetDirPath = '/target/directory';

    // Test symlink pointing to a file
    $symlinkToFilePath = '/symlink/to/file';
    $targetFilePath = '/target/file';

    $dockerPs = "app\n";

    $inspectOutput = <<<'TXT'
{"Id":"app","Name":"/app","Config":{"Hostname":"app","Image":"nginx:alpine","Labels":{}},"Mounts":[{"Type":"bind","Name":"","Source":"/symlink/to/dir","Destination":"/symlink_to_dir","Mode":"","RW":true,"Propagation":"rprivate"},{"Type":"bind","Name":"","Source":"/symlink/to/file","Destination":"/symlink_to_file","Mode":"","RW":true,"Propagation":"rprivate"}]}
TXT;

    $paths = [
        'symlink_to_dir' => '/symlink/to/dir',
        'symlink_to_file' => '/symlink/to/file',
    ];

    // When using stat -Lc, symlinks return their target's file type
    $sizes = [
        $paths['symlink_to_dir'] => "0\t{$paths['symlink_to_dir']}\n",
        $paths['symlink_to_file'] => "0\t{$paths['symlink_to_file']}\n",
    ];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $dfOutput = '';
    $executed = [];

    // With stat -Lc:
    // - symlink_to_dir points to a directory -> returns 'directory' -> is_not_backable = false
    // - symlink_to_file points to a regular file -> returns 'regular file' -> is_not_backable = true
    $fileTypes = [
        $paths['symlink_to_dir'] => 'directory',      // target is directory
        $paths['symlink_to_file'] => 'regular file',  // target is regular file
    ];

    [$executor, $expectedCommands] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, expectsDf: false, fileTypes: $fileTypes,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    // ps + inspect + du + cache + counts + policy + stat = 7 round trips
    expect($executed)->toBe($expectedCommands)
        ->and(count($executed))->toBe(7);

    $symlinkToDirItem = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/symlink_to_dir')
        ->firstOrFail();
    $symlinkToFileItem = StorageItem::where('server_id', $this->server->id)
        ->where('mount_path', '/symlink_to_file')
        ->firstOrFail();

    // Symlink to directory should be backable (is_not_backable = false)
    expect($symlinkToDirItem->is_not_backable)->toBeFalse();
    // Symlink to file should not be backable (is_not_backable = true)
    expect($symlinkToFileItem->is_not_backable)->toBeTrue();
});

it('captures docker compose project labels on Application during discovery', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $jellyfin = Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')->firstOrFail();
    $postgres = Application::where('server_id', $this->server->id)->where('container_name', 'postgres')->firstOrFail();
    $worker = Application::where('server_id', $this->server->id)->where('container_name', 'transcode-worker')->firstOrFail();

    // jellyfin has compose labels in the inspect fixture
    expect($jellyfin->compose_project)->toBe('media')
        ->and($jellyfin->compose_working_dir)->toBe('/home/user/media')
        ->and($jellyfin->compose_config_files)->toBe(['docker-compose.yml', 'docker-compose.override.yml'])
        // postgres has no compose labels
        ->and($postgres->compose_project)->toBeNull()
        ->and($postgres->compose_working_dir)->toBeNull()
        ->and($postgres->compose_config_files)->toBeNull()
        // worker has a different stack label, not compose
        ->and($worker->compose_project)->toBeNull()
        ->and($worker->compose_working_dir)->toBeNull()
        ->and($worker->compose_config_files)->toBeNull();
});

it('refreshCapturedRuntimeEnvs updates compose columns on existing Application rows', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    // First run - create applications
    (new StorageDiscoveryService($executor))->discover($this->server);

    $jellyfin = Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')->firstOrFail();

    // Verify initial compose columns are populated by discovery
    expect($jellyfin->compose_project)->toBe('media')
        ->and($jellyfin->compose_working_dir)->toBe('/home/user/media')
        ->and($jellyfin->compose_config_files)->toBe(['docker-compose.yml', 'docker-compose.override.yml']);

    // NULL the compose columns to prove the refresh WRITES them (not just preserves them)
    Application::where('server_id', $this->server->id)->where('container_name', 'jellyfin')
        ->update(['compose_project' => null, 'compose_working_dir' => null, 'compose_config_files' => null]);

    $jellyfin->refresh();
    expect($jellyfin->compose_project)->toBeNull()
        ->and($jellyfin->compose_working_dir)->toBeNull()
        ->and($jellyfin->compose_config_files)->toBeNull();

    // Now call refreshCapturedRuntimeEnvs directly (simulating backup time refresh)
    $runner = new BackupRunner(
        $executor,
        app(ResticRepository::class),
        app(DatabaseDumpEngine::class),
        app(ComposeStagingEngine::class),
        app(ResticWrapper::class),
        app(AuditLogger::class)
    );

    // Use reflection to call the private method
    $method = new ReflectionMethod($runner, 'refreshCapturedRuntimeEnvs');
    $method->invoke($runner, $this->server);

    $jellyfin->refresh();

    // Values should be RESTORED from the container's labels by the refresh
    expect($jellyfin->compose_project)->toBe('media')
        ->and($jellyfin->compose_working_dir)->toBe('/home/user/media')
        ->and($jellyfin->compose_config_files)->toBe(['docker-compose.yml', 'docker-compose.override.yml']);
});

it('refreshCapturedRuntimeEnvs handles missing compose labels gracefully', function (): void {
    // Test with a container that has NO compose labels
    $dockerPs = "postgres\n";

    $inspectOutput = <<<'TXT'
{"Id":"postgres","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16-alpine","Labels":{},"Env":["POSTGRES_PASSWORD=secret"]},"Mounts":[{"Type":"volume","Name":"pgdata","Source":"/var/lib/docker/volumes/pgdata/_data","Destination":"/var/lib/postgresql/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'pgdata' => '/var/lib/docker/volumes/pgdata/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
pgdata 1 512 MB
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    // First run - create application without compose labels
    (new StorageDiscoveryService($executor))->discover($this->server);

    $postgres = Application::where('server_id', $this->server->id)->where('container_name', 'postgres')->firstOrFail();

    // Verify compose columns are null
    expect($postgres->compose_project)->toBeNull()
        ->and($postgres->compose_working_dir)->toBeNull()
        ->and($postgres->compose_config_files)->toBeNull();

    // Now call refreshCapturedRuntimeEnvs
    $runner = new BackupRunner(
        $executor,
        app(ResticRepository::class),
        app(DatabaseDumpEngine::class),
        app(ComposeStagingEngine::class),
        app(ResticWrapper::class),
        app(AuditLogger::class)
    );

    $method = new ReflectionMethod($runner, 'refreshCapturedRuntimeEnvs');
    $method->invoke($runner, $this->server);

    $postgres->refresh();

    // Values should still be null
    expect($postgres->compose_project)->toBeNull()
        ->and($postgres->compose_working_dir)->toBeNull()
        ->and($postgres->compose_config_files)->toBeNull();
});

it('preserves plan_skip on re-discovery', function () use ($paths, $dockerPs, $inspectOutput, $dfOutput, $tmpfsFindmnt): void {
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
    $executedTimeouts = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, executedTimeouts: $executedTimeouts, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    $config->update(['plan_skip' => true]);

    $dfOutput = str_replace(' 12 MB', ' 13 MB', $dfOutput);

    $service->discover($this->server);

    // Re-fetch the persisted DB row by (server_id, mount_path) — the in-memory
    // $config is stale after the re-discovery upserted a fresh row.
    $config = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/config')->firstOrFail();
    expect($config->plan_skip)->toBeTrue();
});

it('a renamed container with the same compose project+service+number re-links and keeps the application id', function (): void {
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->firstOrFail();
    $appId = $app->id;
    $dataItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    // Second run: container renamed to myapp-2 but same compose project/service/number
    $dockerPs = "myapp-2\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-2","Name":"/myapp-2","Config":{"Hostname":"myapp-2","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Application should be the same (same ID), just container_name updated
    $app = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-2')->firstOrFail();
    expect($app->id)->toBe($appId)
        ->and($app->container_name)->toBe('myapp-2')
        ->and($app->compose_project)->toBe('myproject')
        ->and($app->compose_service)->toBe('web')
        ->and($app->compose_container_number)->toBe(1)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(1)
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(1)
        ->and($dataItem->fresh()->application_id)->toBe($appId);
});

it('a container with the operator label re-links', function (): void {
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.stratum.application":"myapp-key-123"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->firstOrFail();
    $appId = $app->id;
    $dataItem = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->firstOrFail();

    // Second run: different container name, different image, but same operator label
    $dockerPs = "myapp-new\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-new","Name":"/myapp-new","Config":{"Hostname":"myapp-new","Image":"myapp:v2","Labels":{"com.stratum.application":"myapp-key-123"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Application should be the same (same ID), container_name updated
    $app = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-new')->firstOrFail();
    expect($app->id)->toBe($appId)
        ->and($app->container_name)->toBe('myapp-new')
        ->and($app->image)->toBe('myapp:v2')
        ->and($app->identity_key)->toBe('myapp-key-123')
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(1)
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(1)
        ->and($dataItem->fresh()->application_id)->toBe($appId);
});

it('a one-off container creates a new row', function (): void {
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1","com.docker.compose.oneoff":"True"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->firstOrFail();
    $appId = $app->id;

    // Second run: another one-off container with same compose labels
    $dockerPs = "myapp-2\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-2","Name":"/myapp-2","Config":{"Hostname":"myapp-2","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1","com.docker.compose.oneoff":"True"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Both one-off containers should create separate application rows
    expect(Application::where('server_id', $this->server->id)->count())->toBe(2)
        ->and(Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->count())->toBe(1)
        ->and(Application::where('server_id', $this->server->id)->where('container_name', 'myapp-2')->count())->toBe(1);
});

it('two existing applications matching the same key produce a new row', function (): void {
    // First, create an application with compose project/service/number
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Now manually create a SECOND application with the same identity key
    // (simulating a pre-existing duplicate in the database)
    $firstApp = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->firstOrFail();
    Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => 'myapp-old',
        'slug' => 'myapp-old',
        'name' => 'myapp-old',
        'image' => 'myapp:latest',
        'compose_project' => 'myproject',
        'compose_service' => 'web',
        'compose_container_number' => 1,
        'metadata' => ['labels' => [
            'com.docker.compose.project' => 'myproject',
            'com.docker.compose.service' => 'web',
            'com.docker.compose.container-number' => '1',
        ]],
    ]);

    // Second run: new container with same compose project/service/number
    $dockerPs = "myapp-new\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-new","Name":"/myapp-new","Config":{"Hostname":"myapp-new","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Should create a new row (not update either existing one) because there are multiple matches
    expect(Application::where('server_id', $this->server->id)->count())->toBe(3)
        ->and(Application::where('server_id', $this->server->id)->where('container_name', 'myapp-new')->count())->toBe(1);
});

it('ambiguous discovery creates a pending proposal with candidate ids', function (): void {
    // First, create an application with compose project/service/number
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Now manually create a SECOND application with the same identity key
    // (simulating a pre-existing duplicate in the database)
    $firstApp = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-1')->firstOrFail();
    $secondApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => 'myapp-old',
        'slug' => 'myapp-old',
        'name' => 'myapp-old',
        'image' => 'myapp:latest',
        'compose_project' => 'myproject',
        'compose_service' => 'web',
        'compose_container_number' => 1,
        'metadata' => ['labels' => [
            'com.docker.compose.project' => 'myproject',
            'com.docker.compose.service' => 'web',
            'com.docker.compose.container-number' => '1',
        ]],
    ]);

    // Second run: new container with same compose project/service/number
    $dockerPs = "myapp-new\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-new","Name":"/myapp-new","Config":{"Hostname":"myapp-new","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Should create a new row (not update either existing one) because there are multiple matches
    expect(Application::where('server_id', $this->server->id)->count())->toBe(3);

    // The new application should have a pending proposal with both candidate IDs
    $newApp = Application::where('server_id', $this->server->id)->where('container_name', 'myapp-new')->firstOrFail();
    $proposal = ApplicationIdentityProposal::where('application_id', $newApp->id)->where('status', 'pending')->firstOrFail();

    expect($proposal->candidate_application_ids)->toBeArray()
        ->and(count($proposal->candidate_application_ids))->toBe(2)
        ->and($proposal->candidate_application_ids)->toContain($firstApp->id)
        ->and($proposal->candidate_application_ids)->toContain($secondApp->id)
        ->and($proposal->server_id)->toBe($this->server->id)
        ->and($proposal->status)->toBe('pending')
        ->and($proposal->resolved_at)->toBeNull();
});

it('unique match creates no proposal', function (): void {
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Second run: same container (unique match)
    $dockerPs = "myapp-1\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Should update the existing application, not create a new one
    expect(Application::where('server_id', $this->server->id)->count())->toBe(1);

    // No proposal should be created
    expect(ApplicationIdentityProposal::count())->toBe(0);
});

it('zero candidates creates no proposal', function (): void {
    $dockerPs = "myapp-1\n";

    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 1,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Should create one application with no candidates (no matching rules)
    expect(Application::where('server_id', $this->server->id)->count())->toBe(1);

    // No proposal should be created
    expect(ApplicationIdentityProposal::count())->toBe(0);
});

it('zero-match redeploy with same compose project+working_dir and mount set creates proposal', function (): void {
    // First, create an existing application with compose project/working_dir and a mount
    $dockerPs = "existing-app\n";

    $inspectOutput = <<<'TXT'
{"Id":"existing-app","Name":"/existing-app","Config":{"Hostname":"existing-app","Image":"myorg/myapp:v1","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Verify the existing application was created
    $existingApp = Application::where('server_id', $this->server->id)->where('container_name', 'existing-app')->firstOrFail();
    expect($existingApp->compose_project)->toBe('myproject')
        ->and($existingApp->compose_working_dir)->toBe('/home/user/myproject');

    // Second run: new container with SAME compose project+working_dir and SAME mount destination
    // but DIFFERENT image (different slug) so match() returns no candidates (rung 6 won't match)
    $dockerPs = "new-app\n";
    $inspectOutput = <<<'TXT'
{"Id":"new-app","Name":"/new-app","Config":{"Hostname":"new-app","Image":"otherorg/otherapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // Should create a new application (no identity match)
    expect(Application::where('server_id', $this->server->id)->count())->toBe(2);

    // The new application should have a pending proposal with the existing app as candidate
    $newApp = Application::where('server_id', $this->server->id)->where('container_name', 'new-app')->firstOrFail();
    $proposal = ApplicationIdentityProposal::where('application_id', $newApp->id)->where('status', 'pending')->firstOrFail();

    expect($proposal->candidate_application_ids)->toBeArray()
        ->and(count($proposal->candidate_application_ids))->toBe(1)
        ->and($proposal->candidate_application_ids)->toContain($existingApp->id)
        ->and($proposal->server_id)->toBe($this->server->id)
        ->and($proposal->status)->toBe('pending')
        ->and($proposal->resolved_at)->toBeNull();
});

it('zero-match redeploy with multiple matching stale apps creates proposal with all ids', function (): void {
    // First, create TWO existing applications with same compose project/working_dir and mount
    $dockerPs = "existing-app-1\nexisting-app-2\n";

    $inspectOutput = <<<'TXT'
{"Id":"existing-app-1","Name":"/existing-app-1","Config":{"Hostname":"existing-app-1","Image":"myorg/app1:v1","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data_1","Source":"/var/lib/docker/volumes/myapp_data_1/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"existing-app-2","Name":"/existing-app-2","Config":{"Hostname":"existing-app-2","Image":"myorg/app2:v1","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data_2","Source":"/var/lib/docker/volumes/myapp_data_2/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data1' => '/var/lib/docker/volumes/myapp_data_1/_data',
        'data2' => '/var/lib/docker/volumes/myapp_data_2/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data_1 1 100 B
myapp_data_2 1 200 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 1,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Verify both existing applications were created
    $existingApp1 = Application::where('server_id', $this->server->id)->where('container_name', 'existing-app-1')->firstOrFail();
    $existingApp2 = Application::where('server_id', $this->server->id)->where('container_name', 'existing-app-2')->firstOrFail();
    expect($existingApp1->compose_project)->toBe('myproject')
        ->and($existingApp1->compose_working_dir)->toBe('/home/user/myproject')
        ->and($existingApp2->compose_project)->toBe('myproject')
        ->and($existingApp2->compose_working_dir)->toBe('/home/user/myproject');

    // Second run: new container with SAME compose project+working_dir and SAME mount destination
    // but DIFFERENT image (different slug) so match() returns no candidates
    $dockerPs = "new-app\n";
    $inspectOutput = <<<'TXT'
{"Id":"new-app","Name":"/new-app","Config":{"Hostname":"new-app","Image":"otherorg/otherapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data_1","Source":"/var/lib/docker/volumes/myapp_data_1/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    // Use same paths as first run since we're reusing the same volume
    $paths2 = [
        'data' => '/var/lib/docker/volumes/myapp_data_1/_data',
    ];
    $dfOutput2 = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data_1 1 100 B
TXT;
    $sizes2 = [];
    $cacheHits2 = array_fill_keys($paths2, '');
    $counts2 = array_fill_keys($paths2, "file_count=0\nrecently_modified=0\n");
    $backupPolicies2 = array_fill_keys($paths2, '');
    $executed2 = [];

    [$executor2] = cannedDiscoveryExecutor(
        $this->server, $paths2, $sizes2, $cacheHits2, $counts2, $backupPolicies2, $dfOutput2, $dockerPs, $inspectOutput, $executed2, disconnectCount: 1,
    );

    $service2 = new StorageDiscoveryService($executor2);
    $service2->discover($this->server);

    // Should create a new application (no identity match)
    expect(Application::where('server_id', $this->server->id)->count())->toBe(3);

    // The new application should have a pending proposal with BOTH existing apps as candidates
    $newApp = Application::where('server_id', $this->server->id)->where('container_name', 'new-app')->firstOrFail();
    $proposal = ApplicationIdentityProposal::where('application_id', $newApp->id)->where('status', 'pending')->firstOrFail();

    expect($proposal->candidate_application_ids)->toBeArray()
        ->and(count($proposal->candidate_application_ids))->toBe(2)
        ->and($proposal->candidate_application_ids)->toContain($existingApp1->id)
        ->and($proposal->candidate_application_ids)->toContain($existingApp2->id);
});

it('zero-match redeploy with different mount set creates no proposal', function (): void {
    // First, create an existing application with compose project/working_dir and a mount
    $dockerPs = "existing-app\n";

    $inspectOutput = <<<'TXT'
{"Id":"existing-app","Name":"/existing-app","Config":{"Hostname":"existing-app","Image":"myorg/myapp:v1","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 1,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Second run: new container with SAME compose project+working_dir but DIFFERENT mount destination
    // and DIFFERENT image (different slug) so match() returns no candidates
    $dockerPs = "new-app\n";
    $inspectOutput = <<<'TXT'
{"Id":"new-app","Name":"/new-app","Config":{"Hostname":"new-app","Image":"otherorg/otherapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/different","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths2 = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput2 = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes2 = [];
    $cacheHits2 = array_fill_keys($paths2, '');
    $counts2 = array_fill_keys($paths2, "file_count=0\nrecently_modified=0\n");
    $backupPolicies2 = array_fill_keys($paths2, '');
    $executed2 = [];

    [$executor2] = cannedDiscoveryExecutor(
        $this->server, $paths2, $sizes2, $cacheHits2, $counts2, $backupPolicies2, $dfOutput2, $dockerPs, $inspectOutput, $executed2, disconnectCount: 1,
    );

    $service2 = new StorageDiscoveryService($executor2);
    $service2->discover($this->server);

    // Should create a new application
    expect(Application::where('server_id', $this->server->id)->count())->toBe(2);

    // NO proposal should be created because mount destinations don't match
    expect(ApplicationIdentityProposal::count())->toBe(0);
});

it('zero-match redeploy excludes archived applications', function (): void {
    // First, create an existing application with compose project/working_dir and a mount
    $dockerPs = "existing-app\n";

    $inspectOutput = <<<'TXT'
{"Id":"existing-app","Name":"/existing-app","Config":{"Hostname":"existing-app","Image":"myorg/myapp:v1","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 1,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // Archive the existing application
    $existingApp = Application::where('server_id', $this->server->id)->where('container_name', 'existing-app')->firstOrFail();
    $existingApp->archived_at = now();
    $existingApp->save();

    // Second run: new container with SAME compose project+working_dir and SAME mount destination
    // but DIFFERENT image (different slug) so match() returns no candidates
    $dockerPs = "new-app\n";
    $inspectOutput = <<<'TXT'
{"Id":"new-app","Name":"/new-app","Config":{"Hostname":"new-app","Image":"otherorg/otherapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.project.working_dir":"/home/user/myproject"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths2 = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput2 = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes2 = [];
    $cacheHits2 = array_fill_keys($paths2, '');
    $counts2 = array_fill_keys($paths2, "file_count=0\nrecently_modified=0\n");
    $backupPolicies2 = array_fill_keys($paths2, '');
    $executed2 = [];

    [$executor2] = cannedDiscoveryExecutor(
        $this->server, $paths2, $sizes2, $cacheHits2, $counts2, $backupPolicies2, $dfOutput2, $dockerPs, $inspectOutput, $executed2, disconnectCount: 1,
    );

    $service2 = new StorageDiscoveryService($executor2);
    $service2->discover($this->server);

    // Should create a new application
    expect(Application::where('server_id', $this->server->id)->count())->toBe(2);

    // NO proposal should be created because the matching app is archived
    expect(ApplicationIdentityProposal::count())->toBe(0);
});

it('preserves name_override during re-discovery while updating computed name', function (): void {
    $server = Server::factory()->create();

    // First discovery: create the application
    $dockerPs = "myapp-1\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    config(['application_naming.words' => ['sunshine']]);

    $service = new StorageDiscoveryService($executor);
    $service->discover($server);

    // Get the created application and set a name_override
    $application = Application::where('server_id', $server->id)->where('container_name', 'myapp-1')->firstOrFail();
    $application->name_override = 'my-custom-name';
    $application->save();

    // Second run: same container with updated image (re-discovery)
    $dockerPs = "myapp-1\n";
    $inspectOutput = <<<'TXT'
{"Id":"myapp-1","Name":"/myapp-1","Config":{"Hostname":"myapp-1","Image":"myapp:v2","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($server);

    $application->refresh();

    // The computed name should be updated (new naming scheme: myapp-sunshine-web)
    // The name_override should be preserved
    expect($application->name)->toBe('myapp-sunshine-web')
        ->and($application->name_override)->toBe('my-custom-name')
        ->and($application->displayName())->toBe('my-custom-name');
});

it('excludes archived applications from identity matching and creates a new application', function (): void {
    $dockerPs = "archived-app\n";

    $inspectOutput = <<<'TXT'
{"Id":"archived-app","Name":"/archived-app","Config":{"Hostname":"archived-app","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"archived_data","Source":"/var/lib/docker/volumes/archived_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/archived_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
archived_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2,
    );

    config(['application_naming.words' => ['sunshine']]);

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    // First run creates the application
    $archivedApp = Application::where('server_id', $this->server->id)->where('container_name', 'archived-app')->firstOrFail();
    $archivedAppId = $archivedApp->id;
    $archivedApp->archived_at = now();
    $archivedApp->save();

    // Second run: new container with SAME compose identity but different container name
    $dockerPs = "new-app\n";
    $inspectOutput = <<<'TXT'
{"Id":"new-app","Name":"/new-app","Config":{"Hostname":"new-app","Image":"myapp:latest","Labels":{"com.docker.compose.project":"myproject","com.docker.compose.service":"web","com.docker.compose.container-number":"1"},"Env":[]},"Mounts":[{"Type":"volume","Name":"archived_data","Source":"/var/lib/docker/volumes/archived_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $service->discover($this->server);

    // The archived application should remain unchanged
    $archivedApp->refresh();
    expect($archivedApp->id)->toBe($archivedAppId)
        ->and($archivedApp->archived_at)->not()->toBeNull()
        ->and($archivedApp->container_name)->toBe('archived-app');

    // A NEW application should be created for the new container
    $newApp = Application::where('server_id', $this->server->id)->where('container_name', 'new-app')->firstOrFail();
    expect($newApp->id)->not()->toBe($archivedAppId)
        ->and($newApp->archived_at)->toBeNull()
        ->and($newApp->compose_project)->toBe('myproject')
        ->and($newApp->compose_service)->toBe('web')
        ->and($newApp->compose_container_number)->toBe(1)
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(2)
        ->and(StorageItem::where('server_id', $this->server->id)->count())->toBe(2);
});

it('persists image_digest on first discovery scan', function (): void {
    $dockerPs = "app\n";
    $imageId = 'sha256:'.str_repeat('a', 64);

    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$imageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/app_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $imageDigests = [$imageId => ['nginx@sha256:abcdef1234567890']];
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, imageDigests: $imageDigests,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'app')->firstOrFail();

    expect($app->image)->toBe('nginx:latest')
        ->and($app->image_digest)->toBe('nginx@sha256:abcdef1234567890');
});

it('updates image_digest on re-scan when the digest changes', function (): void {
    $dockerPs = "app\n";
    $firstImageId = 'sha256:'.str_repeat('a', 64);
    $secondImageId = 'sha256:'.str_repeat('b', 64);

    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$firstImageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/app_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $imageDigests = [$firstImageId => ['nginx@sha256:abcdef1234567890']];
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2, imageDigests: $imageDigests,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'app')->firstOrFail();
    $appId = $app->id;

    expect($app->image_digest)->toBe('nginx@sha256:abcdef1234567890');

    // Second run: the image was pulled again, so the container's Image id and
    // the image's RepoDigests both changed.
    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$secondImageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;
    $imageDigests[$secondImageId] = ['nginx@sha256:fedcba0987654321'];

    $service->discover($this->server);

    $app->refresh();
    expect($app->id)->toBe($appId)
        ->and($app->image_digest)->toBe('nginx@sha256:fedcba0987654321');
});

it('sets image_digest to null when the image has no RepoDigests on re-scan', function (): void {
    $dockerPs = "app\n";
    $firstImageId = 'sha256:'.str_repeat('a', 64);
    $secondImageId = 'sha256:'.str_repeat('b', 64);

    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$firstImageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/app_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $imageDigests = [$firstImageId => ['nginx@sha256:abcdef1234567890']];
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, disconnectCount: 2, imageDigests: $imageDigests,
    );

    $service = new StorageDiscoveryService($executor);
    $service->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'app')->firstOrFail();
    $appId = $app->id;

    expect($app->image_digest)->toBe('nginx@sha256:abcdef1234567890');

    // Second run: the image is present but has no RepoDigests (e.g. built
    // locally, never pulled from a registry).
    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$secondImageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;
    $imageDigests[$secondImageId] = [];

    $service->discover($this->server);

    $app->refresh();
    expect($app->id)->toBe($appId)
        ->and($app->image_digest)->toBeNull();
});

it('keeps image_digest null when it was never set and the image has no RepoDigests', function (): void {
    $dockerPs = "app\n";
    $imageId = 'sha256:'.str_repeat('c', 64);

    $inspectOutput = <<<TXT
{"Id":"app","Name":"/app","Image":"{$imageId}","Config":{"Hostname":"app","Image":"nginx:latest","Labels":{}},"Mounts":[{"Type":"volume","Name":"app_data","Source":"/var/lib/docker/volumes/app_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/app_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
app_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $imageDigests = [$imageId => []];
    $executed = [];

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed, imageDigests: $imageDigests,
    );

    (new StorageDiscoveryService($executor))->discover($this->server);

    $app = Application::where('server_id', $this->server->id)->where('container_name', 'app')->firstOrFail();

    expect($app->image)->toBe('nginx:latest')
        ->and($app->image_digest)->toBeNull();
});

it('never discovers Stratum-owned containers and archives a pre-existing application row for one', function (): void {
    $ownedName = 'stratum-verify-1-2-myapp';
    $dockerPs = "owned-id\nnormal-id\n";

    $inspectOutput = <<<'TXT'
{"Id":"owned-id","Name":"/stratum-verify-1-2-myapp","Config":{"Hostname":"stratum-verify-1-2-myapp","Image":"nginx:latest","Labels":{"com.stratum.managed":"verification","com.stratum.run":"2"},"Env":[]},"Mounts":[{"Type":"volume","Name":"owned_data","Source":"/var/lib/docker/volumes/owned_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"normal-id","Name":"/myapp","Config":{"Hostname":"myapp","Image":"nginx:latest","Labels":{},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => $ownedName,
        'archived_at' => null,
    ]);

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    expect($items)->toHaveCount(1)
        ->and($items->first()->docker_volume_name)->toBe('myapp_data');

    $ownedApp = Application::where('server_id', $this->server->id)->where('container_name', $ownedName)->firstOrFail();
    expect($ownedApp->archived_at)->not->toBeNull();

    $normalApp = Application::where('server_id', $this->server->id)->where('container_name', 'myapp')->firstOrFail();
    expect($normalApp->archived_at)->toBeNull()
        ->and(StorageItem::where('server_id', $this->server->id)->where('docker_volume_name', 'owned_data')->exists())->toBeFalse()
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(2);
});

it('archives a pre-existing stratum-deploy-pull- application row on the next discovery scan while a normal row still discovers', function (): void {
    $ownedName = 'stratum-deploy-pull-test-project-abc';
    $dockerPs = "owned-id\nnormal-id\n";

    $inspectOutput = <<<'TXT'
{"Id":"owned-id","Name":"/stratum-deploy-pull-test-project-abc","Config":{"Hostname":"stratum-deploy-pull-test-project-abc","Image":"nginx:latest","Labels":{},"Env":[]},"Mounts":[{"Type":"volume","Name":"owned_data","Source":"/var/lib/docker/volumes/owned_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"normal-id","Name":"/myapp","Config":{"Hostname":"myapp","Image":"nginx:latest","Labels":{},"Env":[]},"Mounts":[{"Type":"volume","Name":"myapp_data","Source":"/var/lib/docker/volumes/myapp_data/_data","Destination":"/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
TXT;

    $paths = [
        'data' => '/var/lib/docker/volumes/myapp_data/_data',
    ];
    $dfOutput = <<<'TXT'
Local Volumes space usage:

VOLUME NAME   LINKS   SIZE
myapp_data 1 100 B
TXT;
    $sizes = [];
    $cacheHits = array_fill_keys($paths, '');
    $counts = array_fill_keys($paths, "file_count=0\nrecently_modified=0\n");
    $backupPolicies = array_fill_keys($paths, '');
    $executed = [];

    Application::factory()->create([
        'server_id' => $this->server->id,
        'container_name' => $ownedName,
        'archived_at' => null,
    ]);

    [$executor] = cannedDiscoveryExecutor(
        $this->server, $paths, $sizes, $cacheHits, $counts, $backupPolicies, $dfOutput, $dockerPs, $inspectOutput, $executed,
    );

    $items = (new StorageDiscoveryService($executor))->discover($this->server);

    expect($items)->toHaveCount(1)
        ->and($items->first()->docker_volume_name)->toBe('myapp_data');

    $ownedApp = Application::where('server_id', $this->server->id)->where('container_name', $ownedName)->firstOrFail();
    expect($ownedApp->archived_at)->not->toBeNull();

    $normalApp = Application::where('server_id', $this->server->id)->where('container_name', 'myapp')->firstOrFail();
    expect($normalApp->archived_at)->toBeNull()
        ->and(StorageItem::where('server_id', $this->server->id)->where('docker_volume_name', 'owned_data')->exists())->toBeFalse()
        ->and(Application::where('server_id', $this->server->id)->count())->toBe(2);
});
