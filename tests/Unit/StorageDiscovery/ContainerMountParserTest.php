<?php

use App\Services\StorageDiscovery\ContainerMountParser;

$inspectOutput = <<<'TXT'
{"Id":"e5b2f9c0a1d4","Name":"/jellyfin","Config":{"Hostname":"jellyfin","Image":"lscr.io/linuxserver/jellyfin:latest","Labels":{"com.docker.compose.project":"media","com.docker.compose.service":"jellyfin"},"Env":["PUID=1000","PGID=1000","TZ=Etc/UTC"]},"Mounts":[{"Type":"volume","Name":"jellyfin_config","Source":"/var/lib/docker/volumes/jellyfin_config/_data","Destination":"/config","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"volume","Name":"jellyfin_cache","Source":"/var/lib/docker/volumes/jellyfin_cache/_data","Destination":"/cache","Driver":"local","Mode":"","RW":true,"Propagation":""},{"Type":"bind","Name":"","Source":"/mnt/media/jellyfin","Destination":"/media","Mode":"","RW":true,"Propagation":"rprivate"}]}
{"Id":"9d81b4a2c7e0","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16-alpine","Labels":{},"Env":["POSTGRES_PASSWORD=secret","PGDATA=/var/lib/postgresql/data"]},"Mounts":[{"Type":"volume","Name":"pgdata","Source":"/var/lib/docker/volumes/pgdata/_data","Destination":"/var/lib/postgresql/data","Driver":"local","Mode":"","RW":true,"Propagation":""}]}
{"Id":"3c44a6e1b92f","Name":"/transcode-worker","Config":{"Hostname":"transcode-worker","Image":"ghcr.io/home/ffmpeg-worker:release","Labels":{"com.docker.stack.namespace":"jobs"},"Env":[]},"Mounts":[{"Type":"tmpfs","Name":"","Source":"","Destination":"/scratch","Driver":"","Mode":"rw","RW":true,"Propagation":""},{"Type":"tmpfs","Name":"","Source":"","Destination":"/dev/shm","Driver":"","Mode":"rw","RW":true,"Propagation":""}]}
TXT;

it('parses running containers into normalized application and mount records', function () use ($inspectOutput): void {
    $containers = ContainerMountParser::parse($inspectOutput);

    expect($containers)->toHaveCount(3);

    expect($containers[0]['container_name'])->toBe('jellyfin')
        ->and($containers[0]['image'])->toBe('lscr.io/linuxserver/jellyfin:latest')
        ->and($containers[0]['slug'])->toBe('jellyfin')
        ->and($containers[0]['labels'])->toBe([
            'com.docker.compose.project' => 'media',
            'com.docker.compose.service' => 'jellyfin',
        ])
        ->and($containers[0]['env'])->toBe(['PUID=1000', 'PGID=1000', 'TZ=Etc/UTC'])
        ->and($containers[0]['mounts'])->toBe([
            ['type' => 'volume', 'name' => 'jellyfin_config', 'source' => '/var/lib/docker/volumes/jellyfin_config/_data', 'destination' => '/config'],
            ['type' => 'volume', 'name' => 'jellyfin_cache', 'source' => '/var/lib/docker/volumes/jellyfin_cache/_data', 'destination' => '/cache'],
            ['type' => 'bind', 'name' => '', 'source' => '/mnt/media/jellyfin', 'destination' => '/media'],
        ]);
});

it('parses a database container mount', function () use ($inspectOutput): void {
    $containers = ContainerMountParser::parse($inspectOutput);

    expect($containers[1]['container_name'])->toBe('postgres')
        ->and($containers[1]['slug'])->toBe('postgres')
        ->and($containers[1]['labels'])->toBe([])
        ->and($containers[1]['env'])->toBe(['POSTGRES_PASSWORD=secret', 'PGDATA=/var/lib/postgresql/data'])
        ->and($containers[1]['mounts'])->toBe([
            ['type' => 'volume', 'name' => 'pgdata', 'source' => '/var/lib/docker/volumes/pgdata/_data', 'destination' => '/var/lib/postgresql/data'],
        ]);
});

it('keeps tmpfs-only containers with no host-side source', function () use ($inspectOutput): void {
    $containers = ContainerMountParser::parse($inspectOutput);

    expect($containers[2]['container_name'])->toBe('transcode-worker')
        ->and($containers[2]['slug'])->toBe('ffmpeg-worker')
        ->and($containers[2]['env'])->toBe([])
        ->and($containers[2]['mounts'])->toBe([
            ['type' => 'tmpfs', 'name' => '', 'source' => '', 'destination' => '/scratch'],
            ['type' => 'tmpfs', 'name' => '', 'source' => '', 'destination' => '/dev/shm'],
        ]);
});

it('returns an empty list for empty or whitespace-only output', function (): void {
    expect(ContainerMountParser::parse(''))->toBe([])
        ->and(ContainerMountParser::parse("\n\n  \n"))->toBe([]);
});

it('handles missing Config.Env gracefully', function (): void {
    $output = '{"Id":"test","Name":"/test","Config":{"Hostname":"test","Image":"nginx:alpine","Labels":{}},"Mounts":[]}';

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['container_name'])->toBe('test')
        ->and($containers[0]['env'])->toBe([]);
});

it('skips lines that are not valid JSON and containers without mounts', function (): void {
    $output = "this is not json\n{\"Id\":\"x\",\"Name\":\"/empty\",\"Config\":{\"Image\":\"busybox:latest\",\"Labels\":{}},\"Mounts\":[]}\n";

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['container_name'])->toBe('empty')
        ->and($containers[0]['mounts'])->toBe([]);
});

it('strips registries and tags when deriving slugs from image names', function (): void {
    expect(ContainerMountParser::imageSlug('postgres:16-alpine'))->toBe('postgres')
        ->and(ContainerMountParser::imageSlug('lscr.io/linuxserver/jellyfin:latest'))->toBe('jellyfin')
        ->and(ContainerMountParser::imageSlug('ghcr.io/immich-app/immich-server:release'))->toBe('immich-server')
        ->and(ContainerMountParser::imageSlug('redis@sha256:abcdef'))->toBe('redis')
        ->and(ContainerMountParser::imageSlug(''))->toBe('');
});

it('extracts the first RepoDigests entry as image_digest', function (): void {
    $output = '{"Id":"test","Name":"/test","Config":{"Image":"nginx:latest","Labels":{}},"RepoDigests":["nginx@sha256:abcdef1234567890","nginx@sha256:fedcba0987654321"],"Mounts":[]}';

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['image_digest'])->toBe('nginx@sha256:abcdef1234567890')
        ->and($containers[0]['image'])->toBe('nginx:latest');
});

it('returns null image_digest when RepoDigests is absent', function (): void {
    $output = '{"Id":"test","Name":"/test","Config":{"Image":"nginx:latest","Labels":{}},"Mounts":[]}';

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['image_digest'])->toBeNull()
        ->and($containers[0]['image'])->toBe('nginx:latest');
});

it('returns null image_digest when RepoDigests is empty', function (): void {
    $output = '{"Id":"test","Name":"/test","Config":{"Image":"nginx:latest","Labels":{}},"RepoDigests":[],"Mounts":[]}';

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['image_digest'])->toBeNull()
        ->and($containers[0]['image'])->toBe('nginx:latest');
});

it('returns null image_digest when RepoDigests contains no valid string entries', function (): void {
    $output = '{"Id":"test","Name":"/test","Config":{"Image":"nginx:latest","Labels":{}},"RepoDigests":[null,123,{}],"Mounts":[]}';

    $containers = ContainerMountParser::parse($output);

    expect($containers)->toHaveCount(1)
        ->and($containers[0]['image_digest'])->toBeNull()
        ->and($containers[0]['image'])->toBe('nginx:latest');
});
