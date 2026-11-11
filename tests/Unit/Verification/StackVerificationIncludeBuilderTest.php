<?php

use App\Enums\MountType;
use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Verification\ManifestComposeScope;
use App\Services\Verification\StackVerificationIncludeBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('pins storage, compose, and dump include sources on a two-project manifest', function (): void {
    $server = Server::factory()->create();

    $snapshotPaths = [
        '/snap/storage/present',
        '/snap/subject',
        '/snap/dumps',
        '/var/lib/docker/volumes/cachevol/_data',
    ];

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'subject',
                    'working_dir' => '/opt/subject',
                    'files' => ['/snap/subject/docker-compose.yml', '/snap/subject/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'foreign',
                    'working_dir' => '/opt/foreign',
                    'files' => ['/snap/foreign/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'service' => 'db',
                    'dump_path' => '/snap/dumps/db.sql.gz',
                    'status' => 'ok',
                ],
                [
                    'service' => 'cache',
                    'dump_path' => '/snap/dumps/cache.sql.gz',
                    'status' => 'ok',
                ],
            ],
        ],
    ]);

    $subjectAppDb = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'subject',
        'compose_working_dir' => '/opt/subject',
        'compose_service' => 'db',
    ]);
    $subjectAppCache = Application::factory()->create([
        'server_id' => $server->id,
        'compose_project' => 'subject',
        'compose_working_dir' => '/opt/subject',
        'compose_service' => 'cache',
    ]);

    $presentStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $subjectAppDb->id,
        'mount_path' => '/data/present',
        'host_path' => '/snap/storage/present',
    ]);
    $absentStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $subjectAppDb->id,
        'mount_path' => '/data/absent',
        'host_path' => '/snap/storage/absent',
    ]);

    $dbVolumeStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $subjectAppDb->id,
        'name' => 'dbvol',
        'mount_path' => '/var/lib/postgresql/data',
        'host_path' => '/var/lib/docker/volumes/dbvol/_data',
        'docker_volume_name' => 'dbvol',
        'mount_type' => MountType::VOLUME,
    ]);
    $cacheVolumeStorage = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $subjectAppCache->id,
        'name' => 'cachevol',
        'mount_path' => '/data/cache',
        'host_path' => '/var/lib/docker/volumes/cachevol/_data',
        'docker_volume_name' => 'cachevol',
        'mount_type' => MountType::VOLUME,
    ]);

    $storageItems = collect([$presentStorage, $absentStorage, $dbVolumeStorage, $cacheVolumeStorage]);

    $builder = new StackVerificationIncludeBuilder(new ManifestComposeScope);
    $result = $builder->build(
        $backup,
        collect([$subjectAppDb, $subjectAppCache]),
        $storageItems,
        $snapshotPaths,
        'subject',
        '/opt/subject',
        '/target',
    );

    expect($result)->toContain('/snap/storage/present')
        ->and($result)->not->toContain('/snap/storage/absent')
        ->and($result)->toContain('/snap/subject/docker-compose.yml')
        ->and($result)->toContain('/snap/subject/.env')
        ->and($result)->not->toContain('/snap/foreign/docker-compose.yml')
        ->and($result)->toContain('/snap/dumps/db.sql.gz')
        ->and($result)->not->toContain('/snap/dumps/cache.sql.gz');
});
