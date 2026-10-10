<?php

use App\Models\DailyMetricSnapshot;
use App\Models\Server;
use App\Models\User;

test('guests are redirected to login when visiting metrics', function (): void {
    $this->get(route('metrics.index'))->assertRedirect(route('login'));
});

test('an authenticated user can view their own metrics with snapshots', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Web Host', 'hostname' => 'web.example.com']);

    // Create 3 daily snapshots for trend data
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDays(2)->startOfDay(),
        'classified_items' => 100,
        'unknown_items' => 5,
        'unknown_bytes' => 1024 * 1024 * 10, // 10 MB
        'included_bytes' => 1024 * 1024 * 1024 * 5, // 5 GB
        'excluded_bytes' => 1024 * 1024 * 1024, // 1 GB
        'restores_total' => 2,
        'restores_failed' => 0,
        'verification_runs_total' => 3,
        'verification_runs_failed' => 0,
    ]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDay()->startOfDay(),
        'classified_items' => 110,
        'unknown_items' => 3,
        'unknown_bytes' => 1024 * 1024 * 5, // 5 MB
        'included_bytes' => 1024 * 1024 * 1024 * 6, // 6 GB
        'excluded_bytes' => 1024 * 1024 * 1024 * 2, // 2 GB
        'restores_total' => 1,
        'restores_failed' => 0,
        'verification_runs_total' => 2,
        'verification_runs_failed' => 1,
    ]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->startOfDay(),
        'classified_items' => 120,
        'unknown_items' => 2,
        'unknown_bytes' => 1024 * 1024 * 2, // 2 MB
        'included_bytes' => 1024 * 1024 * 1024 * 7, // 7 GB
        'excluded_bytes' => 1024 * 1024 * 1024 * 3, // 3 GB
        'restores_total' => 3,
        'restores_failed' => 1,
        'verification_runs_total' => 4,
        'verification_runs_failed' => 0,
    ]);

    $this->actingAs($user);

    $this->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('Metrics')
        ->assertSee('Web Host')
        ->assertSee('web.example.com')
        // UNKNOWN rate trend - 3 data points should render sparkline
        ->assertSee('UNKNOWN Rate Trend')
        // Backup size reduction - 3 GB excluded of 10 GB total = 30%
        ->assertSee('Backup Size Reduction')
        ->assertSee('30%')
        // Restore success rate - latest snapshot: 2 successful out of 3 total = 66.7%
        ->assertSee('Restore Success Rate')
        ->assertSee('66.7%')
        // Verified-restore pass rate - latest snapshot: 4 passed out of 4 total = 100%
        ->assertSee('Verified-Restore Pass Rate')
        ->assertSee('100%')
        // Byte values formatted via ByteSize
        ->assertSee('3 GB')
        ->assertSee('10 GB');
});

test('a user cannot see another user server metrics', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $server = Server::factory()->create(['user_id' => $owner->id, 'name' => 'Owner Server']);
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 100,
        'unknown_items' => 5,
    ]);

    $this->actingAs($other)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertDontSee('Owner Server');
});

test('the page shows an empty state when the user has no snapshots', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('No metrics yet')
        ->assertSee('Daily metric snapshots are collected automatically');
});

test('the page shows an empty state when the user owns servers but has no snapshots', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['user_id' => $user->id, 'name' => 'My Server']);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('No metrics yet')
        ->assertDontSee('My Server');
});

test('unknown rate trend sparkline only renders when there are at least 2 snapshots', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);

    // Only 1 snapshot - should render placeholder container
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 100,
        'unknown_items' => 5,
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('Test Server')
        // With only 1 data point, the sparkline shows placeholder container (not bare em-dash)
        ->assertSee('w-full h-full flex items-center justify-center text-zinc-400 dark:text-zinc-500 text-xs', false);

    // Add second snapshot with classified_items > 0 (2 non-null points) - should render polyline
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDay()->startOfDay(),
        'classified_items' => 110,
        'unknown_items' => 3,
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('Test Server')
        // With >=2 non-null data points, the sparkline renders a polyline
        ->assertSee('<polyline', false);
});

test('unknown rate trend sparkline with equal float values renders polyline', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);

    // Two snapshots with identical unknown-item ratios produce equal floats in unknownRateTrend
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDays(2)->startOfDay(),
        'classified_items' => 100,
        'unknown_items' => 5,
        'unknown_bytes' => 1024 * 1024 * 10,
        'included_bytes' => 1024 * 1024 * 1024 * 5,
        'excluded_bytes' => 1024 * 1024 * 1024,
        'restores_total' => 2,
        'restores_failed' => 0,
        'verification_runs_total' => 3,
        'verification_runs_failed' => 0,
    ]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDay()->startOfDay(),
        'classified_items' => 100,
        'unknown_items' => 5,
        'unknown_bytes' => 1024 * 1024 * 10,
        'included_bytes' => 1024 * 1024 * 1024 * 5,
        'excluded_bytes' => 1024 * 1024 * 1024,
        'restores_total' => 2,
        'restores_failed' => 0,
        'verification_runs_total' => 3,
        'verification_runs_failed' => 0,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('metrics.index'));
    $response->assertOk();
    $response->assertSee('polyline');
});

test('unknown rate trend sparkline shows placeholder when 2 snapshots but one has classified_items = 0', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server']);

    // First snapshot with classified_items = 0 -> unknownRate returns null
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'recorded_at' => now()->subDay()->startOfDay(),
        'classified_items' => 0,
        'unknown_items' => 0,
    ]);

    // Second snapshot with classified_items > 0 -> unknownRate returns a float
    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 110,
        'unknown_items' => 3,
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('Test Server')
        // Only 1 non-null point (the other is null), so placeholder renders
        ->assertSee('w-full h-full flex items-center justify-center text-zinc-400 dark:text-zinc-500 text-xs', false);
});

test('restore success rate shows no restores recorded when total is zero', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 100,
        'unknown_items' => 5,
        'restores_total' => 0,
        'restores_failed' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('No restores recorded');
});

test('verification pass rate shows no verifications recorded when total is zero', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 100,
        'unknown_items' => 5,
        'verification_runs_total' => 0,
        'verification_runs_failed' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('No verifications recorded');
});

test('byte values render via ByteSize human format', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    DailyMetricSnapshot::factory()->create([
        'server_id' => $server->id,
        'classified_items' => 100,
        'unknown_items' => 5,
        'unknown_bytes' => 1536 * 1024 * 1024, // 1.5 GB
        'included_bytes' => 1024 * 1024 * 1024 * 5, // 5 GB
        'excluded_bytes' => 1024 * 1024 * 1024 * 2, // 2 GB
    ]);

    $this->actingAs($user)
        ->get(route('metrics.index'))
        ->assertOk()
        ->assertSee('1.5 GB')
        ->assertSee('2 GB')
        ->assertSee('7 GB'); // 5 + 2 = 7 GB total
});

test('metrics navigation item appears in sidebar', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Metrics', false);
});
