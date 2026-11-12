<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Deploy\DeploySourceRequirement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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

it('returns false for a REGENERATABLE item', function (): void {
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

    $classification = Classification::factory()->create([
        'storage_item_id' => $storage->id,
        'data_nature' => DataNature::REGENERATABLE,
    ]);

    $item = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'classification_id' => $classification->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns false for a DERIVED item', function (): void {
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

    $classification = Classification::factory()->derived()->create([
        'storage_item_id' => $storage->id,
    ]);

    $item = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'classification_id' => $classification->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns true for a PERSISTENT item', function (): void {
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

    $classification = Classification::factory()->persistent()->create([
        'storage_item_id' => $storage->id,
    ]);

    $item = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'classification_id' => $classification->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns true for a null classification', function (): void {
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

    $item = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'classification_id' => null,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns true for a missing classification row', function (): void {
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

    $classification = Classification::factory()->create(['storage_item_id' => $storage->id]);

    $item = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $storage->id,
        'classification_id' => $classification->id,
        'policy' => Policy::SKIP,
        'included' => false,
    ]);

    DB::statement('ALTER TABLE backup_plan_items DISABLE TRIGGER ALL');
    $item->update(['classification_id' => 999999]);
    DB::statement('ALTER TABLE backup_plan_items ENABLE TRIGGER ALL');
    $item = $item->fresh();

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});
