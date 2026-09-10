<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->otherUser = User::factory()->create();
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id]);
});

test('pending plan with no ASK items finalizes through the UI', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page renders with finalize button visible
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Livewire action finalizes the plan
    Livewire::test('pages::plans.index')
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan finalized', variant: 'success');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull()
        ->and($plan->blocked_reason)->toBeNull();
});

test('blocked plan shows WHY and cannot finalize', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page shows blocking callout with the mount path
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="blocking-items"', false)
        ->assertSee('/data/custom')
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Livewire action does not finalize (catches PlanBlockedException)
    Livewire::test('pages::plans.index')
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', variant: 'error');

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull()
        ->and($plan->blocked_reason)->not->toBeNull();
});

test('REVIEW items do NOT block finalization (rule guard)', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Plan has only REVIEW item (REGENERATABLE) - no ASK items
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Finalizes successfully
    Livewire::test('pages::plans.index')
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan finalized', variant: 'success');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull()
        ->and($plan->blocked_reason)->toBeNull();
});

test('another user\'s plan cannot be finalized', function (): void {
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

    // Other user's plan - create one for otherServer
    $otherApp = Application::factory()->create([
        'server_id' => $this->otherServer->id,
        'slug' => 'postgres',
        'name' => 'Postgres',
    ]);

    $otherItem = StorageItem::factory()->forApplication($otherApp, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $this->otherServer->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $otherItem->id,
        'reason' => 'CONFIDENT via curated rule: postgres:/var/lib/postgresql/data',
    ]);

    $otherPlan = app(BackupPlanBuilder::class)->build($this->otherServer);

    // Calling finalize on another user's plan throws AuthorizationException
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('finalize', $otherPlan->id)
        ->assertForbidden();

    $otherPlan->refresh();
    expect($otherPlan->finalized_at)->toBeNull();
});

test('already-finalized plan shows no action and cannot double-finalize', function (): void {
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

    // Pre-finalize the plan
    $plan->update(['finalized_at' => now()]);

    // Page shows Finalized chip, no finalize trigger
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Finalized')
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Calling finalize leaves finalized_at unchanged (LogicException caught)
    Livewire::test('pages::plans.index')
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan was already finalized', variant: 'warning');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull();
});

test('confirm modal renders for finalizable plan', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Modal content renders in the page
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Finalize this plan?')
        ->assertSee($this->server->name)
        ->assertSee('lock the manifest in');
});
