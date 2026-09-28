<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

/**
 * Feature tests for the latest-run FAILED callout on the Plans page (GF-25d).
 *
 * Only a FAILED run row is seeded per test, and always with a non-null
 * `started_at`: `latestBackup()` sorts by `started_at` and a QUEUED row leaves
 * it NULL, so a QUEUED sibling would make "latest" engine-dependent
 * (Postgres NULLS FIRST on DESC, sqlite last).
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

it('shows a danger callout with the manifest error tail when the latest run failed', function (): void {
    $this->actingAs($this->user);

    $errorTail = 'Fatal: unable to open config file: /srv/restic/repo.conf — wrong password or missing repository';

    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => ['error' => $errorTail],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="last-run-failed"', false)
        ->assertSee('data-test="last-run-failed-at"', false)
        ->assertSee('data-test="last-run-failed-error"', false)
        ->assertSee('data-test="last-run-failed-history-link"', false)
        ->assertSee('latest backup run FAILED')
        ->assertSee($errorTail)
        ->assertSee('View run history')
        ->assertSee(route('backups.destinations', ['tab' => 'history']), false);
});

it('links the failed callout at a history-tab deep link that renders the history panel', function (): void {
    $this->actingAs($this->user);

    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => ['error' => 'restic: fatal: repository master key and config file are required'],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee(route('backups.destinations', ['tab' => 'history']), false);

    // The deep link itself has to land on Run History, not on Destinations —
    // a link to the page with the wrong tab active is GF-25a's lesson repeating.
    $this->get(route('backups.destinations', ['tab' => 'history']))
        ->assertOk()
        ->assertSee('Run a backup to see history here.')
        ->assertDontSee('Add Destination');
});

it('falls back to a placeholder when the failed run recorded no error', function (): void {
    $this->actingAs($this->user);

    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => null,
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertSee('data-test="last-run-failed"', false)
        ->assertSee('No error details were recorded for this run.');
});

it('does not show the failed callout when the latest run completed', function (): void {
    $this->actingAs($this->user);

    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => ['error' => 'a stale error left over from an earlier run'],
    ]);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('data-test="last-run-failed"', false)
        ->assertDontSee('latest backup run FAILED');
});

it('does not show the failed callout when the plan has no runs', function (): void {
    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->call('toggleServer', $this->server->id)
        ->assertDontSee('data-test="last-run-failed"', false);
});
