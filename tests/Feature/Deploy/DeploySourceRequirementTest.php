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

/**
 * Build a plan item whose classification has the given data nature.
 *
 * Collapses the repeated plan + app + storage + classification + item
 * fixture into one helper. A null nature produces an item with a null
 * classification_id.
 */
function classifiedItem(?DataNature $nature = null, array $overrides = []): BackupPlanItem
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Source Server']);

    $plan = BackupPlan::factory()->create(array_merge(
        ['server_id' => $server->id],
        $overrides['plan'] ?? [],
    ));

    $app = Application::factory()->create(array_merge(
        [
            'server_id' => $server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ],
        $overrides['app'] ?? [],
    ));

    $storage = StorageItem::factory()->create(array_merge(
        [
            'server_id' => $server->id,
            'application_id' => $app->id,
            'mount_path' => '/var/www/html',
            'host_path' => '/opt/web/data',
            'mount_type' => MountType::BIND,
        ],
        $overrides['storage'] ?? [],
    ));

    $classificationId = null;
    if ($nature !== null) {
        $factory = match ($nature) {
            DataNature::PERSISTENT => Classification::factory()->persistent(),
            DataNature::DERIVED => Classification::factory()->derived(),
            DataNature::UNRESOLVED => Classification::factory()->unresolved(),
            default => Classification::factory(),
        };
        $classification = $factory->create(array_merge(
            ['storage_item_id' => $storage->id, 'data_nature' => $nature],
            $overrides['classification'] ?? [],
        ));
        $classificationId = $classification->id;
    }

    return BackupPlanItem::factory()->create(array_merge(
        [
            'plan_id' => $plan->id,
            'storage_item_id' => $storage->id,
            'classification_id' => $classificationId,
            'policy' => Policy::SKIP,
            'included' => false,
        ],
        $overrides['item'] ?? [],
    ));
}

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
    $item = classifiedItem(DataNature::REGENERATABLE);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns false for a DERIVED item', function (): void {
    $item = classifiedItem(DataNature::DERIVED);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns true for a PERSISTENT item', function (): void {
    $item = classifiedItem(DataNature::PERSISTENT);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns true for a NOT_BACKABLE item', function (): void {
    $item = classifiedItem(DataNature::NOT_BACKABLE);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns true for an UNRESOLVED item', function (): void {
    $item = classifiedItem(DataNature::UNRESOLVED);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns true for a null classification', function (): void {
    $item = classifiedItem(null);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('a classification deleted after the item was created still requires a user deploy source', function (): void {
    $item = classifiedItem(DataNature::PERSISTENT);

    $classificationId = $item->classification_id;
    Classification::destroy($classificationId);

    $item = $item->fresh();

    expect($item->classification_id)->toBeNull();

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns false for a stale PERSISTENT item (stale items need no user deploy source)', function (): void {
    $item = classifiedItem(DataNature::PERSISTENT, [
        'storage' => ['is_stale' => true],
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns true for a non-stale PERSISTENT item (non-stale behavior unchanged)', function (): void {
    $item = classifiedItem(DataNature::PERSISTENT, [
        'storage' => ['is_stale' => false],
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeTrue();
});

it('returns false for a stale REGENERATABLE item (stale items stay auto-resolved)', function (): void {
    $item = classifiedItem(DataNature::REGENERATABLE, [
        'storage' => ['is_stale' => true],
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});

it('returns false for a stale item with no classification (staleness wins before the null-as-persistent branch)', function (): void {
    $item = classifiedItem(null, [
        'storage' => ['is_stale' => true],
    ]);

    expect((new DeploySourceRequirement)->requiresUserDeploySource($item))->toBeFalse();
});
it('does not grow query count with item count (N+1 discriminator)', function (): void {
    $makePlan = function (int $n): BackupPlan {
        $plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);

        $app = Application::factory()->create([
            'server_id' => $this->server->id,
            'compose_project' => 'web-app',
            'image' => 'nginx:latest',
        ]);

        for ($i = 0; $i < $n; $i++) {
            $storage = StorageItem::factory()->create([
                'server_id' => $this->server->id,
                'application_id' => $app->id,
                'mount_path' => '/var/www/html'.$i,
                'host_path' => '/opt/web/data'.$i,
                'mount_type' => MountType::BIND,
            ]);

            $classification = Classification::factory()->persistent()->create([
                'storage_item_id' => $storage->id,
            ]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $storage->id,
                'classification_id' => $classification->id,
                'policy' => Policy::SKIP,
                'included' => false,
            ]);
        }

        return $plan;
    };

    $manifest = [
        [
            'project' => 'web-app',
            'working_dir' => '/opt/web',
            'files' => ['/opt/web/docker-compose.yml'],
            'status' => 'verified',
        ],
    ];

    $countQueries = function (int $n) use ($makePlan, $manifest): int {
        $plan = $makePlan($n);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $items = (new DeploySourceRequirement)->get($plan, $manifest);
        foreach ($items as $item) {
            (new DeploySourceRequirement)->requiresUserDeploySource($item);
        }

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return count($queries);
    };

    $three = $countQueries(3);
    $six = $countQueries(6);

    expect($six)->toBe($three);
});
