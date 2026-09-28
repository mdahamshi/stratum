<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
