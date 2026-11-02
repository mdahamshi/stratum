<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Feature tests for the latestBackup ordering on the Plans page (GF-28a).
 *
 * The latestBackup computed property must use 'started_at desc nulls last, id desc'
 * so that a QUEUED run (NULL started_at) never sorts as "latest" on Postgres
 * (where NULLS FIRST is the default on DESC). This test asserts the SQL contains
 * the nulls-last clause (falsifiable on sqlite) and that a QUEUED sibling does
 * not win over a completed run.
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

it('generates SQL with nulls last ordering for latestBackup', function (): void {
    $this->actingAs($this->user);

    // Create a backup so the query actually executes
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => ['snapshot' => ['snapshot_id' => 'abc123']],
    ]);

    // Enable query log to capture the actual query executed by latestBackup
    DB::enableQueryLog();

    // Render the component, which calls latestBackup for the plan
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertOk();

    // Get the executed queries
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Find the backups query with ordering (SQLite uses double quotes, not backticks)
    // The runningBackup query also touches "backups" with ORDER BY, but lacks the
    // nulls-last clause and filters via EXISTS subqueries. The latestBackup query
    // uses "plan_id" = ? directly and includes "started_at desc nulls last".
    $capturedSql = null;
    // Prefer the latestBackup query, which filters by "plan_id" = ? directly,
    // so the in-flight backups query (which also carries the nulls-last clause
    // after the prefer-RUNNING ordering change) does not shadow it.
    foreach ($queries as $query) {
        $sql = $query['query'];
        if (str_contains($sql, '"backups"') && str_contains($sql, 'order by') && str_contains($sql, '"plan_id" = ?')) {
            $capturedSql = $sql;
            break;
        }
    }
    if ($capturedSql === null) {
        foreach ($queries as $query) {
            $sql = $query['query'];
            if (str_contains($sql, '"backups"') && str_contains($sql, 'order by') && str_contains($sql, 'started_at desc nulls last')) {
                $capturedSql = $sql;
                break;
            }
        }
    }

    // Assert the captured SQL contains the nulls-last clause
    expect($capturedSql)->not->toBeNull();
    expect($capturedSql)->toContain('nulls last');
    expect($capturedSql)->toContain('id desc');
});

it('picks the COMPLETED run (with skipped dumps) over a QUEUED run', function (): void {
    $this->actingAs($this->user);

    // Create a COMPLETED backup WITH skipped db_dumps (observable output)
    $completedWithSkipped = Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => [
            'snapshot' => ['snapshot_id' => 'completed123'],
            'db_dumps' => [
                ['slug' => 'db1', 'status' => 'skipped', 'reason' => 'no creds'],
                ['slug' => 'db2', 'status' => 'completed'],
            ],
        ],
    ]);

    // Create a QUEUED backup (NULL started_at) that would sort first on Postgres without nulls last
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // The latestBackup should return the COMPLETED backup (with skipped dumps),
    // not the QUEUED one, because of the nulls-last ordering.
    // This is observable: the skippedDbDumps callout should appear.
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('This plan\'s latest backup skipped')
        ->assertSee('db1')
        ->assertSee('no creds');
});

it('picks the higher-ID QUEUED run when all runs are QUEUED (tiebreaker)', function (): void {
    $this->actingAs($this->user);

    // Both QUEUED runs share started_at = NULL, so only the id desc tiebreaker
    // can decide the winner. Give each run a distinct skipped-dump slug so the
    // selected run is observable in the rendered latest-backup callout.
    $lowerId = Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'snapshot' => null,
            'db_dumps' => [['slug' => 'lower-id-queued', 'status' => 'skipped', 'reason' => 'loser']],
        ],
    ]);

    $higherId = Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => [
            'snapshot' => null,
            'db_dumps' => [['slug' => 'higher-id-queued', 'status' => 'skipped', 'reason' => 'winner']],
        ],
    ]);

    expect($higherId->id)->toBeGreaterThan($lowerId->id);

    // The higher-ID run must win, observable as its skipped dump on the page.
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('higher-id-queued')
        ->assertDontSee('lower-id-queued');
});

it('picks the most recent COMPLETED run (with skipped dumps) over older COMPLETED and QUEUED', function (): void {
    $this->actingAs($this->user);

    // Create an older COMPLETED backup WITHOUT skipped dumps
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subDays(2),
        'completed_at' => now()->subDays(2)->addMinutes(5),
        'manifest' => ['snapshot' => ['snapshot_id' => 'old123'], 'db_dumps' => []],
    ]);

    // Create a newer COMPLETED backup WITH skipped dumps (should be picked as latest)
    $newCompleted = Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => [
            'snapshot' => ['snapshot_id' => 'new456'],
            'db_dumps' => [
                ['slug' => 'new_db', 'status' => 'skipped', 'reason' => 'timeout'],
            ],
        ],
    ]);

    // Create a QUEUED backup (NULL started_at)
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // The latestBackup should return the newer COMPLETED backup (with skipped dumps),
    // observable via the skippedDbDumps callout showing 'new_db'.
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('This plan\'s latest backup skipped')
        ->assertSee('new_db')
        ->assertSee('timeout');
});

it('picks the FAILED run over a QUEUED run (lastRunFailure callout appears)', function (): void {
    $this->actingAs($this->user);

    // Create a FAILED backup (has started_at, so should win over NULL started_at)
    $failedBackup = Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => ['error' => 'connection refused', 'snapshot' => null],
    ]);

    // Create a QUEUED backup (NULL started_at) that would sort first on Postgres without nulls last
    Backup::factory()->create([
        'plan_id' => $this->plan->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // The latestBackup should return the FAILED backup,
    // observable via the lastRunFailure callout appearing.
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="last-run-failed"', false)
        ->assertSee('connection refused');
});
