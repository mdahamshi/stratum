<?php

use App\Models\Server;
use App\Models\User;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('dashboard renders top bar with a Dashboard current crumb', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertSee('data-test="top-bar"', false);
    $response->assertSee('Dashboard');
    $response->assertSee('aria-current="page"', false);
    $response->assertSee('data-test="top-bar" class="flex items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-midnight-navy [grid-area:header] print:hidden"', false);
});

test('servers show renders Servers link and server name as aria-current crumb', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $response = $this->get(route('servers.show', $server));

    $response->assertOk();
    $response->assertSee('data-test="top-bar"', false);
    $response->assertSee('Servers');
    $response->assertSee($server->name);
    $response->assertSee('aria-current="page"', false);
});

test('breadcrumbs shrink and ellipsize on narrow viewports', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $response = $this->get(route('servers.show', $server));

    $response->assertOk();
    $response->assertSee('min-w-0 [&>*]:min-w-0', false);
    $response->assertSee('[&>*>a]:truncate', false);
    $response->assertSee('[&>*>div]:truncate', false);
});

test('top bar carries user menu button and logout button', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertSee('data-test="user-menu-button"', false);
    $response->assertSee('data-test="logout-button"', false);
});

test('no sidebar menu button remains anywhere', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertOk();
    $response->assertDontSee('data-test="sidebar-menu-button"', false);
});

test('top bar and main content share a content-area wrapper excluding the sidebar', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();

    $html = $response->getContent();

    $xpath = tableDom($html);

    $topBars = $xpath->query('//*[@data-test="top-bar"]');
    expect($topBars->length)->toBeGreaterThan(0);

    $mains = $xpath->query('//*[@data-flux-main]');
    expect($mains->length)->toBeGreaterThan(0);

    $topBar = $topBars->item(0);
    $main = $mains->item(0);

    expect($topBar->parentNode)->toBe($main->parentNode);

    $sidebars = $xpath->query('.//ui-sidebar', $topBar->parentNode);
    expect($sidebars->length)->toBe(0);
});

test('every named page route renders exactly one breadcrumbs container', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server', 'hostname' => 'test.example.com']);

    $calculator = app(RecoveryScoreCalculator::class);
    $cadence = app(VerificationCadence::class);
    $builder = new ReportSnapshotBuilder($calculator, $cadence);
    $report = $builder->build($server);

    $routes = [
        ['name' => 'dashboard', 'params' => []],
        ['name' => 'activity.index', 'params' => []],
        ['name' => 'servers.index', 'params' => []],
        ['name' => 'servers.show', 'params' => ['server' => $server]],
        ['name' => 'servers.create', 'params' => []],
        ['name' => 'servers.edit', 'params' => ['server' => $server]],
        ['name' => 'servers.verification', 'params' => ['server' => $server]],
        ['name' => 'servers.plan', 'params' => ['server' => $server]],
        ['name' => 'servers.migrate', 'params' => ['server' => $server]],
        ['name' => 'servers.report', 'params' => ['server' => $server, 'report' => $report]],
        ['name' => 'alerts.index', 'params' => []],
        ['name' => 'plans.index', 'params' => []],
        ['name' => 'classifications.index', 'params' => []],
        ['name' => 'metrics.index', 'params' => []],
        ['name' => 'backups.destinations', 'params' => []],
        ['name' => 'restores.create', 'params' => []],
        ['name' => 'profile.edit', 'params' => []],
        ['name' => 'ssh-keys.index', 'params' => []],
        ['name' => 'audit-log.index', 'params' => []],
    ];

    foreach ($routes as $case) {
        $request = $this->actingAs($user);

        if ($case['name'] === 'audit-log.index') {
            $request = $request->withSession(['auth.password_confirmed_at' => time()]);
        }

        $response = $request->get(route($case['name'], $case['params']));
        $response->assertOk();

        $html = $response->getContent();

        $xpath = tableDom($html);

        $breadcrumbs = $xpath->query('//*[@data-flux-breadcrumbs]');
        expect($breadcrumbs->length)->toBe(1, "route {$case['name']}");
    }
});
