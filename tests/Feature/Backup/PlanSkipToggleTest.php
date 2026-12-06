<?php

use App\Enums\Policy;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('togglePlanItemSkip sets and clears plan_skip and rebuilds the plan', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'name' => 'App']);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $planItem = BackupPlanItem::where('plan_id', $plan->id)->where('storage_item_id', $item->id)->firstOrFail();

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('togglePlanItemSkip', $planItem->id)
        ->assertDispatched('toast', text: 'Skipped this path — it will not be backed up. Unskip to restore.', variant: 'success');

    $item->refresh();
    expect($item->plan_skip)->toBeTrue();

    $newPlan = BackupPlan::where('server_id', $this->server->id)->latest('id')->first();
    $newItem = BackupPlanItem::where('plan_id', $newPlan->id)->where('storage_item_id', $item->id)->firstOrFail();
    expect($newItem->policy)->toBe(Policy::SKIP);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('togglePlanItemSkip', $newItem->id)
        ->assertDispatched('toast', text: 'Unskipped — the plan policy is restored.', variant: 'success');
});

test('a plan item from another user server is rejected', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $otherApp = Application::factory()->create(['server_id' => $otherServer->id, 'name' => 'Other']);
    $otherItem = StorageItem::factory()->forApplication($otherApp, 'data', '/data')
        ->create(['server_id' => $otherServer->id, 'size_bytes' => 1000]);
    Classification::factory()->persistent()->create(['storage_item_id' => $otherItem->id]);
    $otherPlan = app(BackupPlanBuilder::class)->build($otherServer);
    $otherPlanItem = BackupPlanItem::where('plan_id', $otherPlan->id)->firstOrFail();

    $this->actingAs($this->user);

    expect(fn () => Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('togglePlanItemSkip', $otherPlanItem->id))
        ->toThrow(ModelNotFoundException::class);
});

test('renders skip-item button with row-action class for a REQUIRED item', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'name' => 'App']);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $planItem = BackupPlanItem::where('plan_id', $plan->id)->where('storage_item_id', $item->id)->firstOrFail();

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    assertElementHasClass($html, 'skip-item-'.$planItem->id, 'row-action');
});

test('plan item action group uses stacked-on-mobile layout', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'name' => 'App']);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('flex flex-col items-end gap-1 sm:flex-row sm:items-center sm:justify-end sm:gap-2', false);
});

test('exclusion-SKIP item shows excluded badge and no manual Skip action', function (): void {
    // Create an application with a compose project (stack)
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Jellyfin',
        'slug' => 'jellyfin',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1000]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    // Create the stack exclusion
    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $planItem = BackupPlanItem::where('plan_id', $plan->id)->where('storage_item_id', $item->id)->firstOrFail();

    // Verify the item has the exclusion reason and SKIP policy
    expect($planItem->policy)->toBe(Policy::SKIP);
    expect($planItem->reason)->toContain('excluded from backups (stack jellyfin)');

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    // The exclusion item should NOT have a "Skip" button (no skip-item action)
    expect($html)->not->toContain('data-test="skip-item-'.$planItem->id.'"');

    // The exclusion item's policy badge text is exactly "Excluded"
    preg_match('/data-test="policy-badge-'.$planItem->id.'"[^>]*>\s*(.*?)\s*<\//s', $html, $m);
    expect(trim($m[1] ?? ''))->toBe('Excluded');

    // The exclusion item should NOT have a "Skip" button (no skip-item action)
    expect($html)->not->toContain('data-test="skip-item-'.$planItem->id.'"');
});

test('manual plan_skip item still shows Unskip action', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'name' => 'App']);
    $item = StorageItem::factory()->forApplication($app, 'data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1000, 'plan_skip' => true]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    $planItem = BackupPlanItem::where('plan_id', $plan->id)->where('storage_item_id', $item->id)->firstOrFail();

    // Verify the item has SKIP policy from manual skip
    expect($planItem->policy)->toBe(Policy::SKIP);
    expect($planItem->reason)->toContain('skipped by you');

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    // The manual skip item's policy badge text is "Skip"
    preg_match('/data-test="policy-badge-'.$planItem->id.'"[^>]*>\s*(.*?)\s*<\//s', $html, $m);
    expect(trim($m[1] ?? ''))->toBe('Skip');

    // The manual skip item SHOULD have an "Unskip" button
    expect($html)->toContain('data-test="unskip-item-'.$planItem->id.'"');
    assertElementHasClass($html, 'unskip-item-'.$planItem->id, 'row-action');
});

test('exclusion-SKIP bytes are not in excluded-rule; manual plan_skip stays in excluded-skipped', function (): void {
    // Exclusion-SKIP item (stack exclusion)
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'name' => 'Jellyfin',
        'slug' => 'jellyfin',
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
    ]);
    $excludedItem = StorageItem::factory()->forApplication($app, 'config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1024]);
    Classification::factory()->persistent()->create(['storage_item_id' => $excludedItem->id]);

    ComposeStack::create([
        'server_id' => $this->server->id,
        'compose_project' => 'jellyfin',
        'compose_working_dir' => '/opt/docker/jellyfin',
        'excluded_at' => Carbon::now(),
    ]);

    // Manual plan_skip item
    $app2 = Application::factory()->create(['server_id' => $this->server->id, 'name' => 'App']);
    $skippedItem = StorageItem::factory()->forApplication($app2, 'data', '/data')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 2048, 'plan_skip' => true]);
    Classification::factory()->persistent()->create(['storage_item_id' => $skippedItem->id]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    $sizeOf = function (string $html, string $dataTest): ?string {
        $pattern = '/data-test="'.$dataTest.'".*?(\d[\d.]*\s(?:B|KB|MB|GB|TB|PB))/s';

        return preg_match($pattern, $html, $matches) === 1 ? $matches[1] : null;
    };

    expect($sizeOf($html, 'excluded-rule'))->toBe('0 B');
    expect($sizeOf($html, 'excluded-skipped'))->toBe('2 KB');
    expect($sizeOf($html, 'excluded-backups'))->toBe('1 KB');
});
