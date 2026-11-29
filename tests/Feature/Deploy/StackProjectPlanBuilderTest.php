<?php

use App\Enums\BackupStatus;
use App\Enums\MountType;
use App\Enums\RestoreStatus;
use App\Enums\StackPlanIssueKind;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Deploy\StackPlanBuildException;
use App\Services\Deploy\StackProjectPlanBuilder;
use App\Services\Shared\ComposeInputResolver;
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

    $this->composeInputResolver = new ComposeInputResolver;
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

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

it('builds database dump_source with trailing slash targetPath using ComposeInputResolver (no double slash)', function (): void {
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
        'application_id' => $dbApp->id,
        'docker_volume_name' => 'web-app_db_data',
        'mount_path' => '/var/lib/postgresql/data',
        'mount_type' => MountType::VOLUME,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1/', // trailing slash
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
        targetPath: '/var/tmp/stratum/restores/1/1/1/', // trailing slash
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

    expect($project['databases'])->toHaveCount(1);
    $db = $project['databases'][0];
    expect($db['dump_source'])->toBe('/var/tmp/stratum/restores/1/1/1/var/tmp/stratum/1/1/dumps/web-app-db.sql');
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

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

it('skips orphaned volume and records UndeclaredVolume issue with error=null', function (): void {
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

    // Declared volume (has a corresponding storage item)
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'web-app_declared_vol',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    // Orphaned volume (exists in storage but not declared in compose)
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'undeclared_volume',
        'mount_path' => '/var/lib/other',
        'mount_type' => MountType::VOLUME,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - declared_vol:/var/lib/data\nvolumes:\n  declared_vol:\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

    // Plan succeeds, error is null because only orphaned volumes were skipped
    expect($project['error'])->toBeNull();
    // Only the declared volume is in the plan
    expect($project['volumes'])->toHaveCount(1);
    expect($project['volumes'][0]['key'])->toBe('declared_vol');
    // Issue is recorded for the orphaned volume
    expect($project['issues'])->toHaveCount(1);
    $issue = $project['issues'][0];
    expect($issue->kind)->toBe(StackPlanIssueKind::UndeclaredVolume);
    expect($issue->message)->toBe('volume undeclared_volume is not declared in the compose files of project web-app');
    expect($issue->project)->toBe('web-app');
    expect($issue->volumeName)->toBe('undeclared_volume');
    expect($issue->service)->toBeNull();
});

it('keeps declared volume and skips orphaned volume in same project', function (): void {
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

    // Declared volume
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'web-app_declared_vol',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    // Orphaned volume (not declared in compose)
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'docker_volume_name' => 'orphaned_volume',
        'mount_path' => '/var/lib/other',
        'mount_type' => MountType::VOLUME,
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - declared_vol:/var/lib/data\nvolumes:\n  declared_vol:\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

    // Plan succeeds, error is null
    expect($project['error'])->toBeNull();
    // Only the declared volume is in the plan
    expect($project['volumes'])->toHaveCount(1);
    expect($project['volumes'][0]['key'])->toBe('declared_vol');
    // Issue is recorded for the orphaned volume
    expect($project['issues'])->toHaveCount(1);
    $issue = $project['issues'][0];
    expect($issue->kind)->toBe(StackPlanIssueKind::UndeclaredVolume);
    expect($issue->message)->toBe('volume orphaned_volume is not declared in the compose files of project web-app');
    expect($issue->project)->toBe('web-app');
    expect($issue->volumeName)->toBe('orphaned_volume');
    expect($issue->service)->toBeNull();
});

it('emits ExternalVolume issue with correct context and message', function (): void {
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

    // Volume declared as external in compose
    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - ext_vol:/var/lib/data\nvolumes:\n  ext_vol:\n    external: true\n    name: my_external_volume\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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

    expect($project['error'])->toBe('volume my_external_volume is external; deploy cannot remap it');
    expect($project['issues'])->toHaveCount(1);
    $issue = $project['issues'][0];
    expect($issue->kind)->toBe(StackPlanIssueKind::ExternalVolume);
    expect($issue->message)->toBe('volume my_external_volume is external; deploy cannot remap it');
    expect($issue->project)->toBe('web-app');
    expect($issue->volumeName)->toBe('my_external_volume');
    expect($issue->service)->toBeNull();
});

it('emits MissingDump issue with correct context and message', function (): void {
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

    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    environment:\n      POSTGRES_USER: myuser\n      POSTGRES_DB: mydb\n      POSTGRES_PASSWORD: secretpass\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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
        manifestDbDumps: [],
        dumpProjectKey: 'web-app',
        requireDatabaseDumps: true,
    );

    expect($project['error'])->toBe('no completed database dump for service db in project web-app');
    expect($project['issues'])->toHaveCount(1);
    $issue = $project['issues'][0];
    expect($issue->kind)->toBe(StackPlanIssueKind::MissingDump);
    expect($issue->message)->toBe('no completed database dump for service db in project web-app');
    expect($issue->project)->toBe('web-app');
    expect($issue->volumeName)->toBeNull();
    expect($issue->service)->toBe('db');
});

it('emits CredentialDerivation issue with correct context and message', function (): void {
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
        'runtime_env' => [], // Missing required env vars for credential derivation
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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
        requireDatabaseDumps: true,
    );

    expect($project['error'])->toBe('cannot derive database credentials for service db in project web-app');
    expect($project['issues'])->toHaveCount(1);
    $issue = $project['issues'][0];
    expect($issue->kind)->toBe(StackPlanIssueKind::CredentialDerivation);
    expect($issue->message)->toBe('cannot derive database credentials for service db in project web-app');
    expect($issue->project)->toBe('web-app');
    expect($issue->volumeName)->toBeNull();
    expect($issue->service)->toBe('db');
});

it('records UndeclaredVolume issue and error from database failure', function (): void {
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
        'runtime_env' => [],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    // Undeclared volume (orphaned)
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $webApp->id,
        'docker_volume_name' => 'undeclared_volume',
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

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n",
    ];

    $builder = new StackProjectPlanBuilder($this->composeInputResolver);

    $project = $builder->build(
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
        storageItems: collect([
            $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
            $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
        ]),
        manifestDbDumps: [],
        dumpProjectKey: 'web-app',
        requireDatabaseDumps: true,
    );

    // Error comes from database failure only (orphaned volume is skipped, not an error)
    expect($project['error'])->toBe('no completed database dump for service db in project web-app');
    expect($project['issues'])->toHaveCount(2);

    $volumeIssue = collect($project['issues'])->firstWhere('kind', StackPlanIssueKind::UndeclaredVolume);
    expect($volumeIssue)->not->toBeNull();
    expect($volumeIssue->kind)->toBe(StackPlanIssueKind::UndeclaredVolume);
    expect($volumeIssue->volumeName)->toBe('undeclared_volume');
    expect($volumeIssue->service)->toBeNull();

    $dbIssue = collect($project['issues'])->firstWhere('kind', StackPlanIssueKind::MissingDump);
    expect($dbIssue)->not->toBeNull();
    expect($dbIssue->kind)->toBe(StackPlanIssueKind::MissingDump);
    expect($dbIssue->volumeName)->toBeNull();
    expect($dbIssue->service)->toBe('db');
});

describe('StackProjectPlanBuilder::build - image overrides', function (): void {
    it('an override map sets the service image without changing the engine', function (): void {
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
            'image' => 'nginx:1.24-alpine',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'web']],
        ]);

        $dbApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'container_name' => 'web-app-db-1',
            'image' => 'postgres:15-alpine',
            'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
            'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);

        // Pass imageOverrides with digests for both services
        $imageOverrides = [
            'web' => 'nginx@sha256:webdigest123',
            'db' => 'postgres@sha256:dbdigest456',
        ];

        $project = $builder->build(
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
            storageItems: collect([
                $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
            ]),
            manifestDbDumps: $this->backup->manifest['db_dumps'] ?? [],
            dumpProjectKey: 'web-app',
            imageOverrides: $imageOverrides,
        );

        // Both services should have the override images
        expect($project['services'])->toHaveCount(2);

        $webService = collect($project['services'])->firstWhere('name', 'web');
        expect($webService)->not->toBeNull();
        expect($webService['image'])->toBe('nginx@sha256:webdigest123');
        // Engine should be derived from Application image (nginx:1.24-alpine -> null)
        expect($webService['engine'])->toBeNull();

        $dbService = collect($project['services'])->firstWhere('name', 'db');
        expect($dbService)->not->toBeNull();
        expect($dbService['image'])->toBe('postgres@sha256:dbdigest456');
        // Engine should be derived from Application image (postgres:15-alpine -> postgres)
        expect($dbService['engine'])->toBe('postgres');
    });

    it('service without override uses Application image', function (): void {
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
            'image' => 'nginx:1.24-alpine',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'web']],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);

        // Empty imageOverrides
        $imageOverrides = [];

        $project = $builder->build(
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
            imageOverrides: $imageOverrides,
        );

        expect($project['services'])->toHaveCount(1);
        $service = $project['services'][0];
        expect($service['name'])->toBe('web');
        expect($service['image'])->toBe('nginx:1.24-alpine');
        expect($service['engine'])->toBeNull();
    });
});

describe('StackProjectPlanBuilder::build - excluded source path authority', function (): void {
    it('single excluded bind uses the provided path as both source and destination', function (): void {
        $webApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        $excludedBind = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/www/html',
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
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$webApp],
            storageItems: collect([$webApp->id => StorageItem::where('application_id', $webApp->id)->get()]),
            manifestDbDumps: [],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedBind->id => '/mnt/external/data/web-content'],
        );

        expect($project['binds'])->toHaveCount(1);
        $bind = $project['binds'][0];
        expect($bind['host_path'])->toBe('/data/web-content');
        expect($bind['source'])->toBe('/mnt/external/data/web-content');
        expect($bind['destination'])->toBe('/mnt/external/data/web-content');
        expect($bind['move'])->toBeTrue();
    });

    it('single excluded volume uses the provided path as both source and destination', function (): void {
        $webApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        $excludedVolume = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'docker_volume_name' => 'web-app_assets',
            'mount_path' => '/srv/assets',
            'mount_type' => MountType::VOLUME,
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - assets:/srv/assets\nvolumes:\n  assets:\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            composeDir: '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$webApp],
            storageItems: collect([$webApp->id => StorageItem::where('application_id', $webApp->id)->get()]),
            manifestDbDumps: [],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedVolume->id => '/mnt/external/volumes/assets'],
        );

        expect($project['volumes'])->toHaveCount(1);
        $volume = $project['volumes'][0];
        expect($volume['key'])->toBe('assets');
        expect($volume['source'])->toBe('/mnt/external/volumes/assets');
        expect($volume['destination'])->toBe('/mnt/external/volumes/assets');
        expect($project['error'])->toBeNull();
    });

    it('excluded-first bind with conflicting included bind throws AmbiguousExcludedSource', function (): void {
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

        $excludedBind = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/www/html',
            'mount_type' => MountType::BIND,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $dbApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/web-content:/var/lib/postgresql/data\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        try {
            $builder->build(
                targetPath: '/var/tmp/stratum/restores/1/1/1',
                projectName: 'web-app',
                workingDir: '/opt/web',
                slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
                deployPath: $deployPath,
                composeDir: $deployPath.'/compose',
                composeYaml: $composeYaml,
                projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
                envSourcePath: null,
                applications: [$webApp, $dbApp],
                storageItems: collect([
                    $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                    $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
                ]),
                manifestDbDumps: [],
                dumpProjectKey: 'web-app',
                excludedSourcePaths: [$excludedBind->id => '/mnt/external/data/web-content'],
            );
            $this->fail('expected StackPlanBuildException for an excluded bind conflicting with an included bind');
        } catch (StackPlanBuildException $e) {
            expect($e->issue->kind)->toBe(StackPlanIssueKind::AmbiguousExcludedSource);
            expect($e->getMessage())->toBe("excluded source path '/mnt/external/data/web-content' for bind /data/web-content conflicts with the included destination '{$deployPath}/data/data/web-content' in project web-app");
            expect($e->issue->project)->toBe('web-app');
            expect($e->issue->volumeName)->toBeNull();
            expect($e->issue->service)->toBeNull();
        }
    });

    it('included-first bind with conflicting excluded bind throws AmbiguousExcludedSource', function (): void {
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

        $excludedBind = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/www/html',
            'mount_type' => MountType::BIND,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $dbApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/web-content:/var/lib/postgresql/data\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        try {
            $builder->build(
                targetPath: '/var/tmp/stratum/restores/1/1/1',
                projectName: 'web-app',
                workingDir: '/opt/web',
                slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
                deployPath: $deployPath,
                composeDir: $deployPath.'/compose',
                composeYaml: $composeYaml,
                projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
                envSourcePath: null,
                applications: [$dbApp, $webApp],
                storageItems: collect([
                    $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                    $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
                ]),
                manifestDbDumps: [],
                dumpProjectKey: 'web-app',
                excludedSourcePaths: [$excludedBind->id => '/mnt/external/data/web-content'],
            );
            $this->fail('expected StackPlanBuildException for an excluded bind conflicting with an included bind');
        } catch (StackPlanBuildException $e) {
            expect($e->issue->kind)->toBe(StackPlanIssueKind::AmbiguousExcludedSource);
            expect($e->getMessage())->toBe("excluded source path '/mnt/external/data/web-content' for bind /data/web-content conflicts with the included destination '{$deployPath}/data/data/web-content' in project web-app");
            expect($e->issue->project)->toBe('web-app');
            expect($e->issue->volumeName)->toBeNull();
            expect($e->issue->service)->toBeNull();
        }
    });

    it('excluded-first bind matching the included destination keeps the provided source with move=true', function (): void {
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

        $excludedBind = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/www/html',
            'mount_type' => MountType::BIND,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $dbApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/web-content:/var/lib/postgresql/data\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        // The provided path equals the destination the included data-dir bind computes.
        $provided = $deployPath.'/data/data/web-content';

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: $deployPath,
            composeDir: $deployPath.'/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$webApp, $dbApp],
            storageItems: collect([
                $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
            ]),
            manifestDbDumps: [
                [
                    'compose_project' => 'web-app',
                    'service' => 'db',
                    'container_name' => 'web-app-db-1',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                    'status' => 'ok',
                ],
            ],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedBind->id => $provided],
        );

        expect($project['binds'])->toHaveCount(1);
        $bind = $project['binds'][0];
        expect($bind['host_path'])->toBe('/data/web-content');
        expect($bind['source'])->toBe($provided);
        expect($bind['destination'])->toBe($provided);
        expect($bind['move'])->toBeTrue();
    });

    it('included-first bind matching the included destination keeps the provided source with move=true', function (): void {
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

        $excludedBind = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/www/html',
            'mount_type' => MountType::BIND,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $dbApp->id,
            'host_path' => '/data/web-content',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/web-content:/var/www/html\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/web-content:/var/lib/postgresql/data\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        // The provided path equals the destination the included data-dir bind computes.
        $provided = $deployPath.'/data/data/web-content';

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: $deployPath,
            composeDir: $deployPath.'/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$dbApp, $webApp],
            storageItems: collect([
                $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                $dbApp->id => StorageItem::where('application_id', $dbApp->id)->get(),
            ]),
            manifestDbDumps: [
                [
                    'compose_project' => 'web-app',
                    'service' => 'db',
                    'container_name' => 'web-app-db-1',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                    'status' => 'ok',
                ],
            ],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedBind->id => $provided],
        );

        expect($project['binds'])->toHaveCount(1);
        $bind = $project['binds'][0];
        expect($bind['host_path'])->toBe('/data/web-content');
        expect($bind['source'])->toBe($provided);
        expect($bind['destination'])->toBe($provided);
        expect($bind['move'])->toBeTrue();
    });

    it('excluded-first volume with conflicting included volume emits AmbiguousExcludedSource issue', function (): void {
        $webApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        $workerApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'node:20-alpine',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'worker']],
        ]);

        $excludedVolume = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'docker_volume_name' => 'web-app_assets',
            'mount_path' => '/srv/assets',
            'mount_type' => MountType::VOLUME,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $workerApp->id,
            'docker_volume_name' => 'web-app_assets',
            'mount_path' => '/srv/assets',
            'mount_type' => MountType::VOLUME,
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - assets:/srv/assets\n  worker:\n    image: node:20-alpine\n    volumes:\n      - assets:/srv/assets\nvolumes:\n  assets:\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: $deployPath,
            composeDir: $deployPath.'/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$webApp, $workerApp],
            storageItems: collect([
                $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                $workerApp->id => StorageItem::where('application_id', $workerApp->id)->get(),
            ]),
            manifestDbDumps: [],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedVolume->id => '/mnt/external/volumes/assets'],
        );

        $message = "excluded source path '/mnt/external/volumes/assets' for volume web-app_assets conflicts with the included destination '{$deployPath}/volumes/assets' in project web-app";

        expect($project['error'])->toBe($message);
        expect($project['volumes'])->toBe([]);
        expect($project['issues'])->toHaveCount(1);
        $issue = $project['issues'][0];
        expect($issue->kind)->toBe(StackPlanIssueKind::AmbiguousExcludedSource);
        expect($issue->message)->toBe($message);
        expect($issue->project)->toBe('web-app');
        expect($issue->volumeName)->toBe('web-app_assets');
        expect($issue->service)->toBeNull();
    });

    it('included-first volume with conflicting excluded volume emits AmbiguousExcludedSource issue', function (): void {
        $webApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        $workerApp = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'node:20-alpine',
            'metadata' => ['labels' => ['com.docker.compose.service' => 'worker']],
        ]);

        $excludedVolume = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $webApp->id,
            'docker_volume_name' => 'web-app_assets',
            'mount_path' => '/srv/assets',
            'mount_type' => MountType::VOLUME,
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $workerApp->id,
            'docker_volume_name' => 'web-app_assets',
            'mount_path' => '/srv/assets',
            'mount_type' => MountType::VOLUME,
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - assets:/srv/assets\n  worker:\n    image: node:20-alpine\n    volumes:\n      - assets:/srv/assets\nvolumes:\n  assets:\n",
        ];

        $builder = new StackProjectPlanBuilder($this->composeInputResolver);
        $deployPath = '/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app';

        $project = $builder->build(
            targetPath: '/var/tmp/stratum/restores/1/1/1',
            projectName: 'web-app',
            workingDir: '/opt/web',
            slug: 'stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app',
            deployPath: $deployPath,
            composeDir: $deployPath.'/compose',
            composeYaml: $composeYaml,
            projectComposePaths: ['/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml'],
            envSourcePath: null,
            applications: [$workerApp, $webApp],
            storageItems: collect([
                $webApp->id => StorageItem::where('application_id', $webApp->id)->get(),
                $workerApp->id => StorageItem::where('application_id', $workerApp->id)->get(),
            ]),
            manifestDbDumps: [],
            dumpProjectKey: 'web-app',
            excludedSourcePaths: [$excludedVolume->id => '/mnt/external/volumes/assets'],
        );

        $message = "excluded source path '/mnt/external/volumes/assets' for volume web-app_assets conflicts with the included destination '{$deployPath}/volumes/assets' in project web-app";

        expect($project['error'])->toBe($message);
        expect($project['volumes'])->toBe([]);
        expect($project['issues'])->toHaveCount(1);
        $issue = $project['issues'][0];
        expect($issue->kind)->toBe(StackPlanIssueKind::AmbiguousExcludedSource);
        expect($issue->message)->toBe($message);
        expect($issue->project)->toBe('web-app');
        expect($issue->volumeName)->toBe('web-app_assets');
        expect($issue->service)->toBeNull();
    });
});
