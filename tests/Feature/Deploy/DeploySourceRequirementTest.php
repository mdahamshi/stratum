<?php

use App\Enums\MountType;
use App\Enums\Policy;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Deploy\DeploySourceRequirement;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Source Server']);
});

it('includes a SKIP bind item whose compose project has a verified manifest entry', function (): void {
    $plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    $storage = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'mount_path' => '/var/www/html',
        'host_path' => '/opt/web/data',
        'mount_type' => MountType::BIND,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    $manifest = [
        [
            'project' => 'web-app',
            'working_dir' => '/opt/web',
            'files' => ['/opt/web/docker-compose.yml'],
            'status' => 'verified',
        ],
    ];

    $result = (new DeploySourceRequirement)->get($plan, $manifest);

    expect($result)->toHaveCount(1);
});

it('excludes a SKIP bind item whose compose project has a failed manifest entry', function (): void {
    $plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    $storage = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'mount_path' => '/var/www/html',
        'host_path' => '/opt/web/data',
        'mount_type' => MountType::BIND,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    $manifest = [
        [
            'project' => 'web-app',
            'working_dir' => '/opt/web',
            'files' => ['/opt/web/docker-compose.yml'],
            'status' => 'failed',
        ],
    ];

    $result = (new DeploySourceRequirement)->get($plan, $manifest);

    expect($result)->toHaveCount(0);
});

it('counts a manifest entry with no status key as staged', function (): void {
    $plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);

    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'compose_project' => 'web-app',
        'image' => 'nginx:latest',
    ]);

    $storage = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $app->id,
        'mount_path' => '/var/www/html',
        'host_path' => '/opt/web/data',
        'mount_type' => MountType::BIND,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    $manifest = [
        [
            'project' => 'web-app',
            'working_dir' => '/opt/web',
            'files' => ['/opt/web/docker-compose.yml'],
        ],
    ];

    $result = (new DeploySourceRequirement)->get($plan, $manifest);

    expect($result)->toHaveCount(1);
});
