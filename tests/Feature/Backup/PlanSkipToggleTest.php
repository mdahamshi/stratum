<?php

use App\Enums\Policy;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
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

    preg_match('/<[^>]*data-test="skip-item-'.$planItem->id.'"[^>]*>/', $html, $matches);

    expect($matches[0] ?? '')->toContain('row-action');
});
