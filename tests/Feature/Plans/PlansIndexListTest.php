<?php

use App\Enums\BackupPhase;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Support\ByteSize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('index renders one row per server with plan links to servers.plan', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Alpha']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Beta']);

    $app1 = Application::factory()->create(['server_id' => $server1->id, 'name' => 'App1']);
    $app2 = Application::factory()->create(['server_id' => $server2->id, 'name' => 'App2']);

    $item1 = StorageItem::factory()->forApplication($app1, 'vol1', '/data1')
        ->create(['server_id' => $server1->id, 'size_bytes' => 10737418240]);
    $item2 = StorageItem::factory()->forApplication($app2, 'vol2', '/data2')
        ->create(['server_id' => $server2->id, 'size_bytes' => 10737418240]);

    $plan1 = BackupPlan::factory()->create(['server_id' => $server1->id]);
    $plan2 = BackupPlan::factory()->create(['server_id' => $server2->id]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan1->id,
        'storage_item_id' => $item1->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'test',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan2->id,
        'storage_item_id' => $item2->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="plan-link-'.$server1->id.'"', false)
        ->assertSee('data-test="plan-link-'.$server2->id.'"', false)
        ->assertSee(route('servers.plan', $server1), false)
        ->assertSee(route('servers.plan', $server2), false);
});

test('index contains no accordion markup (no server-toggle or server-section)', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Test Server']);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'App1']);
    $item = StorageItem::factory()->forApplication($app, 'vol1', '/data1')
        ->create(['server_id' => $server->id, 'size_bytes' => 10737418240]);

    $plan = BackupPlan::factory()->create(['server_id' => $server->id]);
    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $item->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'test',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertDontSee('data-test="server-toggle-'.$server->id.'"', false)
        ->assertDontSee('data-test="server-section-'.$server->id.'"', false);
});

test('planless server shows No plan status but link still points to servers.plan', function (): void {
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'No Plan Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="plan-link-'.$server->id.'"', false)
        ->assertSee(route('servers.plan', $server), false)
        ->assertSee('data-test="plan-status-'.$server->id.'"', false)
        ->assertSee('No plan');
});

test('finalized plan with REVIEW and ASK items shows correct counts and status', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Finalized Server']);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'TestApp']);

    // REQUIRED item
    $requiredItem = StorageItem::factory()->forApplication($app, 'req', '/req')
        ->create(['server_id' => $server->id, 'size_bytes' => 10737418240]);

    // REVIEW item (REGENERATABLE)
    $reviewItem = StorageItem::factory()->forApplication($app, 'rev', '/rev')
        ->create(['server_id' => $server->id, 'size_bytes' => 21474836480]);

    // ASK item (UNRESOLVED)
    $askItem = StorageItem::factory()->forApplication($app, 'ask', '/ask')
        ->create(['server_id' => $server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->persistent()->create(['storage_item_id' => $requiredItem->id]);
    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: testapp:/rev',
    ])->create(['storage_item_id' => $reviewItem->id]);
    Classification::factory()->unresolved()->create(['storage_item_id' => $askItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($server);
    $plan->update(['finalized_at' => now()]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="plan-status-'.$server->id.'"', false)
        ->assertSee('Finalized')
        ->assertSee('data-test="plan-required-'.$server->id.'"', false)
        ->assertSee(ByteSize::from($plan->required_size_bytes)->toNullableHuman())
        ->assertSee('data-test="plan-review-count-'.$server->id.'"', false)
        ->assertSee('1')
        ->assertSee('data-test="plan-unknown-count-'.$server->id.'"', false)
        ->assertSee('1');
});

test('in-flight bar renders when RUNNING backup exists', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Running Server']);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'App1']);
    $item = StorageItem::factory()->forApplication($app, 'vol1', '/data1')
        ->create(['server_id' => $server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($server);
    $plan->update(['finalized_at' => now()]);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Test Dest',
    ]);

    // Create a RUNNING backup
    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false);
});

test('index renders exactly one table for all servers, not one table per server', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Alpha']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Server Beta']);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::plans.index')
        ->assertSee('data-test="plan-link-'.$server1->id.'"', false)
        ->assertSee('data-test="plan-link-'.$server2->id.'"', false);

    $html = $component->html();
    expect(preg_match_all('/<table[^>]*\sdata-flux-table/', $html))->toBe(1);
});

test('plans-index sticky bar renders progress when running backup exists', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Running Server']);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'App1']);
    $item = StorageItem::factory()->forApplication($app, 'vol1', '/data1')
        ->create(['server_id' => $server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($server);
    $plan->update(['finalized_at' => now()]);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Test Dest',
    ]);

    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'phase' => BackupPhase::BACKING_UP,
        'progress_percent' => 50,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'started_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('data-flux-progress', false)
        ->assertSee('refreshing live');
});

test('plans-index sticky bar keeps running backup progress when a higher-id queued backup exists', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Running Server']);

    $app = Application::factory()->create(['server_id' => $server->id, 'name' => 'App1']);
    $item = StorageItem::factory()->forApplication($app, 'vol1', '/data1')
        ->create(['server_id' => $server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item->id]);

    $plan = app(BackupPlanBuilder::class)->build($server);
    $plan->update(['finalized_at' => now()]);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Test Dest',
    ]);
    $destination2 = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Test Dest 2',
    ]);

    // RUNNING backup at 80% — created first (lower id)
    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'phase' => BackupPhase::BACKING_UP,
        'progress_percent' => 80,
        'progress_bytes_done' => 1024,
        'progress_total_bytes' => 2048,
        'started_at' => now()->subMinutes(10),
    ]);

    // higher-id QUEUED backup at 0/null — must not replace the running row
    Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination2)->id,
        'status' => BackupStatus::QUEUED,
        'progress_percent' => null,
        'started_at' => null,
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('aria-valuenow="80"', false);

    expect($component->get('inFlightBackups')->first()->status)->toBe(BackupStatus::RUNNING);

    $component->call('$refresh')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('aria-valuenow="80"', false);

    expect($component->get('inFlightBackups')->first()->status)->toBe(BackupStatus::RUNNING);
});

it('renders the plans table as a horizontally scrollable region', function (): void {
    $this->actingAs($this->user);

    $html = Livewire::test('pages::plans.index')->html();

    assertScrollRegion($html, 'Plans', 'min-w-[64rem]');

    // The trailing Actions cell pins to the right edge so the View link stays
    // reachable while the table scrolls horizontally.
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//td[@data-test="plan-actions-'.$this->server->id.'"]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});
