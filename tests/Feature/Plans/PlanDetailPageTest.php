<?php

use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\PlanFinalization;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->otherUser = User::factory()->create();
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id]);
});

test('plan detail page renders plan item mount path and application name for a server with a finalized plan', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('/config')
        ->assertSee('Jellyfin');
});

test('another user cannot access the plan detail page (403)', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $this->actingAs($this->otherUser);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertForbidden();
});

test('server with no backup plan renders the no-plan callout text and no items table rows', function (): void {
    // Set connection status to 'pending' to match the "Not scanned yet" callout
    $this->server->update(['connection_status' => ServerConnectionStatus::PENDING]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Not scanned yet')
        ->assertDontSee('data-test="items-table"', false);
});

test('servers.show renders an anchor to servers.plan with data-test="view-plan"', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::servers.show', ['server' => $this->server])
        ->assertSee('data-test="view-plan"', false)
        ->assertSee(route('servers.plan', $this->server), false);
});

test('the plan items table renders as a horizontally scrollable region', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    expect($html)->toContain('overflow-x-auto')
        ->and($html)->toContain('role="region"')
        ->and($html)->toContain('min-w-[48rem]');
});
