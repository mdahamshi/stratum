<?php

use App\Contracts\ServerExecutor;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\ComposeBundleBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('describe() groups two projects from manifest.compose_files, removes basename .env from files and sets has_env', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env', '/opt/app/docker-compose.override.yml'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $resticRepository = app(ResticRepository::class);
    $wrapper = Mockery::mock(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $wrapper);

    $result = $builder->describe($backup);

    expect($result)->toBe([
        [
            'project' => 'app',
            'working_dir' => '/opt/app',
            'files' => ['docker-compose.yml', 'docker-compose.override.yml'],
            'has_env' => true,
        ],
        [
            'project' => 'db',
            'working_dir' => '/opt/db',
            'files' => ['docker-compose.yml'],
            'has_env' => false,
        ],
    ]);
});

it('build() returns the .env contents in env and never inside any files[].yaml', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n";
    $envContent = "FOO=bar\nBAZ=qux\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            '.env' => $envContent,
            'docker-compose.yml' => $composeYaml,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    expect($result[0]['env'])->toBe($envContent)
        ->and($result[0]['files'])->toHaveCount(1)
        ->and($result[0]['files'][0]['name'])->toBe('docker-compose.yml')
        ->and($result[0]['files'][0]['yaml'])->not->toContain('FOO=bar')
        ->and($result[0]['files'][0]['yaml'])->not->toContain('BAZ=qux');
});

it('build() rewrites a /data/app bind source to <target_path>/data/app for both short and long compose volume syntax', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/docker-compose.long.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeShort = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n";
    $composeLong = "services:\n  web:\n    image: nginx\n    volumes:\n      - type: bind\n        source: /data/app\n        target: /var/www\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeShort,
            'docker-compose.long.yml' => $composeLong,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    expect($result[0]['files'][0]['yaml'])->toContain('/var/tmp/restore/1/data/app:/var/www')
        ->and($result[0]['files'][1]['yaml'])->toContain('source: /var/tmp/restore/1/data/app');
});

it('build() dumps through the target server when target_server_id is set and through the source server when it is null', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $targetServer = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_server_id' => $targetServer->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $builder->build($restore);

    expect($servers[0] ?? null)->toBe($targetServer->id);

    // Case 2: target_server_id is null, dumps through source server
    $restore2 = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_server_id' => null,
        'target_path' => '/var/tmp/restore/2',
    ]);

    $executed2 = [];
    $servers2 = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed2, $servers2, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository2 = app(ResticRepository::class);
    $resticWrapper2 = app(ResticWrapper::class);
    $builder2 = new ComposeBundleBuilder($resticRepository2, $resticWrapper2);

    $builder2->build($restore2);

    expect($servers2[0] ?? null)->toBe($server->id);
});

it('describe() and build() return [] for an absent or empty compose_files manifest', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [],
    ]);

    $resticRepository = app(ResticRepository::class);
    $wrapper = Mockery::mock(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $wrapper);

    expect($builder->describe($backup))->toBe([]);

    // build case
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, []));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository2 = app(ResticRepository::class);
    $resticWrapper2 = app(ResticWrapper::class);
    $builder2 = new ComposeBundleBuilder($resticRepository2, $resticWrapper2);

    expect($builder2->build($restore))->toBe([]);

    // empty array
    $backup->update(['manifest' => ['compose_files' => []]]);
    expect($builder->describe($backup))->toBe([]);
});

it('build() throws InvalidArgumentException when target_path is null or empty string', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => ['compose_files' => []],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => null,
    ]);

    $resticRepository = app(ResticRepository::class);
    $wrapper = Mockery::mock(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $wrapper);

    expect(fn () => $builder->build($restore))->toThrow(InvalidArgumentException::class, 'restore has no target path');

    $restore->update(['target_path' => '']);
    expect(fn () => $builder->build($restore))->toThrow(InvalidArgumentException::class, 'restore has no target path');
});

it('collapses legacy duplicate manifest entries', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'myproject',
                    'working_dir' => '/home/user/myproject',
                    'files' => ['/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml', '/var/tmp/stratum/1/1/compose/myproject/.env'],
                    'status' => 'verified',
                ],
                [
                    'project' => 'myproject',
                    'working_dir' => '/home/user/myproject',
                    'files' => ['/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml', '/var/tmp/stratum/1/1/compose/myproject/.env'],
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $resticRepository = app(ResticRepository::class);
    $wrapper = Mockery::mock(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $wrapper);

    $described = $builder->describe($backup);
    expect($described)->toHaveCount(1)
        ->and($described[0]['files'])->toBe(['docker-compose.yml'])
        ->and($described[0]['has_env'])->toBeTrue();

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository2 = app(ResticRepository::class);
    $resticWrapper2 = app(ResticWrapper::class);
    $builder2 = new ComposeBundleBuilder($resticRepository2, $resticWrapper2);

    $result = $builder2->build($restore);
    expect($result)->toHaveCount(1);

    $dumpCommands = collect($executed)->filter(fn ($c) => str_contains($c, '/var/tmp/stratum/1/1/compose/myproject/docker-compose.yml'))->values()->all();
    expect($dumpCommands)->toHaveCount(1);
});

it('build() builds both projects when the second project file contains a custom tag', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeApp = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n";
    $composeDb = "services:\n  db:\n    image: postgres\n    ports: !reset []\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            '/opt/app/docker-compose.yml' => $composeApp,
            '/opt/db/docker-compose.yml' => $composeDb,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    expect($result)->toHaveCount(2)
        ->and($result[0]['project'])->toBe('app')
        ->and($result[0]['files'][0]['yaml'])->toContain('/var/tmp/restore/1/data/app:/var/www')
        ->and($result[1]['project'])->toBe('db')
        ->and($result[1]['files'][0]['yaml'])->toContain('!reset');
});

it('build() preserves a pinned digest in the service image', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    // Compose file with a pinned digest in the service image
    $composeYaml = "services:\n  web:\n    image: nginx@sha256:abcdef1234567890abcdef1234567890abcdef12\n    volumes:\n      - /data/app:/var/www\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            '/opt/app/docker-compose.yml' => $composeYaml,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    // The pinned digest should remain unchanged in the built bundle (YAML dumper quotes the value)
    expect($result[0]['files'][0]['yaml'])->toContain("image: 'nginx@sha256:abcdef1234567890abcdef1234567890abcdef12'")
        ->and($result[0]['files'][0]['yaml'])->toContain('/var/tmp/restore/1/data/app:/var/www');
});

it('build() resolves env_file against staged basenames', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/docker-compose.yml\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    expect($result[0]['files'][0]['yaml'])->toContain('./docker-compose.yml');
    expect($result[0]['files'][0]['yaml'])->not->toContain('/opt/app/docker-compose.yml');
});

it('build() entry warnings contain the unmatched-env_file message for an unmatched absolute env_file', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/unmatched.env\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    expect($result[0]['warnings'])->toContain('env_file /opt/app/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file');
});

it('build() entry warnings contain no unmatched-env_file message for matched or relative entries', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - ./.env.local\n      - /opt/app/docker-compose.yml\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $result = $builder->build($restore);

    $warningText = implode("\n", $result[0]['warnings']);
    expect($warningText)->not->toContain('was not staged into the bundle');
});

it('persistWarnings() writes the per-project warning projection when compose dir is restored, null when none', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => null,
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/unmatched.env\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository = app(ResticRepository::class);
    $resticWrapper = app(ResticWrapper::class);
    $builder = new ComposeBundleBuilder($resticRepository, $resticWrapper);

    $builder->persistWarnings($restore);
    $restore->refresh();

    expect($restore->compose_warnings)->toBe([
        ['project' => 'app', 'warnings' => ['env_file /opt/app/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file']],
    ]);

    // No-warnings case leaves null
    $backup2 = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);
    $restore2 = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup2->id,
        'target_path' => '/var/tmp/restore/2',
        'restore_persistent' => true,
        'include_paths' => null,
    ]);

    $composeYaml2 = "services:\n  web:\n    image: nginx\n";
    $executed2 = [];
    $servers2 = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed2, $servers2, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml2,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $resticRepository2 = app(ResticRepository::class);
    $resticWrapper2 = app(ResticWrapper::class);
    $builder2 = new ComposeBundleBuilder($resticRepository2, $resticWrapper2);

    $builder2->persistWarnings($restore2);
    $restore2->refresh();
    expect($restore2->compose_warnings)->toBeNull();

    // Predicate fails leaves null without building
    $restore3 = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/3',
        'restore_persistent' => false,
        'include_paths' => ['/other/path'],
    ]);
    $builder->persistWarnings($restore3);
    $restore3->refresh();
    expect($restore3->compose_warnings)->toBeNull();
});

it('a path-selected restore covering one project\'s compose file paths lists exactly that project\'s compose artifacts', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
    ]);

    $builder = app(ComposeBundleBuilder::class);

    expect($builder->coveredComposeEntries($restore))->toBe([
        [
            'project' => 'app',
            'working_dir' => '/opt/app',
            'files' => ['docker-compose.yml'],
            'has_env' => true,
        ],
    ]);
});

it('a path-selected restore selecting the whole compose staging dir covers every non-failed entry', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => [app(ComposeBundleBuilder::class)->composeStagingDir($backup)],
    ]);

    $builder = app(ComposeBundleBuilder::class);

    expect($builder->coveredComposeEntries($restore))->toBe([
        [
            'project' => 'app',
            'working_dir' => '/opt/app',
            'files' => ['docker-compose.yml'],
            'has_env' => false,
        ],
        [
            'project' => 'db',
            'working_dir' => '/opt/db',
            'files' => ['docker-compose.yml'],
            'has_env' => false,
        ],
    ]);
});

it('a path-selected restore covering no compose file paths lists no compose artifacts', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => ['/other/path'],
    ]);

    $builder = app(ComposeBundleBuilder::class);

    expect($builder->coveredComposeEntries($restore))->toBe([]);
});

it('a component-mode restore still lists every project\'s compose artifacts and a non-persistent one lists none', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml'],
                ],
            ],
        ],
    ]);

    $persistent = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => null,
    ]);
    $nonPersistent = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/2',
        'restore_persistent' => false,
        'include_paths' => null,
    ]);

    $builder = app(ComposeBundleBuilder::class);
    $expected = $builder->describe($backup);

    expect($builder->coveredComposeEntries($persistent))->toBe($expected)
        ->and($builder->coveredComposeEntries($nonPersistent))->toBe([]);
});

it('persistWarnings persists warnings only for the covered project on a path-selected restore', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'host_path' => '/data/app',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
                ],
                [
                    'project' => 'db',
                    'working_dir' => '/opt/db',
                    'files' => ['/opt/db/docker-compose.yml', '/opt/db/.env'],
                ],
            ],
        ],
    ]);

    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => ['/opt/app/docker-compose.yml', '/opt/app/.env'],
    ]);

    $composeYaml = "services:\n  web:\n    image: nginx\n    env_file: /opt/app/unmatched.env\n";
    $envContent = "FOO=bar\n";

    $executed = [];
    $servers = [];
    app()->instance(ServerExecutor::class, cannedDumpExecutor($executed, $servers, [
        'dump_logs_by_path' => [
            'docker-compose.yml' => $composeYaml,
            '.env' => $envContent,
        ],
    ]));
    app()->instance(ResticRepository::class, new ResticRepository);

    $builder = app(ComposeBundleBuilder::class);
    $builder->persistWarnings($restore);
    $restore->refresh();

    expect($restore->compose_warnings)->toBe([
        ['project' => 'app', 'warnings' => ['env_file /opt/app/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file']],
    ]);

    $dumpedPaths = collect($executed)
        ->filter(fn (string $command): bool => str_contains($command, ' dump '))
        ->implode("\n");
    expect($dumpedPaths)->toContain('/opt/app/docker-compose.yml')
        ->and($dumpedPaths)->not->toContain('/opt/db/');
});

it('coveredComposeEntries() is available on the builder and returns a non-empty list for a null-include_paths persistent restore', function (): void {
    // Whole-directory coverage predicate replaced by per-project coverage via coveredComposeEntries().
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'manifest' => [
            'compose_files' => [
                [
                    'project' => 'app',
                    'working_dir' => '/opt/app',
                    'files' => ['/opt/app/docker-compose.yml'],
                ],
            ],
        ],
    ]);
    $restore = Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'target_path' => '/var/tmp/restore/1',
        'restore_persistent' => true,
        'include_paths' => null,
    ]);

    $builder = app(ComposeBundleBuilder::class);

    expect($builder->coveredComposeEntries($restore))->not->toBeEmpty();
});
