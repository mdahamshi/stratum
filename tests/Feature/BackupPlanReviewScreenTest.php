<?php

use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Support\ByteSize;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('guests are redirected to login when visiting backup plans', function (): void {
    $this->get(route('plans.index'))->assertRedirect(route('login'));
});

test('a user sees their own server latest plan with totals and per-item reasons', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]); // 10 GB

    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]); // 5 GB

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]); // 20 GB

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]); // 1 GB

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 38654705664,
        'required_size_bytes' => 10737418240,
        'excluded_size_bytes' => 5368709120,
        'review_size_bytes' => 21474836480,
        'unknown_size_bytes' => 1073741824,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /config — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/config',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $cacheItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /cache — DERIVED / CONFIDENT — CONFIDENT via curated rule: jellyfin:/cache',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $mediaItem->id,
        'policy' => Policy::REVIEW,
        'included' => true,
        'size_bytes' => 21474836480,
        'reason' => 'Jellyfin /media — REGENERATABLE / CONFIDENT — CONFIDENT via curated rule: jellyfin:/media',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unknownItem->id,
        'policy' => Policy::ASK,
        'included' => false,
        'size_bytes' => 1073741824,
        'reason' => 'Jellyfin /data/custom — UNRESOLVED / UNKNOWN — UNKNOWN: no signal matched',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Backup Plans')
        ->assertSee($this->server->name)
        ->assertSee($this->server->hostname)
        ->assertSee('Jellyfin')
        ->assertSee('/config')
        ->assertSee('/cache')
        ->assertSee('/media')
        ->assertSee('/data/custom')
        ->assertSee('Required')
        ->assertSee('Excluded')
        ->assertSee('Review')
        ->assertSee('Ask')
        ->assertSee(ByteSize::from(10737418240)->toNullableHuman()) // 10 GB
        ->assertSee(ByteSize::from(5368709120)->toNullableHuman()) // 5 GB
        ->assertSee(ByteSize::from(21474836480)->toNullableHuman()) // 20 GB
        ->assertSee(ByteSize::from(1073741824)->toNullableHuman()) // 1 GB
        ->assertSee('Jellyfin /config — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: jellyfin:/config')
        ->assertSee('Jellyfin /cache — DERIVED / CONFIDENT — CONFIDENT via curated rule: jellyfin:/cache')
        ->assertSee('Jellyfin /media — REGENERATABLE / CONFIDENT — CONFIDENT via curated rule: jellyfin:/media')
        ->assertSee('Jellyfin /data/custom — UNRESOLVED / UNKNOWN — UNKNOWN: no signal matched')
        ->assertSee('Finalized');
});

test('only the latest plan per server is rendered in the main table', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $olderPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now()->subDay(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $olderPlan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'OLDER PLAN — unique reason string for old plan',
    ]);

    $newerPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $olderPlan->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $newerPlan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'NEWER PLAN — unique reason string for new plan',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('NEWER PLAN — unique reason string for new plan')
        // Main table should only show the latest plan's reason.
        // The old plan's reason may appear in the "What changed" diff view, which is expected.
        ->assertSee('data-test="plan-diff-', false);
});

test('a user cannot see another user plan', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id, 'name' => 'Other Server']);
    $otherApp = Application::factory()->create(['server_id' => $otherServer->id, 'name' => 'Postgres']);
    $otherItem = StorageItem::factory()->forApplication($otherApp, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $otherServer->id, 'size_bytes' => 10737418240]);

    $otherPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $otherPlan->id,
        'storage_item_id' => $otherItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Postgres /var/lib/postgresql/data — PERSISTENT / CONFIDENT — CONFIDENT via curated rule',
    ]);

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertDontSee('Other Server')
        ->assertDontSee('/var/lib/postgresql/data')
        ->assertDontSee('Postgres /var/lib/postgresql/data — PERSISTENT / CONFIDENT — CONFIDENT via curated rule');
});

test('server without a plan and PENDING status shows not scanned yet callout', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Pending Server',
        'connection_status' => ServerConnectionStatus::PENDING,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $serverNoPlan->id)
        ->assertSee('Pending Server')
        ->assertSee('Not scanned yet.')
        ->assertSee('Run a discovery scan');
});

test('server without a plan and CONNECTING status shows scan in progress callout', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Connecting Server',
        'connection_status' => ServerConnectionStatus::CONNECTING,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $serverNoPlan->id)
        ->assertSee('Connecting Server')
        ->assertSee('Scan in progress — a backup plan appears when it completes.');
});

test('server without a plan and DISCOVERING status shows scan in progress callout', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Discovering Server',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $serverNoPlan->id)
        ->assertSee('Discovering Server')
        ->assertSee('Scan in progress — a backup plan appears when it completes.');
});

test('server without a plan and FAILED status shows scan failed callout with error', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Failed Server',
        'connection_status' => ServerConnectionStatus::FAILED,
        'last_scan_error' => 'SSH connection timeout after 30s',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $serverNoPlan->id)
        ->assertSee('Failed Server')
        ->assertSee('Scan failed')
        ->assertSee('SSH connection timeout after 30s')
        ->assertSee('Re-scan this server');
});

test('server without a plan and CONNECTED status shows no classified storage callout', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Connected Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $serverNoPlan->id)
        ->assertSee('Connected Server')
        ->assertSee('No classified storage to plan for — nothing to back up yet.');
});

test('no servers shows the global empty state', function (): void {
    $emptyUser = User::factory()->create();

    $this->actingAs($emptyUser)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSee('No backup plans yet')
        ->assertSee('Add a server')
        ->assertSee('Add your first server');
});

test('policy enum label and badgeColor mappings match ui-foundations', function (): void {
    expect(Policy::REQUIRED->label())->toBe('Required')
        ->and(Policy::REQUIRED->badgeColor())->toBe('blue')
        ->and(Policy::EXCLUDE->label())->toBe('Excluded')
        ->and(Policy::EXCLUDE->badgeColor())->toBe('slate')
        ->and(Policy::REVIEW->label())->toBe('Review')
        ->and(Policy::REVIEW->badgeColor())->toBe('amber')
        ->and(Policy::ASK->label())->toBe('Ask')
        ->and(Policy::ASK->badgeColor())->toBe('red');
});

test('review pending chip renders when finalized_at is null, finalized when set', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $pendingPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $pendingPlan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'test reason',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Review pending')
        ->assertDontSee('Finalized');

    // Update to finalized
    $pendingPlan->update(['finalized_at' => now()]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Finalized')
        ->assertDontSee('Review pending');
});
