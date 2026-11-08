<?php

use App\Enums\BackupStatus;
use App\Enums\MountType;
use App\Enums\RestoreStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Deploy\StackProjectPlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Source Server']);
    $this->targetServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Target Server']);

    $this->destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);

    $this->backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $this->destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap123',
    ]);
});

it('builds project with binds, volumes, and databases', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'web-app',
                    'service' => 'db',
                    'container_name' => 'web-app-db-1',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                    'status' => 'ok',
                ],
            ],
        ],
    ]);

    $webApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $webApp->id,
        'host_path' => '/data/web-content',
        'mount_path' => '/var/www/html',
        'mount_type' => MountType::BIND,
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'docker_volume_name' => 'web-app_db_data',
        'mount_path' => '/var/lib/postgresql/data',
        'mount_type' => MountType::VOLUME,
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/init-scripts',
        'mount_path' => '/docker-entrypoint-initdb.d',
        'mount_type' => MountType::BIND,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\n      - /data/init-scripts:/docker-entrypoint-initdb.d\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
    ];

    $builder = new StackProjectPlanBuilder;

    $project = $builder->build(
        sourceServer: $this->server,
        backup: $this->backup,
        targetPath: '/var/tmp/stratum/restores/1/1/1',
        projectName: 'web-app',
        workingDir: '/opt/web',
        slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
        composeYaml: $composeYaml,
        projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
        envSourcePath: null,
        applications: [$webApp, $dbApp],
        storageItems: collect([$webApp->id => StorageItem::where('application_id', $webApp->id)->get(), $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get()]),
        manifestDbDumps: $this->backup->manifest['db_dumps'] ?? [],
        dumpProjectKey: 'web-app',
    );

    // Verify bind
    expect($project['binds'])->toHaveCount(2);
    $bind = collect($project['binds'])->firstWhere('host_path', '/data/web-content');
    expect($bind)->not->toBeNull();
    expect($bind['source'])->toBe('/var/tmp/stratum/restores/1/1/1/data/web-content');
    expect($bind['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/data/data/web-content');
    expect($bind['move'])->toBeTrue();

    $initBind = collect($project['binds'])->firstWhere('host_path', '/data/init-scripts');
    expect($initBind)->not->toBeNull();
    expect($initBind['move'])->toBeTrue();

    // Volume should be excluded (database volume)
    expect($project['volumes'])->toHaveCount(0);

    // Verify database
    expect($project['databases'])->toHaveCount(1);
    $db = $project['databases'][0];
    expect($db['service'])->toBe('db');
    expect($db['engine'])->toBe('postgres');
    expect($db['database'])->toBe('mydb');
    expect($db['user'])->toBe('myuser');
    expect($db['password'])->toBe('secretpass');
    expect($db['dump_source'])->toBe('/var/tmp/stratum/restores/1/1/1/var/tmp/stratum/1/1/dumps/web-app-db.sql');
    expect($db['dump_mount'])->toBe('/stratum-dumps');
    expect($db['volume_keys'])->toContain('db_data');
});

it('handles multi-document compose parsing', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'my_named_volume',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    // Multi-document YAML: first document has no name, second has explicit name
    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - ext_vol:/var/lib/data\nvolumes:\n  ext_vol:\n    # first document - no name\n---\nservices:\n  api:\n    image: my-api\nvolumes:\n  ext_vol:\n    name: my_named_volume\n",
    ];

    $builder = new StackProjectPlanBuilder;

    $project = $builder->build(
        sourceServer: $this->server,
        backup: $this->backup,
        targetPath: '/var/tmp/stratum/restores/1/1/1',
        projectName: 'web-app',
        workingDir: '/opt/web',
        slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
        composeYaml: $composeYaml,
        projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
        envSourcePath: null,
        applications: [$app],
        storageItems: collect([$app->id => StorageItem::where('application_id', $app->id)->get()]),
        manifestDbDumps: [],
        dumpProjectKey: 'web-app',
    );

    // Should resolve volume key via name match from second document
    expect($project['volumes'])->toHaveCount(1);
    expect($project['volumes'][0]['key'])->toBe('ext_vol');
});

it('preserves external from any document in multi-document compose', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'my_external_volume',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    // Multi-document YAML: first document has no external, second has external: true
    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - ext_vol:/var/lib/data\nvolumes:\n  ext_vol:\n    # first document - no external\n---\nservices:\n  api:\n    image: my-api\nvolumes:\n  ext_vol:\n    external: true\n    name: my_external_volume\n",
    ];

    $builder = new StackProjectPlanBuilder;

    $project = $builder->build(
        sourceServer: $this->server,
        backup: $this->backup,
        targetPath: '/var/tmp/stratum/restores/1/1/1',
        projectName: 'web-app',
        workingDir: '/opt/web',
        slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
        composeYaml: $composeYaml,
        projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
        envSourcePath: null,
        applications: [$app],
        storageItems: collect([$app->id => StorageItem::where('application_id', $app->id)->get()]),
        manifestDbDumps: [],
        dumpProjectKey: 'web-app',
    );

    // Should have error because volume is external (merged from second document)
    expect($project['error'])->not->toBeNull();
    expect($project['error'])->toContain('external');
});

it('database bind at PGDATA yields move=false while init bind yields move=true', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [
                [
                    'compose_project' => 'web-app',
                    'service' => 'db',
                    'container_name' => 'web-app-db-1',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                    'status' => 'ok',
                ],
            ],
        ],
    ]);

    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass', 'PGDATA=/custom/data/path'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/pgdata',
        'mount_path' => '/custom/data/path',
        'mount_type' => MountType::BIND,
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/init-scripts',
        'mount_path' => '/docker-entrypoint-initdb.d',
        'mount_type' => MountType::BIND,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/pgdata:/custom/data/path\n      - /data/init-scripts:/docker-entrypoint-initdb.d\n",
    ];

    $builder = new StackProjectPlanBuilder;

    $project = $builder->build(
        sourceServer: $this->server,
        backup: $this->backup,
        targetPath: '/var/tmp/stratum/restores/1/1/1',
        projectName: 'web-app',
        workingDir: '/opt/web',
        slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
        composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
        composeYaml: $composeYaml,
        projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
        envSourcePath: null,
        applications: [$dbApp],
        storageItems: collect([$dbApp->id => StorageItem::where('application_id', $dbApp->id)->get()]),
        manifestDbDumps: $this->backup->manifest['db_dumps'] ?? [],
        dumpProjectKey: 'web-app',
    );

    expect($project['binds'])->toHaveCount(2);

    $pgdataBind = collect($project['binds'])->firstWhere('host_path', '/data/pgdata');
    $initBind = collect($project['binds'])->firstWhere('host_path', '/data/init-scripts');

    expect($pgdataBind['move'])->toBeFalse();
    expect($initBind['move'])->toBeTrue();
});
