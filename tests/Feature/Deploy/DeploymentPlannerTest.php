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
use App\Services\Backup\DatabaseContainerDetector;
use App\Services\Deploy\DeploymentPlanner;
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
    $this->stackProjectPlanBuilder = new StackProjectPlanBuilder($this->composeInputResolver);
});

it('builds two projects from manifest.compose_files with slug, working_dir, deploy_path, compose_dir, file and .env destinations', function (): void {
    // Create two projects in manifest
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api-service',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml', '/opt/api/docker-compose.override.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/.env' => "FOO=bar\n",
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml' => "services:\n  api:\n    image: my-api:latest\n",
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.override.yml' => "services:\n  api:\n    environment:\n      DEBUG: 'true'\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    expect($plan['deploy_root'])->toBe('/mnt/deploy');
    expect($plan['projects'])->toHaveCount(2);

    // First project: web-app
    $project1 = $plan['projects'][0];
    expect($project1['project'])->toBe('web-app');
    expect($project1['working_dir'])->toBe('/opt/web');
    expect($project1['slug'])->toBe('stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app');
    expect($project1['deploy_path'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app');
    expect($project1['compose_dir'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose');
    expect($project1['files'])->toHaveCount(1);
    expect($project1['files'][0]['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml');
    expect($project1['files'][0]['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose/docker-compose.yml');
    expect($project1['env'])->not->toBeNull();
    expect($project1['env']['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/web/.env');
    expect($project1['env']['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose/.env');

    // Second project: api-service
    $project2 = $plan['projects'][1];
    expect($project2['project'])->toBe('api-service');
    expect($project2['working_dir'])->toBe('/opt/api');
    expect($project2['slug'])->toBe('stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service');
    expect($project2['deploy_path'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service');
    expect($project2['compose_dir'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service/compose');
    expect($project2['files'])->toHaveCount(2);
    expect($project2['files'][0]['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml');
    expect($project2['files'][0]['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service/compose/docker-compose.yml');
    expect($project2['files'][1]['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.override.yml');
    expect($project2['files'][1]['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-api-service/compose/docker-compose.override.yml');
    expect($project2['env'])->toBeNull();
});

it('a manifest entry with a compose file present in $composeYaml but a .env path absent from $composeYaml yields a project with env === null and the compose file planned', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    // Compose file is present; .env restored path is NOT a key in $composeYaml.
    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    expect($plan['projects'])->toHaveCount(1);
    $project = $plan['projects'][0];
    expect($project['env'])->toBeNull();
    expect($project['files'])->toHaveCount(1);
    expect($project['files'][0]['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml');
});

it('a manifest entry whose first .env is absent from $composeYaml but a later .env is present uses the later .env', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml', '/opt/web/.env.first', '/opt/web/.env'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    // .env.first restored path is absent; the later .env restored path is present.
    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
        '/var/tmp/stratum/restores/1/1/1/opt/web/.env' => "FOO=bar\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    expect($plan['projects'])->toHaveCount(1);
    $project = $plan['projects'][0];
    expect($project['env'])->not->toBeNull();
    expect($project['env']['source'])->toBe('/var/tmp/stratum/restores/1/1/1/opt/web/.env');
    expect($project['env']['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/compose/.env');
});

it('maps a bind host_path under deploy_path/data with original host_path preserved', function (): void {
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

    // Create application with storage item (bind mount)
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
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

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];
    expect($project['binds'])->toHaveCount(1);
    $bind = $project['binds'][0];
    expect($bind['host_path'])->toBe('/data/web-content');  // original host_path preserved
    expect($bind['source'])->toBe('/var/tmp/stratum/restores/1/1/1/data/web-content');  // source under target_path
    // spec: destination = $deploy_path.'/data/'.ltrim($hostPath,'/') = /mnt/deploy/.../data/data/web-content
    expect($bind['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/data/data/web-content');
    expect($bind['move'])->toBeTrue();  // non-database bind -> move=true
});

it('resolves named volume app_db_data to key db_data with source under target_path and destination under deploy_path/volumes', function (): void {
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
        'docker_volume_name' => 'web-app_db_data',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];
    expect($project['volumes'])->toHaveCount(1);
    $volume = $project['volumes'][0];
    expect($volume['key'])->toBe('db_data');
    expect($volume['source'])->toBe('/var/tmp/stratum/restores/1/1/1/var/lib/docker/volumes/web-app_db_data/_data');  // actual source path
    // Str::slug('db_data') = 'db-data'
    expect($volume['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/volumes/db-data');
});

it('excludes postgres service volume from volumes while its dump resolves and credentials are derived from runtime_env', function (): void {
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

    // PostgreSQL application
    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    // Volume for postgres data - should be excluded from volumes
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'docker_volume_name' => 'web-app_db_data',
        'mount_path' => '/var/lib/postgresql/data',
        'mount_type' => MountType::VOLUME,
    ]);

    // Also a bind for init scripts - should be included in binds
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\n      - /data/init-scripts:/docker-entrypoint-initdb.d\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];

    // Volume should be excluded (database volume)
    expect($project['volumes'])->toHaveCount(0);

    // Bind for init scripts should be included with move=true (not data directory)
    expect($project['binds'])->toHaveCount(1);
    $bind = $project['binds'][0];
    expect($bind['host_path'])->toBe('/data/init-scripts');
    expect($bind['move'])->toBeTrue();

    // Database entry should exist with credentials derived
    expect($project['databases'])->toHaveCount(1);
    $db = $project['databases'][0];
    expect($db['service'])->toBe('db');
    expect($db['engine'])->toBe('postgres');
    expect($db['database'])->toBe('mydb');
    expect($db['user'])->toBe('myuser');
    expect($db['password'])->toBe('secretpass');
    expect($db['dump_source'])->toBe('/var/tmp/stratum/restores/1/1/1/var/tmp/stratum/1/1/dumps/web-app-db.sql');
    expect($db['dump_mount'])->toBe('/stratum-dumps');
});

it('throws exception when db dump is skipped', function (): void {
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
                    'status' => 'skipped',  // Not 'ok'
                ],
            ],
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // Should return plan with error instead of throwing
    expect($plan['projects'])->toHaveCount(1);
    $project = $plan['projects'][0];
    expect($project['error'])->not->toBeNull();
    expect($project['error'])->toContain('no completed database dump');
});

it('engineFor detects postgres and returns null for redis', function (): void {
    expect(DatabaseContainerDetector::engineFor('postgres:16-alpine'))->toBe('postgres');
    expect(DatabaseContainerDetector::engineFor('mysql:8.0'))->toBe('mysql');
    expect(DatabaseContainerDetector::engineFor('mariadb:10.11'))->toBe('mariadb');
    expect(DatabaseContainerDetector::engineFor('redis:7'))->toBeNull();
    expect(DatabaseContainerDetector::engineFor('nginx:latest'))->toBeNull();
});

it('postgres bind with mount_path at PGDATA yields move=false while init bind yields move=true', function (): void {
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
    ]);

    // Bind at PGDATA path -> move=false
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/pgdata',
        'mount_path' => '/custom/data/path',
        'mount_type' => MountType::BIND,
    ]);

    // Bind at init path -> move=true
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

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];
    expect($project['binds'])->toHaveCount(2);

    // Find the two binds
    $pgdataBind = collect($project['binds'])->firstWhere('host_path', '/data/pgdata');
    $initBind = collect($project['binds'])->firstWhere('host_path', '/data/init-scripts');

    expect($pgdataBind['move'])->toBeFalse();  // PGDATA bind -> move=false
    expect($initBind['move'])->toBeTrue();     // init bind -> move=true
});

it('postgres with empty PGDATA falls back to default: data-dir bind move=false, init bind move=true', function (): void {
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

    // PostgreSQL application with PGDATA= (empty string)
    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass', 'PGDATA='],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    // Bind at default PGDATA path (/var/lib/postgresql/data) -> should be move=false
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/pgdata',
        'mount_path' => '/var/lib/postgresql/data',
        'mount_type' => MountType::BIND,
    ]);

    // Bind at init path -> should be move=true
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/pgdata:/var/lib/postgresql/data\n      - /data/init-scripts:/docker-entrypoint-initdb.d\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];
    expect($project['binds'])->toHaveCount(2);

    // Find the two binds
    $pgdataBind = collect($project['binds'])->firstWhere('host_path', '/data/pgdata');
    $initBind = collect($project['binds'])->firstWhere('host_path', '/data/init-scripts');

    expect($pgdataBind['move'])->toBeFalse();  // PGDATA bind -> move=false
    expect($initBind['move'])->toBeTrue();     // init bind -> move=true
});

it('shared host_path between database and non-database app yields single entry with move=false', function (): void {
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

    // Database app
    $dbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    // Non-database app
    $webApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    // Shared host_path - database app has it at PGDATA
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $dbApp->id,
        'host_path' => '/data/shared',
        'mount_path' => '/var/lib/postgresql/data',
        'mount_type' => MountType::BIND,
    ]);

    // Same host_path used by non-database app
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $webApp->id,
        'host_path' => '/data/shared',
        'mount_path' => '/var/www/shared',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - /data/shared:/var/lib/postgresql/data\n  web:\n    image: nginx:latest\n    volumes:\n      - /data/shared:/var/www/shared\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    $project = $plan['projects'][0];
    expect($project['binds'])->toHaveCount(1);  // Deduplicated by host_path
    $bind = $project['binds'][0];
    expect($bind['host_path'])->toBe('/data/shared');
    expect($bind['move'])->toBeFalse();  // Because ONE of the contributing binds is a database data dir
});

it('throws when target_path is null or empty', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_path' => null,
    ]);

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);

    expect(fn () => $planner->build($restore, '/mnt/deploy', []))
        ->toThrow(InvalidArgumentException::class, 'restore has no target path');

    $restore->update(['target_path' => '']);
    expect(fn () => $planner->build($restore, '/mnt/deploy', []))
        ->toThrow(InvalidArgumentException::class, 'restore has no target path');
});

it('throws when volume is not declared in compose files', function (): void {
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
        'docker_volume_name' => 'web-app_undeclared_volume',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // Should return plan with error instead of throwing
    expect($plan['projects'])->toHaveCount(1);
    $project = $plan['projects'][0];
    expect($project['error'])->not->toBeNull();
    expect($project['error'])->toContain('not declared');
});

it('throws when volume is external', function (): void {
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
        'docker_volume_name' => 'external_volume',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - external_volume:/var/lib/data\nvolumes:\n  external_volume:\n    external: true\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // Should return plan with error instead of throwing
    expect($plan['projects'])->toHaveCount(1);
    $project = $plan['projects'][0];
    expect($project['error'])->not->toBeNull();
    expect($project['error'])->toContain('external');
});

it('skips manifest entries with status failed', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'failed-app',
                    'working_dir' => '/opt/failed',
                    'files' => ['/opt/failed/docker-compose.yml'],
                    'status' => 'failed',
                ],
            ],
            'db_dumps' => [],
        ],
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

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    expect($plan['projects'])->toHaveCount(1);
    expect($plan['projects'][0]['project'])->toBe('web-app');
});

it('project with compose manifest but no Application rows still plans with empty services', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'orphan-app',
                    'working_dir' => '/opt/orphan',
                    'files' => ['/opt/orphan/docker-compose.yml'],
                    'status' => 'ok',
                ],
            ],
            'db_dumps' => [],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => $this->targetServer->id,
        'target_path' => '/var/tmp/stratum/restores/1/1/1',
        'status' => RestoreStatus::COMPLETED,
    ]);

    $composeYaml = [
        '/var/tmp/stratum/restores/1/1/1/opt/orphan/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    expect($plan['projects'])->toHaveCount(1);
    expect($plan['projects'][0]['project'])->toBe('orphan-app');
    expect($plan['projects'][0]['services'])->toBe([]);
});

it('isolates volumes per project: web-app volume maps while api-service external volume reports error', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api-service',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml'],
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

    $apiApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'api-service',
        'image' => 'nginx:latest',
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $webApp->id,
        'docker_volume_name' => 'web-app_db_data',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $apiApp->id,
        'docker_volume_name' => 'api_db_data',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml' => "services:\n  api:\n    image: nginx:latest\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: api_db_data\n    external: true\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // web-app should be planned successfully with volumes and binds
    $webAppPlan = collect($plan['projects'])->firstWhere('project', 'web-app');
    expect($webAppPlan)->not->toBeNull();
    expect($webAppPlan['error'])->toBeNull();
    expect($webAppPlan['volumes'])->toHaveCount(1);
    expect($webAppPlan['volumes'][0]['key'])->toBe('db_data');
    expect($webAppPlan['binds'])->toBe([]);

    // api-service should have an error for external volume
    $apiServicePlan = collect($plan['projects'])->firstWhere('project', 'api-service');
    expect($apiServicePlan)->not->toBeNull();
    expect($apiServicePlan['error'])->not->toBeNull();
    expect($apiServicePlan['error'])->toContain('external');
});

it('reports undeclared volume error per project while valid project still plans', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api-service',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml'],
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

    $apiApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'api-service',
        'image' => 'nginx:latest',
    ]);

    // web-app has declared volume
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $webApp->id,
        'docker_volume_name' => 'web-app_db_data',
        'mount_path' => '/var/lib/data',
        'mount_type' => MountType::VOLUME,
    ]);

    // api-service has undeclared volume
    StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $apiApp->id,
        'docker_volume_name' => 'api_undeclared_volume',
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
        '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - db_data:/var/lib/data\nvolumes:\n  db_data:\n    name: web-app_db_data\n",
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml' => "services:\n  api:\n    image: nginx:latest\n    volumes:\n      - undeclared_volume:/var/lib/data\nvolumes:\n  undeclared_volume:\n    name: different_name\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // web-app should be planned successfully
    $webAppPlan = collect($plan['projects'])->firstWhere('project', 'web-app');
    expect($webAppPlan)->not->toBeNull();
    expect($webAppPlan['error'])->toBeNull();
    expect($webAppPlan['volumes'])->toHaveCount(1);

    // api-service should have an error for undeclared volume
    $apiServicePlan = collect($plan['projects'])->firstWhere('project', 'api-service');
    expect($apiServicePlan)->not->toBeNull();
    expect($apiServicePlan['error'])->not->toBeNull();
    expect($apiServicePlan['error'])->toContain('not declared');
});

it('reports missing database dump error per project while valid project still plans', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api-service',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml'],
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
                // api-service has no dump
            ],
        ],
    ]);

    $webApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    $webDbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    $apiApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'api-service',
        'container_name' => 'api-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=apiuser', 'POSTGRES_DB=apidb', 'POSTGRES_PASSWORD=apipass'],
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
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml' => "services:\n  api:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // web-app should be planned successfully with database
    $webAppPlan = collect($plan['projects'])->firstWhere('project', 'web-app');
    expect($webAppPlan)->not->toBeNull();
    expect($webAppPlan['error'])->toBeNull();
    expect($webAppPlan['databases'])->toHaveCount(1);

    // api-service should have an error for missing dump
    $apiServicePlan = collect($plan['projects'])->firstWhere('project', 'api-service');
    expect($apiServicePlan)->not->toBeNull();
    expect($apiServicePlan['error'])->not->toBeNull();
    expect($apiServicePlan['error'])->toContain('no completed database dump');
});

it('reports underivable credentials error per project while valid project still plans', function (): void {
    $this->backup->update([
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'web-app',
                    'working_dir' => '/opt/web',
                    'files' => ['/opt/web/docker-compose.yml'],
                    'status' => 'ok',
                ],
                [
                    'project' => 'api-service',
                    'working_dir' => '/opt/api',
                    'files' => ['/opt/api/docker-compose.yml'],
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
                [
                    'compose_project' => 'api-service',
                    'service' => 'db',
                    'container_name' => 'api-db-1',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/api-db.sql',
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

    $webDbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'container_name' => 'web-app-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
        'metadata' => ['labels' => ['com.docker.compose.service' => 'db']],
    ]);

    // api-service has postgres but NO runtime_env -> credentials cannot be derived
    $apiApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'api-service',
        'image' => 'nginx:latest',
    ]);

    $apiDbApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'api-service',
        'container_name' => 'api-db-1',
        'image' => 'postgres:16-alpine',
        'runtime_env' => [], // Missing required env vars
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
        '/var/tmp/stratum/restores/1/1/1/opt/api/docker-compose.yml' => "services:\n  api:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n",
    ];

    $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
    $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

    // web-app should be planned successfully with database
    $webAppPlan = collect($plan['projects'])->firstWhere('project', 'web-app');
    expect($webAppPlan)->not->toBeNull();
    expect($webAppPlan['error'])->toBeNull();
    expect($webAppPlan['databases'])->toHaveCount(1);

    // api-service should have an error for underivable credentials
    $apiServicePlan = collect($plan['projects'])->firstWhere('project', 'api-service');
    expect($apiServicePlan)->not->toBeNull();
    expect($apiServicePlan['error'])->not->toBeNull();
    expect($apiServicePlan['error'])->toContain('cannot derive database credentials');
});

describe('DeploymentPlanner::build - restore-scoped identity and slug collision', function (): void {
    it('two restores of the same project to the same target produce different deploy_path, slug, and compose -p values', function (): void {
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

        $restore1 = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $restore2 = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/2/2',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
            '/var/tmp/stratum/restores/1/2/2/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan1 = $planner->build($restore1, '/mnt/deploy', $composeYaml);
        $plan2 = $planner->build($restore2, '/mnt/deploy', $composeYaml);

        $project1 = $plan1['projects'][0];
        $project2 = $plan2['projects'][0];

        // Different slugs
        expect($project1['slug'])->not->toBe($project2['slug']);
        // Different deploy paths
        expect($project1['deploy_path'])->not->toBe($project2['deploy_path']);
        // Different compose directories
        expect($project1['compose_dir'])->not->toBe($project2['compose_dir']);
        // Both contain the restore ID in slug
        expect($project1['slug'])->toContain((string) $restore1->id);
        expect($project2['slug'])->toContain((string) $restore2->id);
        // Slug format: stratum-<targetServerId>-<restoreId>-<project-slug>
        expect($project1['slug'])->toMatch('/^stratum-'.$this->targetServer->id.'-'.$restore1->id.'-web-app$/');
        expect($project2['slug'])->toMatch('/^stratum-'.$this->targetServer->id.'-'.$restore2->id.'-web-app$/');
    });

    it('two projects whose names slug-collide in one plan throw a named exception or are deterministically disambiguated', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'my_app',       // slugs to 'my-app'
                        'working_dir' => '/opt/app1',
                        'files' => ['/opt/app1/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'my-app',       // also slugs to 'my-app'
                        'working_dir' => '/opt/app2',
                        'files' => ['/opt/app2/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/app1/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
            '/var/tmp/stratum/restores/1/1/1/opt/app2/docker-compose.yml' => "services:\n  api:\n    image: my-api:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);

        // Should throw a named exception (e.g., InvalidArgumentException with specific message)
        // or deterministically disambiguate (e.g., append index)
        // Per the task: "throw a named exception or disambiguate deterministically instead of merging rows"
        expect(fn () => $planner->build($restore, '/mnt/deploy', $composeYaml))
            ->toThrow(InvalidArgumentException::class, 'slug collision');
    });

    it('an unlabelled manifest entry gets a stable unique key, not unknown for every entry', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => null,         // null project
                        'working_dir' => '/opt/app1',
                        'files' => ['/opt/app1/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => '',           // empty project
                        'working_dir' => '/opt/app2',
                        'files' => ['/opt/app2/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'unknown',    // explicitly 'unknown' - should be treated as unlabelled
                        'working_dir' => '/opt/app3',
                        'files' => ['/opt/app3/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/app1/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
            '/var/tmp/stratum/restores/1/1/1/opt/app2/docker-compose.yml' => "services:\n  api:\n    image: my-api:latest\n",
            '/var/tmp/stratum/restores/1/1/1/opt/app3/docker-compose.yml' => "services:\n  db:\n    image: postgres:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(3);

        // Each project should have a unique slug
        $slugs = collect($plan['projects'])->pluck('slug')->all();
        expect($slugs)->toHaveCount(3);
        expect(array_unique($slugs))->toHaveCount(3); // All unique

        // No slug should end in 'unknown' - all three (null, empty, 'unknown') are treated as unlabelled
        $unknownSlugs = array_filter($slugs, fn ($s) => str_ends_with($s, '-unknown'));
        expect($unknownSlugs)->toHaveCount(0);

        // All projects should get unique stable keys derived from manifest entry
        // (e.g., working_dir basename + index)
        foreach ($plan['projects'] as $project) {
            expect($project['slug'])->not->toEndWith('-unknown');
        }
    });

    it('two manifest entries with project unknown and different working dirs produce distinct slugs', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'unknown',
                        'working_dir' => '/opt/app1',
                        'files' => ['/opt/app1/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                    [
                        'project' => 'unknown',
                        'working_dir' => '/opt/app2',
                        'files' => ['/opt/app2/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/app1/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
            '/var/tmp/stratum/restores/1/1/1/opt/app2/docker-compose.yml' => "services:\n  api:\n    image: my-api:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(2);

        // Each project should have a unique slug
        $slugs = collect($plan['projects'])->pluck('slug')->all();
        expect($slugs)->toHaveCount(2);
        expect(array_unique($slugs))->toHaveCount(2); // All unique

        // Neither slug should end in just 'unknown' - both should get derived keys
        foreach ($slugs as $slug) {
            expect($slug)->not->toEndWith('-unknown');
        }

        // Each project should have a distinct deploy_path
        $deployPaths = collect($plan['projects'])->pluck('deploy_path')->all();
        expect($deployPaths)->toHaveCount(2);
        expect(array_unique($deployPaths))->toHaveCount(2);
    });

    it('an explicit non-unknown project keeps its project name and slug unchanged', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'my-app',
                        'working_dir' => '/opt/my-app',
                        'files' => ['/opt/my-app/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/my-app/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(1);
        $project = $plan['projects'][0];
        expect($project['project'])->toBe('my-app');
        expect($project['slug'])->toBe('stratum-'.$this->targetServer->id.'-'.$restore->id.'-my-app');
    });
});

describe('DeploymentPlanner::parseDeclaredVolumes - multi-document merging', function (): void {
    it('merges multi-document declarations preserving external from any document', function (): void {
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

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        $project = $plan['projects'][0];
        // Should have error because volume is external (merged from second document)
        expect($project['error'])->not->toBeNull();
        expect($project['error'])->toContain('external');
    });

    it('merges multi-document declarations preserving explicit name from any document', function (): void {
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

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        $project = $plan['projects'][0];
        // Should resolve volume key via name match from second document
        expect($project['volumes'])->toHaveCount(1);
        expect($project['volumes'][0]['key'])->toBe('ext_vol');
    });

    it('merges multi-document declarations preserving external from FIRST document when second lacks it', function (): void {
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

        // Multi-document YAML: FIRST document has external: true, second does NOT
        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - ext_vol:/var/lib/data\nvolumes:\n  ext_vol:\n    external: true\n    name: my_external_volume\n---\nservices:\n  api:\n    image: my-api\nvolumes:\n  ext_vol:\n    # second document - no external, no name\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        $project = $plan['projects'][0];
        // Should have error because volume is external (preserved from first document)
        expect($project['error'])->not->toBeNull();
        expect($project['error'])->toContain('external');
    });

    it('merges multi-document declarations preserving explicit name from FIRST document when second lacks it', function (): void {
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

        // Multi-document YAML: FIRST document has explicit name, second does NOT
        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n    volumes:\n      - ext_vol:/var/lib/data\nvolumes:\n  ext_vol:\n    name: my_named_volume\n---\nservices:\n  api:\n    image: my-api\nvolumes:\n  ext_vol:\n    # second document - no name\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        $project = $plan['projects'][0];
        // Should resolve volume key via name match from first document
        expect($project['volumes'])->toHaveCount(1);
        expect($project['volumes'][0]['key'])->toBe('ext_vol');
    });
});

describe('DeploymentPlanner::build - unlabelled compose entries resolve data', function (): void {
    it('manifest entry with project unknown and working_dir /srv/app resolves null-compose_project Application with matching working_dir label and storage item plus matching db_dumps row', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'unknown',
                        'working_dir' => '/srv/app',
                        'files' => ['/srv/app/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'unknown',
                        'service' => 'db',
                        'container_name' => 'app-db-1',
                        'dump_path' => '/var/tmp/stratum/1/1/dumps/app-db.sql',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Application with null compose_project but matching working_dir label
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => null,
            'container_name' => 'app-db-1',
            'image' => 'postgres:16-alpine',
            'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project.working_dir' => '/srv/app',
                ],
            ],
        ]);

        // Storage item for the database volume
        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'docker_volume_name' => 'unknown_db_data',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/srv/app/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: unknown_db_data\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(1);
        $project = $plan['projects'][0];

        // Project should have the derived name (not 'unknown')
        expect($project['project'])->not->toBe('unknown');
        expect($project['project'])->toBe('app-1'); // basename of working_dir + index

        // Services should include the db service
        expect($project['services'])->toHaveCount(1);
        expect($project['services'][0]['name'])->toBe('db');
        expect($project['services'][0]['engine'])->toBe('postgres');

        // Volume should be included
        expect($project['volumes'])->toHaveCount(1);
        expect($project['volumes'][0]['key'])->toBe('db_data');

        // Database should be resolved with credentials
        expect($project['databases'])->toHaveCount(1);
        $db = $project['databases'][0];
        expect($db['service'])->toBe('db');
        expect($db['engine'])->toBe('postgres');
        expect($db['database'])->toBe('mydb');
        expect($db['user'])->toBe('myuser');
        expect($db['password'])->toBe('secretpass');
        expect($db['dump_source'])->toContain('app-db.sql');

        // No error
        expect($project['error'])->toBeNull();
    });

    it('project explicitly labelled unknown with Application carrying compose_project unknown keeps service and database association', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => 'unknown',
                        'working_dir' => '/opt/unknown-app',
                        'files' => ['/opt/unknown-app/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [
                    [
                        'compose_project' => 'unknown',
                        'service' => 'db',
                        'container_name' => 'unknown-db-1',
                        'dump_path' => '/var/tmp/stratum/1/1/dumps/unknown-db.sql',
                        'status' => 'ok',
                    ],
                ],
            ],
        ]);

        // Application with compose_project explicitly set to 'unknown'
        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'unknown',
            'container_name' => 'unknown-db-1',
            'image' => 'postgres:16-alpine',
            'runtime_env' => ['POSTGRES_USER=unknownuser', 'POSTGRES_DB=unknowndb', 'POSTGRES_PASSWORD=unknownpass'],
            'metadata' => [
                'labels' => [
                    'com.docker.compose.service' => 'db',
                    'com.docker.compose.project.working_dir' => '/opt/unknown-app',
                ],
            ],
        ]);

        StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'application_id' => $app->id,
            'docker_volume_name' => 'unknown_db_data',
            'mount_path' => '/var/lib/postgresql/data',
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
            '/var/tmp/stratum/restores/1/1/1/opt/unknown-app/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: unknown_db_data\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(1);
        $project = $plan['projects'][0];

        // Project should keep 'unknown' as the project name since it's explicit
        expect($project['project'])->toBe('unknown');

        // Services should include the db service
        expect($project['services'])->toHaveCount(1);
        expect($project['services'][0]['name'])->toBe('db');
        expect($project['services'][0]['engine'])->toBe('postgres');

        // Volume should be included
        expect($project['volumes'])->toHaveCount(1);
        expect($project['volumes'][0]['key'])->toBe('db_data');

        // Database should be resolved with credentials
        expect($project['databases'])->toHaveCount(1);
        $db = $project['databases'][0];
        expect($db['service'])->toBe('db');
        expect($db['engine'])->toBe('postgres');
        expect($db['database'])->toBe('unknowndb');
        expect($db['user'])->toBe('unknownuser');
        expect($db['password'])->toBe('unknownpass');
        expect($db['dump_source'])->toContain('unknown-db.sql');

        // No error
        expect($project['error'])->toBeNull();
    });

    it('unlabelled entry whose Applications cannot be resolved gets non-null error and does not silently produce empty services/binds/volumes/databases', function (): void {
        $this->backup->update([
            'manifest' => [
                'compose_files' => [
                    [
                        'project' => null,
                        'working_dir' => '/opt/unresolvable',
                        'files' => ['/opt/unresolvable/docker-compose.yml'],
                        'status' => 'ok',
                    ],
                ],
                'db_dumps' => [],
            ],
        ]);

        // No Applications created with matching null compose_project and working_dir label

        $restore = Restore::factory()->create([
            'server_id' => $this->server->id,
            'backup_id' => $this->backup->id,
            'target_server_id' => $this->targetServer->id,
            'target_path' => '/var/tmp/stratum/restores/1/1/1',
            'status' => RestoreStatus::COMPLETED,
        ]);

        $composeYaml = [
            '/var/tmp/stratum/restores/1/1/1/opt/unresolvable/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n",
        ];

        $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
        $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

        expect($plan['projects'])->toHaveCount(1);
        $project = $plan['projects'][0];

        // Should have an error
        expect($project['error'])->not->toBeNull();
        expect($project['error'])->toContain('could not resolve applications');

        // Should NOT silently produce empty services/binds/volumes/databases - the error indicates this
        // The plan should still have the structure but with error set
        expect($project['services'])->toBe([]);
        expect($project['binds'])->toBe([]);
        expect($project['volumes'])->toBe([]);
        expect($project['databases'])->toBe([]);
    });

    describe('DeploymentPlanner::build - excluded mount source paths', function (): void {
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
            $this->stackProjectPlanBuilder = new StackProjectPlanBuilder($this->composeInputResolver);
        });

        it('filled BIND with excluded source path has source=destination=provided path and move=true', function (): void {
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

            $bindStorage = StorageItem::factory()->create([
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

            // Provide excluded source path for this storage item
            $excludedSourcePaths = [
                $bindStorage->id => '/mnt/external/data/web-content',
            ];

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml, $excludedSourcePaths);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Bind should have source=destination=provided path and move=true
            expect($project['binds'])->toHaveCount(1);
            $bind = $project['binds'][0];
            expect($bind['host_path'])->toBe('/data/web-content');
            expect($bind['source'])->toBe('/mnt/external/data/web-content');
            expect($bind['destination'])->toBe('/mnt/external/data/web-content');
            expect($bind['move'])->toBeTrue();
        });

        it('filled VOLUME with excluded source path has source=destination=provided path with resolved key', function (): void {
            $this->backup->update([
                'manifest' => [
                    'compose_files' => [
                        [
                            'project' => null,
                            'working_dir' => '/opt/web',
                            'files' => ['/opt/web/docker-compose.yml'],
                            'status' => 'ok',
                        ],
                    ],
                    'db_dumps' => [
                        [
                            'compose_project' => 'unknown',
                            'service' => 'db',
                            'container_name' => 'web-app-db-1',
                            'dump_path' => '/var/tmp/stratum/1/1/dumps/web-app-db.sql',
                            'status' => 'ok',
                        ],
                    ],
                ],
            ]);

            $dbApp = new Application([
                'server_id' => $this->server->id,
                'compose_project' => null,
                'compose_working_dir' => '/opt/web',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:16-alpine',
                'runtime_env' => ['POSTGRES_USER=myuser', 'POSTGRES_DB=mydb', 'POSTGRES_PASSWORD=secretpass'],
                'slug' => 'db',
                'name' => 'DB',
                'metadata' => ['labels' => ['com.docker.compose.service' => 'db', 'com.docker.compose.project.working_dir' => '/opt/web']],
            ]);
            $dbApp->save();

            $volumeStorage = StorageItem::factory()->create([
                'server_id' => $this->server->id,
                'application_id' => $dbApp->id,
                'docker_volume_name' => 'web-1_db_data',
                'mount_path' => '/var/lib/postgresql/data',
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
                '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  web:\n    image: nginx:latest\n  db:\n    image: postgres:16-alpine\n    volumes:\n      - db_data:/var/lib/postgresql/data\nvolumes:\n  db_data:\n    name: web-1_db_data\n",
            ];

            // Provide excluded source path for this storage item
            $excludedSourcePaths = [
                $volumeStorage->id => '/mnt/external/volumes/db_data',
            ];

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml, $excludedSourcePaths);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Volume should have source=destination=provided path with resolved key
            expect($project['volumes'])->toHaveCount(1);
            $volume = $project['volumes'][0];
            expect($volume['key'])->toBe('db_data');
            expect($volume['source'])->toBe('/mnt/external/volumes/db_data');
            expect($volume['destination'])->toBe('/mnt/external/volumes/db_data');
        });

        it('included-only project with empty excludedSourcePaths map is unchanged', function (): void {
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

            $bindStorage = StorageItem::factory()->create([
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

            // Empty excludedSourcePaths map
            $excludedSourcePaths = [];

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml, $excludedSourcePaths);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Bind should have the normal source/destination (not overridden)
            expect($project['binds'])->toHaveCount(1);
            $bind = $project['binds'][0];
            expect($bind['host_path'])->toBe('/data/web-content');
            expect($bind['source'])->toBe('/var/tmp/stratum/restores/1/1/1/data/web-content');
            expect($bind['destination'])->toBe('/mnt/deploy/stratum-'.$this->targetServer->id.'-'.$restore->id.'-web-app/data/data/web-content');
            expect($bind['move'])->toBeTrue();
        });
    });

    describe('DeploymentPlanner::build - backup image references', function (): void {
        it('a backup manifest digest makes the project service image the digest while the engine stays derived from the Application image', function (): void {
            // Add images to backup manifest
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
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'web-app-web-1',
                            'compose_project' => 'web-app',
                            'compose_working_dir' => '/opt/web',
                            'compose_service' => 'web',
                            'image' => 'nginx:latest',
                            'image_digest' => 'nginx@sha256:abc123def456',
                        ],
                    ],
                ],
            ]);

            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-web-1',
                'image' => 'nginx:1.24-alpine', // Different from manifest image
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

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Service image should be the digest from manifest
            expect($project['services'])->toHaveCount(1);
            $service = $project['services'][0];
            expect($service['name'])->toBe('web');
            expect($service['image'])->toBe('nginx@sha256:abc123def456');

            // Engine should be derived from Application image (nginx), not from digest
            expect($service['engine'])->toBeNull(); // nginx is not a database engine
        });

        it('no manifest entry keeps the Application image', function (): void {
            // Backup manifest WITHOUT images entry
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
                    // No 'images' key
                ],
            ]);

            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-web-1',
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

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Service image should be the Application image
            expect($project['services'])->toHaveCount(1);
            $service = $project['services'][0];
            expect($service['name'])->toBe('web');
            expect($service['image'])->toBe('nginx:1.24-alpine');

            // Engine should be derived from Application image
            expect($service['engine'])->toBeNull();
        });

        it('database service uses digest for image but engine from Application image', function (): void {
            // Add images to backup manifest with postgres digest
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
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'web-app-db-1',
                            'compose_project' => 'web-app',
                            'compose_working_dir' => '/opt/web',
                            'compose_service' => 'db',
                            'image' => 'postgres:16-alpine',
                            'image_digest' => 'postgres@sha256:dbdigest789',
                        ],
                    ],
                ],
            ]);

            $dbApp = Application::factory()->create([
                'server_id' => $this->server->id,
                'compose_project' => 'web-app',
                'container_name' => 'web-app-db-1',
                'image' => 'postgres:15-alpine', // Different major version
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
                '/var/tmp/stratum/restores/1/1/1/opt/web/docker-compose.yml' => "services:\n  db:\n    image: postgres:16-alpine\n",
            ];

            $planner = new DeploymentPlanner($this->stackProjectPlanBuilder, $this->composeInputResolver);
            $plan = $planner->build($restore, '/mnt/deploy', $composeYaml);

            expect($plan['projects'])->toHaveCount(1);
            $project = $plan['projects'][0];

            // Service image should be the digest from manifest
            expect($project['services'])->toHaveCount(1);
            $service = $project['services'][0];
            expect($service['name'])->toBe('db');
            expect($service['image'])->toBe('postgres@sha256:dbdigest789');

            // Engine should be derived from Application image (postgres), not from digest
            expect($service['engine'])->toBe('postgres');
        });
    });
});
