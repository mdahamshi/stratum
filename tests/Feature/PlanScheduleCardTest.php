<?php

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
