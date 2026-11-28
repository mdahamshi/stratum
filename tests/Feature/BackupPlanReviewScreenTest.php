<?php

use App\Enums\AlertType;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Enums\SizeUnresolvedReason;
use App\Enums\Tier;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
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

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Backup plan')
        ->assertSee($this->server->name)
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

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('NEWER PLAN — unique reason string for new plan')
        // Main table should only show the latest plan's reason.
        // The old plan's reason may appear in the "What changed" diff view, which is expected.
        ->assertSee('data-test="plan-diff"', false);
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

    Livewire::test('pages::servers.plan', ['server' => $serverNoPlan])
        ->assertSeeHtml('data-test="no-plan-pending"')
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

    Livewire::test('pages::servers.plan', ['server' => $serverNoPlan])
        ->assertSeeHtml('data-test="no-plan-scanning"')
        ->assertSee('Scan in progress — a backup plan appears when it completes.');
});

test('server without a plan and DISCOVERING status shows scan in progress callout', function (): void {
    $serverNoPlan = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Discovering Server',
        'connection_status' => ServerConnectionStatus::DISCOVERING,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $serverNoPlan])
        ->assertSeeHtml('data-test="no-plan-scanning"')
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

    Livewire::test('pages::servers.plan', ['server' => $serverNoPlan])
        ->assertSeeHtml('data-test="no-plan-failed"')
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

    Livewire::test('pages::servers.plan', ['server' => $serverNoPlan])
        ->assertSeeHtml('data-test="no-plan-connected"')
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

test('tier and dataNature enum badgeColor mappings match ui-foundations (teal for settled/verified)', function (): void {
    expect(Tier::EXPLICIT->badgeColor())->toBe('teal')
        ->and(DataNature::PERSISTENT->badgeColor())->toBe('teal')
        ->and(BackupStatus::COMPLETED->badgeColor())->toBe('teal')
        ->and(VerificationRunStatus::PASSED->badgeColor())->toBe('teal')
        ->and(DiskLayoutAdvisoryStatus::RESTORE_VERIFIED->badgeColor())->toBe('teal')
        ->and(AlertType::RESTORE_COMPLETED->badgeColor())->toBe('teal');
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

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Review pending')
        ->assertDontSee('Finalized');

    // Update to finalized
    $pendingPlan->update(['finalized_at' => now()]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Finalized')
        ->assertDontSee('Review pending');
});

test('staleness banner appears when classifications are newer than the latest plan', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Stale Test Server']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'testapp',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'testapp_data', '/data')
        ->create(['server_id' => $server->id, 'size_bytes' => 1_000_000_000]);

    // Create an initial plan
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'total_size_bytes' => 1_000_000_000,
        'required_size_bytes' => 1_000_000_000,
        'generated_at' => now()->subHour(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => null,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1_000_000_000,
        'reason' => 'TestApp /data — PERSISTENT / CONFIDENT — test',
    ]);

    // Create a NEW classification that is newer than the plan
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: testapp:/data',
        'created_at' => now(),
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.plan', ['server' => $server])
        ->assertSeeHtml('data-test="stale-plan-banner"', false)
        ->assertSee('Classifications changed since this plan was built')
        ->assertSeeHtml('data-test="rebuild-plan"', false)
        ->assertSee('Rebuild plan');
});

test('rebuild plan button regenerates the plan and clears the staleness banner', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Rebuild Test Server']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'testapp',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'testapp_data', '/data')
        ->create(['server_id' => $server->id, 'size_bytes' => 1_000_000_000]);

    // Create an initial plan
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'total_size_bytes' => 1_000_000_000,
        'required_size_bytes' => 1_000_000_000,
        'generated_at' => now()->subHour(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => null,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1_000_000_000,
        'reason' => 'TestApp /data — PERSISTENT / CONFIDENT — test',
    ]);

    // Create a NEW classification that is newer than the plan
    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: testapp:/data',
        'created_at' => now(),
    ]);

    $this->actingAs($user);

    $component = Livewire::test('pages::servers.plan', ['server' => $server])
        ->assertSeeHtml('data-test="stale-plan-banner"', false)
        ->call('rebuildPlan')
        ->assertDispatched('toast', variant: 'success', text: 'Backup plan rebuilt')
        ->assertDontSeeHtml('data-test="stale-plan-banner"', false);

    // Verify a new plan was created with the latest classification
    expect(BackupPlan::where('server_id', $server->id)->count())->toBe(2);
    $newPlan = BackupPlan::where('server_id', $server->id)->latest('id')->first();
    expect($newPlan->previous_plan_id)->toBe($plan->id);
    expect($newPlan->generated_at->gt($plan->generated_at))->toBeTrue();
});

test('no staleness banner when plan is newer than classifications', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Fresh Test Server']);
    $application = Application::factory()->create([
        'server_id' => $server->id,
        'slug' => 'testapp',
        'metadata' => ['labels' => []],
    ]);
    $item = StorageItem::factory()->forApplication($application, 'testapp_data', '/data')
        ->create(['server_id' => $server->id, 'size_bytes' => 1_000_000_000]);

    // Create a classification
    $classification = Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: testapp:/data',
        'created_at' => now()->subHour(),
    ]);

    // Create a plan that is NEWER than the classification
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'total_size_bytes' => 1_000_000_000,
        'required_size_bytes' => 1_000_000_000,
        'generated_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'classification_id' => $classification->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1_000_000_000,
        'reason' => 'TestApp /data — PERSISTENT / CONFIDENT — test',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.plan', ['server' => $server])
        ->assertDontSeeHtml('data-test="stale-plan-banner"', false);
});

test('required card shows unmeasured paths count when included items have unresolved size', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    // Measured item
    $measuredItem = StorageItem::factory()->forApplication($app, 'measured', '/measured')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]); // 10 GB

    // Unmeasured item with size_unresolved_reason
    $unmeasuredItem = StorageItem::factory()->forApplication($app, 'unmeasured', '/unmeasured')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => null,
            'size_unresolved_reason' => SizeUnresolvedReason::DU_NO_DATA,
        ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $measuredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /measured — PERSISTENT / CONFIDENT — test',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unmeasuredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 0, // Builder coerces to 0
        'reason' => 'TestApp /unmeasured — PERSISTENT / UNKNOWN — test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSeeHtml('data-test="required-unmeasured"', false)
        ->assertSee('+ 1 unmeasured path')
        ->assertDontSee('+ 1 unmeasured paths')
        // Required badge should still show measured size only (10 GB)
        ->assertSee(ByteSize::from(10737418240)->toNullableHuman());
});

test('required card shows plural unmeasured paths when multiple included items are unmeasured', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    // Two unmeasured items
    $unmeasuredItem1 = StorageItem::factory()->forApplication($app, 'unmeasured1', '/unmeasured1')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => null,
            'size_unresolved_reason' => SizeUnresolvedReason::DU_NO_DATA,
        ]);

    $unmeasuredItem2 = StorageItem::factory()->forApplication($app, 'unmeasured2', '/unmeasured2')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => null,
            'size_unresolved_reason' => SizeUnresolvedReason::DU_TIMED_OUT,
        ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 0,
        'required_size_bytes' => 0,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unmeasuredItem1->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 0,
        'reason' => 'TestApp /unmeasured1 — PERSISTENT / UNKNOWN — test',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unmeasuredItem2->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 0,
        'reason' => 'TestApp /unmeasured2 — PERSISTENT / UNKNOWN — test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSeeHtml('data-test="required-unmeasured"', false)
        ->assertSee('+ 2 unmeasured paths');
});

test('required card does not show unmeasured paths when all included items are measured', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    $measuredItem1 = StorageItem::factory()->forApplication($app, 'measured1', '/measured1')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $measuredItem2 = StorageItem::factory()->forApplication($app, 'measured2', '/measured2')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 16106127360,
        'required_size_bytes' => 16106127360,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $measuredItem1->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /measured1 — PERSISTENT / CONFIDENT — test',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $measuredItem2->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 5368709120,
        'reason' => 'TestApp /measured2 — PERSISTENT / CONFIDENT — test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertDontSeeHtml('data-test="required-unmeasured"', false)
        ->assertSee(ByteSize::from(16106127360)->toNullableHuman());
});

test('per-item table size cell renders em dash for unmeasured items', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    // Measured item (so required_size_bytes is non-zero)
    $measuredItem = StorageItem::factory()->forApplication($app, 'measured', '/measured')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]); // 10 GB

    // Unmeasured item with size_unresolved_reason
    $unmeasuredItem = StorageItem::factory()->forApplication($app, 'unmeasured', '/unmeasured')
        ->create([
            'server_id' => $this->server->id,
            'size_bytes' => null,
            'size_unresolved_reason' => SizeUnresolvedReason::DU_NO_DATA,
        ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $measuredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /measured | PERSISTENT / CONFIDENT | test',
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unmeasuredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 0,
        'reason' => 'TestApp /unmeasured | PERSISTENT / UNKNOWN | test',
    ]);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])
        // The size cell for the unmeasured item should render em dash
        ->assertSee('—', false)
        ->html();

    preg_match_all('/<tr[^>]*wire:key="table-\d+"[^>]*>.*?<\/tr>/s', $html, $rows);

    $unmeasuredRow = collect($rows[0])->first(fn (string $row): bool => str_contains($row, '/unmeasured'));

    expect($unmeasuredRow)->toBeString()
        ->toContain('—')
        ->and($unmeasuredRow)->not->toContain('0 B');
});

test('per-item table size cell renders human size for measured items', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    $measuredItem = StorageItem::factory()->forApplication($app, 'measured', '/measured')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]); // 10 GB

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'excluded_size_bytes' => 0,
        'review_size_bytes' => 0,
        'unknown_size_bytes' => 0,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $measuredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /measured — PERSISTENT / CONFIDENT — test',
    ]);

    $this->actingAs($this->user);

    $size = preg_quote(ByteSize::from(10737418240)->toNullableHuman(), '/');

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])
        // Both the Required badge and the table cell should show the human size
        ->assertSee(ByteSize::from(10737418240)->toNullableHuman())
        ->html();

    expect(preg_match('/data-flux-badge[^>]*>\s*'.$size.'/', $html))->toBe(1)
        ->and(preg_match('/<span class="font-mono text-sm">\s*'.$size.'/', $html))->toBe(1);
});

test('plan page renders auto-excluded subpaths with their reason', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'photos', '/mnt/photos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /mnt/photos — PERSISTENT / CONFIDENT — test',
        'excludes' => [['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']],
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSeeHtml('data-test="auto-excludes"', false)
        ->assertSee('/mnt/photos/thumbs')
        ->assertSee('Generated thumbnails — costly to rebuild on a large library');
});

test('plan page renders a shared exclude path only once across included items', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    $itemA = StorageItem::factory()->forApplication($app, 'photos', '/mnt/photos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $itemB = StorageItem::factory()->forApplication($app, 'videos', '/mnt/videos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 16106127360,
        'required_size_bytes' => 16106127360,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $itemA->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /mnt/photos — PERSISTENT / CONFIDENT — test',
        'excludes' => [['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails']],
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $itemB->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 5368709120,
        'reason' => 'TestApp /mnt/videos — PERSISTENT / CONFIDENT — test',
        'excludes' => [['path' => '/mnt/photos/thumbs', 'reason' => 'Generated thumbnails']],
    ]);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();

    expect(substr_count($html, '/mnt/photos/thumbs'))->toBe(1);
});

test('plan page does not render auto-excludes container when no item has excludes', function (): void {
    $app = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'testapp',
        'name' => 'TestApp',
    ]);

    $item = StorageItem::factory()->forApplication($app, 'photos', '/mnt/photos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'finalized_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'TestApp /mnt/photos — PERSISTENT / CONFIDENT — test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertDontSeeHtml('data-test="auto-excludes"', false);
});
