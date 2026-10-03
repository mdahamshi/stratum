<?php

use App\Enums\Policy;
use App\Enums\ServerConnectionStatus;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

test('guests are redirected to login when visiting backup plans', function (): void {
    $this->get(route('plans.index'))->assertRedirect(route('login'));
});

test('first plan (no previous) shows no diff block', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    // Single server, accordion starts collapsed — expand it so the diff area is rendered
    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('data-test="plan-diff-'.$this->server->id.'"', false);
});

test('plan with previous shows diff block with added/removed/changed rows', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);
    $cacheItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);
    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);
    $newItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_new', '/new/path')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    // Previous plan: config (REQUIRED), cache (EXCLUDE), media (REVIEW)
    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 38654705664,
        'required_size_bytes' => 10737418240,
        'excluded_size_bytes' => 5368709120,
        'review_size_bytes' => 21474836480,
        'unknown_size_bytes' => 0,
        'generated_at' => now()->subDay(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /config — PERSISTENT / CONFIDENT — old reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $cacheItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /cache — DERIVED / CONFIDENT — old reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $mediaItem->id,
        'policy' => Policy::REVIEW,
        'included' => true,
        'size_bytes' => 21474836480,
        'reason' => 'Jellyfin /media — REGENERATABLE / CONFIDENT — old reason',
    ]);

    // Current plan: config (REQUIRED, reason changed), cache (now REQUIRED), media (removed), newItem (added as ASK)
    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'total_size_bytes' => 38654705664,
        'required_size_bytes' => 11811160064,
        'excluded_size_bytes' => 0,
        'review_size_bytes' => 21474836480,
        'unknown_size_bytes' => 1073741824,
        'generated_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /config — PERSISTENT / CONFIDENT — new reason',
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $cacheItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /cache — PERSISTENT / CONFIDENT — new reason',
    ]);
    // mediaItem removed (no item in current plan)
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $newItem->id,
        'policy' => Policy::ASK,
        'included' => false,
        'size_bytes' => 1073741824,
        'reason' => 'Jellyfin /new/path — UNRESOLVED / UNKNOWN — no rule matched',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertSee('What changed since the last run')
        // Added row
        ->assertSee('data-test="diff-change-'.$newItem->id.'"', false)
        ->assertSee('Added')
        ->assertSee('Ask')
        ->assertSee('/new/path')
        // Removed row
        ->assertSee('data-test="diff-change-'.$mediaItem->id.'"', false)
        ->assertSee('Removed')
        ->assertSee('Review')
        ->assertSee('/media')
        // Changed row (policy: EXCLUDE -> REQUIRED)
        ->assertSee('data-test="diff-change-'.$cacheItem->id.'"', false)
        ->assertSee('Changed')
        ->assertSee('Excluded')
        ->assertSee('Required')
        ->assertSee('/cache')
        // Changed row (reason only)
        ->assertSee('data-test="diff-change-'.$configItem->id.'"', false)
        ->assertSee('Changed')
        ->assertSee('Reason changed')
        ->assertSee('old reason')
        ->assertSee('new reason')
        ->assertSee('/config')
        // Under the cap — no expander.
        ->assertDontSee('Show all');
});

test('plan diff caps the inline list at five changes behind a per-plan toggle', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Previous plan holds one item that disappears; the current plan adds
    // seven brand-new items, so the diff has 8 changes (1 removed + 7 added).
    $removedItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_old', '/removed')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'generated_at' => now()->subDay(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $removedItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 1073741824,
        'reason' => 'old',
    ]);

    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'generated_at' => now(),
    ]);

    $addedItems = [];
    foreach (range(1, 7) as $i) {
        $item = StorageItem::factory()->forApplication($jellyfin, "jellyfin_added{$i}", "/added-{$i}")
            ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);
        BackupPlanItem::factory()->create([
            'plan_id' => $currentPlan->id,
            'storage_item_id' => $item->id,
            'policy' => Policy::REQUIRED,
            'included' => true,
            'size_bytes' => 1073741824,
            'reason' => "added {$i}",
        ]);
        $addedItems[$i] = $item;
    }

    $this->actingAs($this->user);

    $component = Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id);

    // Collapsed: exactly the first 5 change cards render (diff is sorted by
    // storage_item_id asc → removed + added-1..4), the expander shows the full
    // count, and the beyond-cap cards are absent from the diff markup entirely
    // (asserted via data-test: the mount paths themselves also appear in the
    // plan items table, which is not capped).
    $html = $component->html();
    expect(substr_count($html, 'data-test="diff-change-'))->toBe(5)
        ->and($html)->toContain('Show all 8 changes')
        ->and($html)->toContain('data-test="diff-change-'.$removedItem->id.'"')
        ->and($html)->not->toContain('data-test="diff-change-'.$addedItems[6]->id.'"')
        ->and($html)->not->toContain('data-test="diff-change-'.$addedItems[7]->id.'"');

    $component->call('togglePlanDiff', $currentPlan->id);

    // Expanded: all 8 rows render and the toggle flips to its collapse label.
    $html = $component->html();
    expect(substr_count($html, 'data-test="diff-change-'))->toBe(8)
        ->and($html)->toContain('/removed')
        ->and($html)->toContain('Show fewer changes');
});

test('plan diff toggle state is independent per plan', function (): void {
    // Each server's card renders only its latest plan, so per-plan independence
    // needs two servers: expanding one plan's diff must not reveal the other's
    // capped rows.
    $makeServerWithPlan = function (string $name): array {
        $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => $name]);
        $app = Application::factory()->create([
            'server_id' => $server->id,
            'slug' => strtolower($name),
            'name' => $name,
        ]);

        $previousPlan = BackupPlan::factory()->create([
            'server_id' => $server->id,
            'generated_at' => now()->subDay(),
        ]);
        $currentPlan = BackupPlan::factory()->create([
            'server_id' => $server->id,
            'previous_plan_id' => $previousPlan->id,
            'generated_at' => now(),
        ]);

        foreach (range(1, 6) as $i) {
            $item = StorageItem::factory()->forApplication($app, strtolower($name)."_{$i}", "/{$name}-added-{$i}")
                ->create(['server_id' => $server->id, 'size_bytes' => 1073741824]);
            BackupPlanItem::factory()->create([
                'plan_id' => $currentPlan->id,
                'storage_item_id' => $item->id,
                'policy' => Policy::REQUIRED,
                'included' => true,
                'size_bytes' => 1073741824,
                'reason' => "added {$i}",
            ]);
        }

        return [$server, $currentPlan];
    };

    [$server1, $plan1] = $makeServerWithPlan('Alpha');
    [$server2, $plan2] = $makeServerWithPlan('Beta');

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $server1->id)
        ->call('toggleServer', $server2->id)
        ->call('togglePlanDiff', $plan2->id)
        // Beta's diff is expanded — its toggle flipped to the collapse label.
        ->assertSee('Show fewer changes')
        // Alpha's diff is still capped — its expander still shows the full count.
        ->assertSee('Show all 6 changes');
});

test('plan with previous but zero changes shows "No changes since the last run" notice', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'generated_at' => now()->subDay(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Same reason',
    ]);

    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'total_size_bytes' => 10737418240,
        'required_size_bytes' => 10737418240,
        'generated_at' => now(),
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Same reason',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertSee('What changed since the last run')
        ->assertSee('data-test="plan-diff-no-changes"', false)
        ->assertSee('No changes since the last run');
});

test('unknown trend renders counts newest to oldest', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $item1 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown1', '/unknown1')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);
    $item2 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown2', '/unknown2')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 2147483648]);
    $item3 = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_unknown3', '/unknown3')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 536870912]);

    // Plan 1 (oldest): 2 ASK items
    $plan1 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'generated_at' => now()->subDays(2),
        'unknown_size_bytes' => 3221225472,
    ]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item1, 'storageItem')->ask()->create(['size_bytes' => 1073741824]);
    BackupPlanItem::factory()->for($plan1, 'plan')->for($item2, 'storageItem')->ask()->create(['size_bytes' => 2147483648]);

    // Plan 2: 1 ASK item
    $plan2 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $plan1->id,
        'generated_at' => now()->subDay(),
        'unknown_size_bytes' => 536870912,
    ]);
    BackupPlanItem::factory()->for($plan2, 'plan')->for($item3, 'storageItem')->ask()->create(['size_bytes' => 536870912]);

    // Plan 3 (newest): 0 ASK items
    $plan3 = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $plan2->id,
        'generated_at' => now(),
        'unknown_size_bytes' => 0,
    ]);
    // No ASK items in plan3

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="unknown-trend"', false)
        ->assertSee('UNKNOWN paths over recent runs')
        // Newest first: plan3 (0), plan2 (1), plan1 (2)
        ->assertSee('0 paths · 0 B')
        ->assertSee('1 paths · 512 MB')
        ->assertSee('2 paths · 3 GB');
});

test('user cannot see another user\'s plan diff', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);
    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $previousPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'generated_at' => now()->subDay(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $previousPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Old reason',
    ]);

    $currentPlan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'previous_plan_id' => $previousPlan->id,
        'generated_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $currentPlan->id,
        'storage_item_id' => $configItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'New reason',
    ]);

    // Other user's server with plans
    $otherApp = Application::factory()->create([
        'server_id' => $otherServer->id,
        'name' => 'Other App',
    ]);
    $otherItem = StorageItem::factory()->forApplication($otherApp, 'other_data', '/data')
        ->create(['server_id' => $otherServer->id, 'size_bytes' => 10737418240]);

    $otherPreviousPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'generated_at' => now()->subDay(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $otherPreviousPlan->id,
        'storage_item_id' => $otherItem->id,
        'policy' => Policy::REQUIRED,
        'included' => true,
        'size_bytes' => 10737418240,
        'reason' => 'Other old',
    ]);
    $otherCurrentPlan = BackupPlan::factory()->create([
        'server_id' => $otherServer->id,
        'previous_plan_id' => $otherPreviousPlan->id,
        'generated_at' => now(),
    ]);
    BackupPlanItem::factory()->create([
        'plan_id' => $otherCurrentPlan->id,
        'storage_item_id' => $otherItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'Other new',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="plan-diff-'.$this->server->id.'"', false)
        ->assertDontSee('data-test="plan-diff-'.$otherServer->id.'"', false);
});

test('server accordion: all server sections collapsed by default', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Beta Server']);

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

    $this->actingAs($this->user)
        ->get(route('plans.index'))
        ->assertOk()
        ->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false)
        ->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertDontSee('App2', false)
        ->assertDontSee('/data2', false);
});

test('server accordion: clicking a server header opens it while others stay closed', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Beta Server']);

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

    $component = Livewire::test('pages::plans.index');

    // Click second server header
    $component->call('toggleServer', $server2->id);

    // Second server now expanded
    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertSee('App2')
        ->assertSee('/data2');

    // First server now collapsed
    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false);
});

test('accordion header server name is plain text, not a servers.show link', function (): void {
    Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha Server']);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::plans.index')->html();

    expect($html)->toContain('Alpha Server');
    expect(preg_match('/<a\b[^>]*>\s*Alpha Server\s*<\/a>/', $html))->toBe(0);
});

test('accordion header renders an explicit open-server affordance', function (): void {
    $server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha Server']);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSeeHtml('data-test="server-toggle-'.$server->id.'"', false)
        ->assertSeeHtml('data-test="open-server-'.$server->id.'"', false);
});

test('server accordion: sections open and close independently', function (): void {
    $server1 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Alpha Server']);
    $server2 = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Beta Server']);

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

    $component = Livewire::test('pages::plans.index');

    // Open both servers independently — each toggle only affects its own section
    $component->call('toggleServer', $server1->id);
    $component->call('toggleServer', $server2->id);

    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertSee('App1')
        ->assertSee('/data1')
        ->assertSee('App2')
        ->assertSee('/data2');

    // Close server1 — server2 must remain open
    $component->call('toggleServer', $server1->id);

    $component->assertSeeHtml('data-test="server-section-'.$server1->id.'"', false)
        ->assertDontSee('App1', false)
        ->assertDontSee('/data1', false);

    $component->assertSeeHtml('data-test="server-section-'.$server2->id.'"', false)
        ->assertSee('App2')
        ->assertSee('/data2');
});

test('planless server with pending status shows Not scanned badge in header', function (): void {
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Pending Server',
        'connection_status' => ServerConnectionStatus::PENDING,
    ]);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::plans.index')->html();

    expect($html)->toContain('data-test="server-plan-status-'.$server->id.'"');
    expect(preg_match('/data-test="server-plan-status-'.$server->id.'"[^>]*>\s*Not scanned/s', $html))->toBe(1);
});

test('planless server with failed status shows Scan failed badge in header', function (): void {
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Failed Server',
        'connection_status' => ServerConnectionStatus::FAILED,
    ]);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::plans.index')->html();

    expect($html)->toContain('data-test="server-plan-status-'.$server->id.'"');
    expect(preg_match('/data-test="server-plan-status-'.$server->id.'"[^>]*>\s*Scan failed/s', $html))->toBe(1);
});

test('planless server with connected status shows No plan badge in header', function (): void {
    $server = Server::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Connected Server',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::plans.index')->html();

    expect($html)->toContain('data-test="server-plan-status-'.$server->id.'"');
    expect(preg_match('/data-test="server-plan-status-'.$server->id.'"[^>]*>\s*No plan/s', $html))->toBe(1);
});

test('server with a plan renders no plan status badge', function (): void {
    $server = $this->server;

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

    $html = Livewire::test('pages::plans.index')->html();

    expect($html)->not->toContain('data-test="server-plan-status-'.$server->id.'"');
});

test('shared-mount and covered-by-parent items render honesty annotations and split the Excluded card', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    // Shared mount owned by one of the account's servers (GF-17c EXCLUDE path).
    $sharedItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_shared', '/mnt/tank/photos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    // Nested child under an included parent — bucketed EXCLUDE by the builder
    // even though its own policy resolves to REQUIRED (BackupPlanBuilderTest).
    $coveredItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_child', '/srv/data/db')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 5368709120]);

    // Plain rule exclusion.
    $ruleItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_cache', '/cache')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    // Shared mount whose source host is not a Stratum server — ASK policy, so
    // it must NOT be counted into the Excluded card's shared bucket.
    $unownedSharedItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_stranger', '/mnt/stranger/photos')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 3221225472]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'total_size_bytes' => 20401094656,
        'required_size_bytes' => 0,
        'excluded_size_bytes' => 17179869184,
        'review_size_bytes' => 0,
        'unknown_size_bytes' => 3221225472,
    ]);

    $sharedPlanItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $sharedItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 10737418240,
        'reason' => 'Jellyfin /mnt/tank/photos — PERSISTENT / EXPLICIT — EXPLICIT via personal correction: '
            .'persistent, originally unknown — shared from home-nas, backed up at owner',
    ]);

    $coveredPlanItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $coveredItem->id,
        'policy' => Policy::REQUIRED,
        'included' => false,
        'size_bytes' => 5368709120,
        'reason' => 'Jellyfin /srv/data/db — PERSISTENT / CONFIDENT — CONFIDENT via curated rule: '
            .'jellyfin:/srv/data/db — covered by parent /srv/data',
    ]);

    $rulePlanItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $ruleItem->id,
        'policy' => Policy::EXCLUDE,
        'included' => false,
        'size_bytes' => 1073741824,
        'reason' => 'Jellyfin /cache — DERIVED / CONFIDENT — CONFIDENT via curated rule: jellyfin:/cache',
    ]);

    $unownedPlanItem = BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $unownedSharedItem->id,
        'policy' => Policy::ASK,
        'included' => false,
        'size_bytes' => 3221225472,
        'reason' => 'Jellyfin /mnt/stranger/photos — PERSISTENT / EXPLICIT — EXPLICIT via personal correction: '
            .'persistent, originally unknown — shared from stranger-nas, source is not a Stratum server',
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id);

    // Item-row annotations (both kinds, for every row whose reason says so).
    $component
        ->assertSee('data-test="shared-row-'.$sharedPlanItem->id.'"', false)
        ->assertSee('data-test="covered-row-'.$coveredPlanItem->id.'"', false)
        ->assertSee('data-test="shared-row-'.$unownedPlanItem->id.'"', false)
        ->assertDontSee('data-test="shared-row-'.$rulePlanItem->id.'"', false)
        ->assertDontSee('data-test="covered-row-'.$rulePlanItem->id.'"', false);

    // Excluded card is split into its three buckets.
    $component
        ->assertSee('Excluded')
        ->assertSee('data-test="excluded-shared"', false)
        ->assertSee('data-test="excluded-covered"', false)
        ->assertSee('data-test="excluded-rule"', false);

    $html = $component->html();

    $sizeOf = function (string $html, string $dataTest): ?string {
        $pattern = '/data-test="'.$dataTest.'".*?(\d[\d.]*\s(?:B|KB|MB|GB|TB|PB))/s';

        return preg_match($pattern, $html, $matches) === 1 ? $matches[1] : null;
    };

    // Shared bucket holds ONLY the owned shared mount: the ASK shared item
    // (10 GB + 3 GB would read 13 GB) must not leak in.
    expect($sizeOf($html, 'excluded-shared'))->toBe('10 GB')
        // Covered-by-parent is bucketed EXCLUDE by the builder regardless of
        // the item's own policy, so it must appear here (5 GB, not 0 B).
        ->and($sizeOf($html, 'excluded-covered'))->toBe('5 GB')
        ->and($sizeOf($html, 'excluded-rule'))->toBe('1 GB');
});
