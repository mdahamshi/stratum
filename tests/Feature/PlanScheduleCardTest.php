<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Feature tests for the schedule card on the Plans page.
 */
beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->plan = BackupPlan::factory()->create([
        'server_id' => $this->server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
        'schedule_enabled' => true,
        'schedule_cron' => '0 2 * * *',
        'schedule_timezone' => null,
    ]);
});

it('renders the schedule card with defaults', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Schedule')
        ->assertSee('0 2 * * *')
        ->assertSee('Scheduled backups are active');
});

it('persists a schedule_enabled toggle via updatePlanSchedule', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_enabled', false)
        ->assertOk();

    expect($this->plan->refresh()->schedule_enabled)->toBeFalse();
});

it('persists a schedule_cron change via updatePlanSchedule', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_cron', '0 3 * * *')
        ->assertOk();

    expect($this->plan->refresh()->schedule_cron)->toBe('0 3 * * *');
});

it('rejects an invalid cron expression with an error and no persistence', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_cron', 'not-valid')
        ->assertHasErrors('plan.schedule_cron');

    expect($this->plan->refresh()->schedule_cron)->toBe('0 2 * * *');
});

it('allows clearing the cron only when disabled', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_enabled', false)
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_cron', '')
        ->assertHasNoErrors('plan.schedule_cron');

    expect($this->plan->refresh()->schedule_cron)->toBe('');
});

it('persists a timezone change via updatePlanSchedule', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_timezone', 'Europe/Berlin')
        ->assertOk();

    expect($this->plan->refresh()->schedule_timezone)->toBe('Europe/Berlin');
});

it('rejects non-schedule fields — they are not writable via updatePlanSchedule', function (string $field, mixed $value): void {
    $this->actingAs($this->user);

    $before = $this->plan->only(['finalized_at', 'blocked_reason', 'server_id', 'schedule_enabled', 'schedule_cron', 'schedule_timezone']);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, $field, $value)
        ->assertOk();

    expect($this->plan->refresh()->only(array_keys($before)))->toEqual($before);
})->with([
    'finalized_at mass-assignment' => ['finalized_at', now()],
    'blocked_reason clearing' => ['blocked_reason', null],
    'server re-parenting' => ['server_id', 999999],
    'name overwrite' => ['name', 'forged'],
]);

it('rejects an invalid timezone with an error and no persistence', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_timezone', 'il')
        ->assertHasErrors('plan.schedule_timezone');

    expect($this->plan->refresh()->schedule_timezone)->toBeNull();
});

it('allows clearing the timezone to inherit the app timezone', function (): void {
    $this->plan->update(['schedule_timezone' => 'Europe/Berlin']);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_timezone', '')
        ->assertHasNoErrors('plan.schedule_timezone');

    expect($this->plan->refresh()->schedule_timezone)->toBe('');
});

it('shows an invalid-timezone warning with a reset action when a stored timezone is not recognized', function (): void {
    $this->plan->update(['schedule_timezone' => 'il']);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('Schedule timezone "il" is not recognized')
        ->assertSee('Use app timezone (UTC)');
});

it('does not allow updating another user\'s plan schedule', function (): void {
    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $otherPlan = BackupPlan::factory()->create(['server_id' => $otherServer->id]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $otherPlan->id, 'schedule_enabled', false)
        ->assertForbidden();

    expect($otherPlan->refresh()->schedule_enabled)->toBeTrue();
});

// Tests for skipped database dumps warning
it('does not show skipped db dumps warning when latest backup has no manifest', function (): void {
    $this->actingAs($this->user);

    // Create a backup with no manifest
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => null,
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('This plan\'s latest backup skipped');
});

it('does not show skipped db dumps warning when latest backup has empty db_dumps', function (): void {
    $this->actingAs($this->user);

    // Create a backup with empty db_dumps
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => ['db_dumps' => []],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('This plan\'s latest backup skipped');
});

it('does not show skipped db dumps warning when latest backup has successful db_dumps', function (): void {
    $this->actingAs($this->user);

    // Create a backup with successful db_dumps
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                [
                    'slug' => 'postgres-db',
                    'engine' => 'postgres',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/postgres-db.dump',
                ],
                [
                    'slug' => 'mysql-db',
                    'engine' => 'mysql',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/mysql-db.dump',
                ],
            ],
        ],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('This plan\'s latest backup skipped');
});

it('shows skipped db dumps warning when latest backup has skipped db_dumps', function (): void {
    $this->actingAs($this->user);

    // Create a backup with skipped db_dumps
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                [
                    'slug' => 'postgres-db',
                    'engine' => 'postgres',
                    'status' => 'skipped',
                    'reason' => 'No derivable credentials or container on non-default network',
                ],
                [
                    'slug' => 'mysql-db',
                    'engine' => 'mysql',
                    'status' => 'ok',
                    'dump_path' => '/var/tmp/stratum/1/1/dumps/mysql-db.dump',
                ],
                [
                    'slug' => 'mongo-db',
                    'engine' => 'mariadb',
                    'status' => 'skipped',
                    'reason' => 'Container not found',
                ],
            ],
        ],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('This plan\'s latest backup skipped')
        ->assertSee('2 database dump(s)')
        ->assertSee('postgres-db')
        ->assertSee('mongo-db')
        ->assertSee('No derivable credentials or container on non-default network')
        ->assertSee('Container not found');
});

it('does not show skipped db dumps warning when plan has no runs', function (): void {
    $this->actingAs($this->user);

    // No backups created for this plan

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('This plan\'s latest backup skipped');
});

it('shows overflow warning with correct wording when latest backup has more than 5 skipped db_dumps', function (): void {
    $this->actingAs($this->user);

    $skippedSlugs = ['db1', 'db2', 'db3', 'db4', 'db5', 'db6'];
    $dbDumps = collect($skippedSlugs)->map(fn ($slug) => [
        'slug' => $slug,
        'engine' => 'postgres',
        'status' => 'skipped',
        'reason' => 'Container not found',
    ])->toArray();

    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => ['db_dumps' => $dbDumps],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('This plan\'s latest backup skipped')
        ->assertSee('6 database dump(s)')
        ->assertSee('… +1 more')
        ->assertSee('And 3 more...')
        ->assertSee('db1')
        ->assertSee('db5')
        ->assertDontSee('db6');
});

// Tests for schedule-enable gate (GF-23b)
it('does not enable schedule when server has no resolvable preferred destination', function (): void {
    $this->actingAs($this->user);

    // Ensure server has no preferred backup destination set
    $this->server->update(['preferred_backup_destination_id' => null]);

    // Force schedule_enabled to false first so the gate can be tested
    $this->plan->update(['schedule_enabled' => false]);

    Livewire::test('pages::plans.index')
        ->call('updatePlanSchedule', $this->plan->id, 'schedule_enabled', true)
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'error')
        ->assertDontSee('Scheduled backups are active');

    expect($this->plan->refresh()->schedule_enabled)->toBeFalse();
});

it('shows blocked schedule banner for finalized plan with schedule enabled but no resolvable destination', function (): void {
    $this->actingAs($this->user);

    // Ensure server has no preferred backup destination set
    $this->server->update(['preferred_backup_destination_id' => null]);

    // Ensure plan is finalized and schedule is enabled
    $this->plan->update([
        'finalized_at' => now(),
        'schedule_enabled' => true,
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee(__('schedule armed but runs will skip — no preferred destination'))
        ->assertSee(__('Edit server settings'))
        ->assertSee(route('servers.show', $this->server));
});

it('still finalizes a plan when server has no resolvable destination', function (): void {
    $this->actingAs($this->user);

    // Ensure server has no preferred backup destination set
    $this->server->update(['preferred_backup_destination_id' => null]);

    // Ensure plan is not finalized, has no ASK items (can be finalized),
    // schedule is enabled
    $this->plan->update([
        'finalized_at' => null,
        'schedule_enabled' => true,
        'blocked_reason' => null,
    ]);

    // Finalization should still succeed despite no resolvable destination
    Livewire::test('pages::plans.index')
        ->call('finalize', $this->plan->id)
        ->assertOk();

    // After finalization, the plan should be finalized (finalized_at set)
    expect($this->plan->fresh()->finalized_at)->not()->toBeNull();
});

it('does not lazily re-query backup_destinations per plan when rendering the plans page', function (): void {
    // AUD-11-05: the servers() loader must eager-load preferredBackupDestination
    // so that resolvablePreferredDestination() on each plan's server reuses
    // the loaded relation instead of issuing a fresh query per plan.
    $this->actingAs($this->user);

    // Create multiple servers and plans to expose N+1
    $servers = Server::factory()->count(3)->create(['user_id' => $this->user->id]);
    $plans = [];
    foreach ($servers as $server) {
        $plans[] = BackupPlan::factory()->create([
            'server_id' => $server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'schedule_enabled' => true,
            'schedule_cron' => '0 2 * * *',
            'schedule_timezone' => null,
        ]);
    }

    // Create a backup destination and set it as preferred for all servers
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Test Destination',
        'driver' => 'local',
    ]);
    foreach ($servers as $server) {
        $server->update(['preferred_backup_destination_id' => $destination->id]);
    }

    DB::enableQueryLog();

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $servers[0]->id)
        ->assertSee('Schedule')
        ->assertSee('Scheduled backups are active');

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Filter for queries against backup_destinations that look up by id (singleton pattern)
    $singletonDestinationQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "backup_destinations"')
            && str_contains($query['query'], '"backup_destinations"."id" = '),
    ));

    // Filter for batched IN queries
    $batchedDestinationQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'from "backup_destinations"')
            && str_contains($query['query'], '"backup_destinations"."id" in '),
    ));

    // The eager load should issue batched IN queries, NOT singleton queries
    // Singleton queries indicate N+1 lazy loading
    expect(count($singletonDestinationQueries))->toBe(0)
        ->and(count($batchedDestinationQueries))->toBeGreaterThan(0);
});
