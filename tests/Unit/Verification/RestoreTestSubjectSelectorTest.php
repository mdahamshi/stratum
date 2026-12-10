<?php

use App\Enums\RestoreTestSubjectKind;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Services\Verification\RestoreTestSubject;
use App\Services\Verification\RestoreTestSubjectSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
});

function ownedFixture(Server $server): Application
{
    return Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'img-owned',
        'container_name' => 'stratum-restore-test-fallback',
        'compose_project' => null,
    ]);
}

function normalFixture(Server $server): Application
{
    return Application::factory()->create([
        'server_id' => $server->id,
        'image' => 'img-normal',
        'container_name' => 'normal-app',
        'compose_project' => null,
    ]);
}
it('returns every PERSISTENT application in largest-item order', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA = StorageItem::factory()->forApplication($appA, 'a_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appB->id, $appA->id]);
});

it('deduplicates an application with multiple PERSISTENT items', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img']);

    $item1 = StorageItem::factory()->forApplication($app, 'data1', '/data1')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $item2 = StorageItem::factory()->forApplication($app, 'data2', '/data2')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item1->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item2->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->id)->toBe($app->id);
});

it('excludes non-PERSISTENT items', function (): void {
    $persistentApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-p']);
    $derivedApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-d']);

    $persistentItem = StorageItem::factory()->forApplication($persistentApp, 'pdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $derivedItem = StorageItem::factory()->forApplication($derivedApp, 'ddata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $persistentItem->id]);
    Classification::factory()->derived()->create(['storage_item_id' => $derivedItem->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$persistentApp->id]);
});

it('falls back to the first application with an image when no PERSISTENT application exists', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img']);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->id)->toBe($app->id);
});

it('ranks an application by its largest PERSISTENT item when it owns several', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA1 = StorageItem::factory()->forApplication($appA, 'a_small', '/a_small')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);
    $itemA2 = StorageItem::factory()->forApplication($appA, 'a_large', '/a_large')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_mid', '/b_mid')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA1->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemA2->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appA->id, $appB->id]);
});

it('counts a null size_bytes as 0 when ranking', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA = StorageItem::factory()->forApplication($appA, 'a_null', '/a_null')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => null]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_small', '/b_small')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appB->id, $appA->id]);
});

it('groups two applications in one compose project into one Stack unit', function (): void {
    config(['application_naming.words' => ['pickle']]);
    // Set up applications with metadata that produces a predictable computed label
    $appA = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'myapp-web:latest',
        'slug' => 'myapp',
        'container_name' => 'myapp-web',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => 'myapp',
                'com.docker.compose.project.working_dir' => '/opt/myapp',
                'com.docker.compose.service' => 'web',
                'org.opencontainers.image.title' => 'My App',
            ],
        ],
    ]);

    $appB = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'postgres:16',
        'slug' => 'postgres',
        'container_name' => 'myapp-db',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => 'myapp',
                'com.docker.compose.project.working_dir' => '/opt/myapp',
                'com.docker.compose.service' => 'db',
                'org.opencontainers.image.title' => 'PostgreSQL',
            ],
        ],
    ]);

    $itemA = StorageItem::factory()->forApplication($appA, 'a_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit)->toBeInstanceOf(RestoreTestSubject::class);
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Stack);
    expect($unit->key)->toBe(ComposeStack::keyFor('myapp', '/opt/myapp'));
    // displayName should be the computed label from the full server application set
    $expectedLabel = ApplicationNaming::projectLabels($this->server->getKey(), ApplicationNaming::factsFor($this->server->applications))['myapp'];
    expect($unit->displayName)->toBe($expectedLabel);
    expect($unit->applications->pluck('id')->all())->toBe([$appA->id, $appB->id]);
    expect($unit->size)->toBe(200);
});

it('creates a standalone Application unit for an application without compose project', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img', 'compose_project' => null, 'name' => 'Standalone', 'name_override' => null]);

    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Application);
    expect($unit->key)->toBe('app-'.$app->id);
    expect($unit->displayName)->toBe($app->displayName());
    expect($unit->applications->pluck('id')->all())->toBe([$app->id]);
    expect($unit->size)->toBe(50);
});

it('returns both a Stack unit and an Application unit for a mixed server', function (): void {
    $stackApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-s', 'compose_project' => 'stackproj', 'compose_working_dir' => '/opt/stack']);
    $standaloneApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a', 'compose_project' => null]);

    $stackItem = StorageItem::factory()->forApplication($stackApp, 'sdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $standaloneItem = StorageItem::factory()->forApplication($standaloneApp, 'adata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $stackItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $standaloneItem->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(2);
    expect($result->pluck('kind')->map(fn ($k) => $k->value)->all())->toContain('stack', 'application');
});

it('orders units by largest PERSISTENT item size descending', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a', 'compose_project' => 'projA', 'compose_working_dir' => '/opt/a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b', 'compose_project' => null]);

    $itemA = StorageItem::factory()->forApplication($appA, 'adata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $itemB = StorageItem::factory()->forApplication($appB, 'bdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result->pluck('size')->all())->toBe([200, 100]);
});

it('skips applications with a non-null backup_excluded_at', function (): void {
    $excludedApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-e', 'compose_project' => null, 'backup_excluded_at' => now()]);
    $includedApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-i', 'compose_project' => null]);

    $excludedItem = StorageItem::factory()->forApplication($excludedApp, 'edata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 300]);
    $includedItem = StorageItem::factory()->forApplication($includedApp, 'idata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $excludedItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $includedItem->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->applications->pluck('id')->all())->toBe([$includedApp->id]);
});

it('skips stacks whose ComposeStack.excluded_at is non-null', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img', 'compose_project' => 'exproj', 'compose_working_dir' => '/opt/ex']);

    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'exproj',
        'compose_working_dir' => '/opt/ex',
        'excluded_at' => now(),
    ]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(0);
});

it('skips an excluded standalone application in the fallback and returns the next eligible image-bearing application', function (): void {
    $excluded = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-excluded', 'compose_project' => null, 'backup_excluded_at' => now()]);
    $eligible = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-eligible', 'compose_project' => null]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->kind)->toBe(RestoreTestSubjectKind::Application);
    expect($result->first()->applications->pluck('id')->all())->toBe([$eligible->id]);
});

it('uses ComposeStack name_override for stack display name when non-empty', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img', 'compose_project' => 'proj', 'compose_working_dir' => '/opt/proj']);

    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'proj',
        'compose_working_dir' => '/opt/proj',
        'name_override' => 'Custom Stack',
        'excluded_at' => null,
    ]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->displayName)->toBe('Custom Stack');
});

it('falls back to one Application unit with the first image when no PERSISTENT unit exists', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img']);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Application);
    expect($unit->applications->pluck('id')->all())->toBe([$app->id]);
    expect($unit->size)->toBe(0);
});

it('skips a stack unit with no application having an image', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => null, 'compose_project' => 'noimg', 'compose_working_dir' => '/opt/noimg']);

    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    // no persistent unit with image -> fallback; no image app -> empty
    expect($result)->toHaveCount(0);
});

it('uses computed stack label from ApplicationNaming instead of raw compose project UUID', function (): void {
    config(['application_naming.words' => ['pickle']]);
    // Coolify-style: compose project is a UUID, services produce a readable label
    $uuidProject = 'e6qutscmfwqblrleknuox7vm';
    $workingDir = '/opt/coolify/apps/open-webui';

    // Create two applications in the same compose project with labels
    // that will produce 'open-webui' as the stack base
    $appA = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/open-webui/open-webui:main',
        'slug' => 'open-webui',
        'container_name' => 'open-webui-web',
        'compose_project' => $uuidProject,
        'compose_working_dir' => $workingDir,
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => $uuidProject,
                'com.docker.compose.project.working_dir' => $workingDir,
                'com.docker.compose.service' => 'open-webui',
                'org.opencontainers.image.title' => 'Open WebUI',
            ],
        ],
    ]);

    $appB = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'postgres:16',
        'slug' => 'postgres',
        'container_name' => 'open-webui-db',
        'compose_project' => $uuidProject,
        'compose_working_dir' => $workingDir,
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => $uuidProject,
                'com.docker.compose.project.working_dir' => $workingDir,
                'com.docker.compose.service' => 'db',
                'org.opencontainers.image.title' => 'PostgreSQL',
            ],
        ],
    ]);

    $itemA = StorageItem::factory()->forApplication($appA, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $itemB = StorageItem::factory()->forApplication($appB, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Stack);
    expect($unit->key)->toBe(ComposeStack::keyFor($uuidProject, $workingDir));
    // The displayName should be the computed label from the full server application set, NOT the raw UUID
    $expectedLabel = ApplicationNaming::projectLabels($this->server->getKey(), ApplicationNaming::factsFor($this->server->applications))[$uuidProject];
    expect($unit->displayName)->toBe($expectedLabel);
    expect($unit->applications->pluck('id')->all())->toBe([$appA->id, $appB->id]);
    expect($unit->size)->toBe(200);
});

it('computes stack displayName from the full server application set when a non-persistent non-auxiliary service changes the base', function (): void {
    config(['application_naming.words' => ['pickle']]);

    $composeProject = 'divergent-project';
    $workingDir = '/opt/divergent';

    $persistentApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/open-webui/open-webui:main',
        'slug' => 'open-webui',
        'container_name' => 'open-webui-web',
        'compose_project' => $composeProject,
        'compose_working_dir' => $workingDir,
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => $composeProject,
                'com.docker.compose.project.working_dir' => $workingDir,
                'com.docker.compose.service' => 'open-webui',
                'org.opencontainers.image.title' => 'Open WebUI',
            ],
        ],
    ]);

    $nonPersistentApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/open-webui/pipelines',
        'slug' => 'pipelines',
        'container_name' => 'open-webui-pipelines',
        'compose_project' => $composeProject,
        'compose_working_dir' => $workingDir,
        'metadata' => [
            'labels' => [
                'com.docker.compose.project' => $composeProject,
                'com.docker.compose.project.working_dir' => $workingDir,
                'com.docker.compose.service' => 'pipelines',
                'org.opencontainers.image.title' => 'Pipelines',
            ],
        ],
    ]);

    $item = StorageItem::factory()->forApplication($persistentApp, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit)->toBeInstanceOf(RestoreTestSubject::class);
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Stack);
    expect($unit->key)->toBe(ComposeStack::keyFor($composeProject, $workingDir));

    $expectedLabel = ApplicationNaming::projectLabels($this->server->getKey(), ApplicationNaming::factsFor($this->server->applications))[$composeProject];
    $subsetFacts = ApplicationNaming::factsFor(collect([$persistentApp]));
    $subsetLabel = ApplicationNaming::projectLabels($this->server->getKey(), $subsetFacts)[$composeProject];
    expect($expectedLabel !== $subsetLabel)->toBeTrue();
    expect($unit->displayName)->toBe($expectedLabel);
});

it('expands a Stack subject to include a non-PERSISTENT non-archived service in the same compose project', function (): void {
    $persistentApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/example/app:latest',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'compose_service' => 'app',
    ]);

    $nonPersistentApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/example/worker:latest',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'compose_service' => 'worker',
    ]);

    $item = StorageItem::factory()->forApplication($persistentApp, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit)->toBeInstanceOf(RestoreTestSubject::class);
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Stack);
    expect($unit->applications->pluck('id')->all())->toBe([$persistentApp->id, $nonPersistentApp->id]);
});

it('excludes a Stratum-owned standalone application from selectUnits', function (): void {
    $ownedApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'img-owned',
        'container_name' => 'stratum-verify-1-2-standalone',
        'compose_project' => null,
        'metadata' => ['labels' => ['com.stratum.managed' => 'verification']],
    ]);

    $normalApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'img-normal',
        'container_name' => 'normal-app',
        'compose_project' => null,
    ]);

    $ownedItem = StorageItem::factory()->forApplication($ownedApp, 'owned_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 500]);
    $normalItem = StorageItem::factory()->forApplication($normalApp, 'normal_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $ownedItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $normalItem->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->applications->pluck('id')->all())->toBe([$normalApp->id]);
});

it('skips a Stratum-owned application in the selectUnits fallback', function (): void {
    $ownedApp = ownedFixture($this->server);

    $normalApp = normalFixture($this->server);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->applications->pluck('id')->all())->toBe([$normalApp->id]);
});

it('excludes a Stratum-owned application from a stack expansion in selectUnits', function (): void {
    $persistentApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/example/app:latest',
        'container_name' => 'myapp-web',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'compose_service' => 'web',
    ]);

    $ownedApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'ghcr.io/example/verify:latest',
        'container_name' => 'stratum-restore-test-worker',
        'compose_project' => 'myapp',
        'compose_working_dir' => '/opt/myapp',
        'compose_service' => 'worker',
    ]);

    $item = StorageItem::factory()->forApplication($persistentApp, 'data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    expect($result)->toHaveCount(1);
    $unit = $result->first();
    expect($unit->kind)->toBe(RestoreTestSubjectKind::Stack);
    expect($unit->applications->pluck('id')->all())->toBe([$persistentApp->id]);
});

it('excludes a Stratum-owned application from select', function (): void {
    $ownedApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'img-owned',
        'container_name' => 'stratum-verify-1-2-db',
        'compose_project' => 'stratum-verify-1-2-db',
    ]);

    $normalApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'image' => 'img-normal',
        'container_name' => 'normal-app',
        'compose_project' => null,
    ]);

    $ownedItem = StorageItem::factory()->forApplication($ownedApp, 'owned_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 500]);
    $normalItem = StorageItem::factory()->forApplication($normalApp, 'normal_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $ownedItem->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $normalItem->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$normalApp->id]);
});

it('excludes an owned image-bearing row in the select() fallback when it precedes a normal row', function (): void {
    $ownedApp = ownedFixture($this->server);

    $normalApp = normalFixture($this->server);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$normalApp->id]);
});

it('returns empty from select() fallback when only an owned row exists', function (): void {
    ownedFixture($this->server);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result)->toHaveCount(0);
});

it('select() resolves the newest classification row when multiple rows exist (append-only history)', function (): void {
    // persistentApp has no image so it can ONLY be selected via a PERSISTENT classification match
    // (the fallback requires a non-null image). otherApp is the image-bearing fallback candidate.
    $persistentApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => null]);
    $otherApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-o']);

    $item = StorageItem::factory()->forApplication($persistentApp, 'pdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    // Older row first (lower id): DERIVED — would exclude the app if wrongly picked.
    Classification::factory()->derived()->create(['storage_item_id' => $item->id]);

    // Fresh (newest, higher id) row: PERSISTENT / EXPLICIT — the real current resolution.
    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'Reclassified as persistent',
    ]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    // If the newest (PERSISTENT) row is picked, persistentApp is selected by classification.
    // If the older (DERIVED) row is wrongly picked, no PERSISTENT match exists and the selector
    // falls back to otherApp (the only image-bearing app).
    expect($result->pluck('id')->all())->toBe([$persistentApp->id]);
});

it('selectUnits() resolves the newest classification row when multiple rows exist (append-only history)', function (): void {
    // persistentApp has no image so it can ONLY be selected via a PERSISTENT classification match
    // (the fallback requires a non-null image). otherApp is the image-bearing fallback candidate.
    $persistentApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => null, 'compose_project' => null]);
    $otherApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-o', 'compose_project' => null]);

    $item = StorageItem::factory()->forApplication($persistentApp, 'pdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    // Older row first (lower id): DERIVED — would exclude the app if wrongly picked.
    Classification::factory()->derived()->create(['storage_item_id' => $item->id]);

    // Fresh (newest, higher id) row: PERSISTENT / EXPLICIT — the real current resolution.
    Classification::factory()->persistent()->create([
        'storage_item_id' => $item->id,
        'tier' => Tier::EXPLICIT,
        'confidence' => 100,
        'reason' => 'Reclassified as persistent',
    ]);

    $result = (new RestoreTestSubjectSelector)->selectUnits($this->server);

    // If the newest (PERSISTENT) row is picked, persistentApp is selected by classification.
    // If the older (DERIVED) row is wrongly picked, no PERSISTENT match exists and the selector
    // falls back to otherApp (the only image-bearing app).
    expect($result)->toHaveCount(1);
    expect($result->first()->applications->pluck('id')->all())->toBe([$persistentApp->id]);
});
