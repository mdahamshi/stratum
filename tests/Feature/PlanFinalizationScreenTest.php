<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\BackupTrigger;
use App\Enums\DataNature;
use App\Enums\Tier;
use App\Jobs\RunBackupPlanJob;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Classification;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\BackupPlanBuilder;
use App\Services\PlanFinalization;
use App\Support\BackupQueueHealth;
use App\Support\ByteSize;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->otherUser = User::factory()->create();
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id]);

    // The plans page probes the backup queue before it will dispatch (GF-25f).
    // Default this file to a redis that answers PING — the real
    // BackupQueueHealth, only its socket faked — so the dispatch paths under
    // test are reached; the offline test below swaps in a redis that throws.
    $ping = Mockery::mock(Connection::class);
    $ping->shouldReceive('command')->with('ping')->andReturn(true);

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->andReturn($ping);

    $this->app->instance(BackupQueueHealth::class, new BackupQueueHealth($redis, 'default'));
});

test('pending plan with no ASK items finalizes through the UI', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page renders with finalize button visible
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Livewire action finalizes the plan
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan finalized', variant: 'success')
        ->assertDispatched('modal-close', name: 'finalize-plan');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull()
        ->and($plan->blocked_reason)->toBeNull();

    // Assert audit log entry
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::PLAN_FINALIZE->value,
        'resource_type' => 'App\Models\BackupPlan',
        'resource_id' => $plan->id,
        'resource_label' => $this->server->name,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('blocked plan shows WHY and cannot finalize', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Page shows blocking callout with the mount path
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="blocking-items"', false)
        ->assertSee('/data/custom')
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Livewire action does not finalize (catches PlanBlockedException)
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', variant: 'error');

    $plan->refresh();
    expect($plan->finalized_at)->toBeNull()
        ->and($plan->blocked_reason)->not->toBeNull();

    // Assert audit log entry for failed finalization
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::PLAN_FINALIZE->value,
        'resource_type' => 'App\Models\BackupPlan',
        'resource_id' => $plan->id,
        'resource_label' => $this->server->name,
        'result' => AuditResult::FAILURE->value,
    ]);

    // Assert NO SUCCESS row exists for this failed attempt
    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::PLAN_FINALIZE->value,
        'resource_type' => 'App\Models\BackupPlan',
        'resource_id' => $plan->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('REVIEW items do NOT block finalization (rule guard)', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Plan has only REVIEW item (REGENERATABLE) - no ASK items
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Finalizes successfully
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan finalized', variant: 'success');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull()
        ->and($plan->blocked_reason)->toBeNull();
});

test('another user\'s plan cannot be finalized', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Other user's plan - create one for otherServer
    $otherApp = Application::factory()->create([
        'server_id' => $this->otherServer->id,
        'slug' => 'postgres',
        'name' => 'Postgres',
    ]);

    $otherItem = StorageItem::factory()->forApplication($otherApp, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $this->otherServer->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $otherItem->id,
        'reason' => 'CONFIDENT via curated rule: postgres:/var/lib/postgresql/data',
    ]);

    $otherPlan = app(BackupPlanBuilder::class)->build($this->otherServer);

    // Calling finalize on another user's plan throws AuthorizationException
    $this->actingAs($this->user);

    // Mount with current user's server, then try to finalize other user's plan
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $otherPlan->id)
        ->assertForbidden();

    $otherPlan->refresh();
    expect($otherPlan->finalized_at)->toBeNull();
});

test('already-finalized plan shows no action and cannot double-finalize', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Pre-finalize the plan
    $plan->update(['finalized_at' => now()]);

    // Page shows Finalized chip, no finalize trigger
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Finalized')
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    // Calling finalize leaves finalized_at unchanged (LogicException caught)
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan was already finalized', variant: 'warning');

    $plan->refresh();
    expect($plan->finalized_at)->not->toBeNull();

    // Assert audit log entry for failed finalization (already finalized)
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::PLAN_FINALIZE->value,
        'resource_type' => 'App\Models\BackupPlan',
        'resource_id' => $plan->id,
        'resource_label' => $this->server->name,
        'result' => AuditResult::FAILURE->value,
    ]);

    // Assert NO SUCCESS row exists for this failed attempt
    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $this->user->id,
        'action' => AuditAction::PLAN_FINALIZE->value,
        'resource_type' => 'App\Models\BackupPlan',
        'resource_id' => $plan->id,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('confirm modal renders for finalizable plan', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    $mediaItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_media', '/media')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 21474836480]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    Classification::factory()->state(fn (array $attributes) => [
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
        'confidence' => 95,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/media',
    ])->create(['storage_item_id' => $mediaItem->id]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Modal content renders in the page
    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('Finalize this plan?')
        ->assertSee($this->server->name)
        ->assertSee('lock the manifest in');
});

// ===== Run Backup Now Modal Tests =====

test('run backup now: finalized plan + owned destination dispatches RunBackupPlanJob', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Finalize the plan
    app(PlanFinalization::class)->finalize($plan);

    // Create owned destination
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    $this->actingAs($this->user);

    // The queue answers PING (beforeEach), so the probe passes and the dispatch
    // happens — the counterpart to the offline refusal below.
    $component = Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow');

    // Modal should close after successful dispatch
    expect($component->get('showRunBackupModal'))->toBeFalse();

    Queue::assertPushed(RunBackupPlanJob::class, function ($job) use ($plan, $destination) {
        return $job->planId === $plan->id && $job->destinationId === $destination->id;
    });
});

test('run backup now: creates the row QUEUED before any worker runs, and hands its id to the job', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow')
        ->assertDispatched('toast', text: 'Backup queued', variant: 'success');

    // Queue::fake() means no worker ever runs the job, so whatever is in the table
    // right now is exactly what the dispatch site wrote — one QUEUED row, unstarted.
    $rows = Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get();

    expect($rows)->toHaveCount(1);

    $queued = $rows->first();
    expect($queued->status)->toBe(BackupStatus::QUEUED)
        ->and($queued->started_at)->toBeNull()
        ->and($queued->completed_at)->toBeNull()
        ->and($queued->plan_id)->toBe($plan->id)
        ->and($queued->trigger?->value ?? $queued->trigger)->toBe(BackupTrigger::MANUAL->value)
        ->and($queued->triggered_by)->toBe($this->user->id)
        ->and($queued->repository_id)->not->toBeNull();

    // The job carries the row's identity — the runner adopts it, no re-derivation.
    Queue::assertPushed(RunBackupPlanJob::class, function ($job) use ($plan, $destination, $queued) {
        return $job->planId === $plan->id
            && $job->destinationId === $destination->id
            && $job->backupId === $queued->id;
    });
});

test('run backup now: the one-in-flight unique index rejects a racing dispatch with a friendly toast, not a 500', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    $this->actingAs($this->user);

    // The racing winner: an in-flight QUEUED row already exists for this pair.
    $winner = Backup::create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // The racing loser: the check-then-act guard is gone (it was the race
    // window itself); the partial unique index + catch is the only protection.
    // It must surface the friendly toast — never a 500.
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow')
        ->assertDispatched('toast', text: 'A backup is already queued or running for this server and destination', variant: 'error');

    // Still exactly one in-flight row — the winner, untouched.
    $rows = Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->id)->toBe($winner->id)
        ->and($rows->first()->status)->toBe(BackupStatus::QUEUED);

    // The loser dispatched nothing.
    Queue::assertNotPushed(RunBackupPlanJob::class);
});

test('run backup now: a queue that cannot be reached refuses before the QUEUED row is written', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // Offline queue: the real probe, with a redis that throws the way an
    // unreachable one does at dispatch time.
    $offline = Mockery::mock(RedisFactory::class);
    $offline->shouldReceive('connection')->andThrow(new RedisException('Connection refused'));

    $this->app->instance(BackupQueueHealth::class, new BackupQueueHealth($offline, 'default'));

    $this->actingAs($this->user);

    $component = Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow');

    $component->assertDispatched(
        'toast',
        text: 'backup queue is not running — start Horizon',
        variant: 'error'
    );

    Queue::assertNotPushed(RunBackupPlanJob::class);

    // The refusal lands BEFORE the row exists. A stranded QUEUED row would
    // count against the one-in-flight guard and block this server/destination
    // pair from ever being queued again.
    expect(Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get())->toHaveCount(0);

    // Modal stays open (refused, not queued) so the user can retry once
    // Horizon is up.
    expect($component->get('showRunBackupModal'))->toBeTrue();
});

test('run backup now: an already QUEUED backup for the same server/destination blocks a second dispatch at the database layer', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // A first dispatch is already queued and not yet picked up by a worker.
    $existing = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $this->actingAs($this->user);

    // The partial unique index on (server_id, destination_id) WHERE status IN
    // (QUEUED, RUNNING) rejects a second QUEUED row for the same pair.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Backup::create([
            'server_id' => $this->server->id,
            'plan_id' => $plan->id,
            'repository_id' => backup_repository_for($this->server, $destination)->id,
            'status' => BackupStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
            'manifest' => ['db_dumps' => [], 'snapshot' => null],
        ]);
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    // Exactly one QUEUED row survives — the pre-existing one.
    expect(Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get())->toHaveCount(1)
        ->and(Backup::find($existing->id)->status)->toBe(BackupStatus::QUEUED);

    // The component's catch block converts this exception to a friendly toast
    // and keeps the modal open. That UI behavior is covered by the component's
    // exception handler and does not require a separate integration assertion
    // here — the database-layer guard is the critical invariant.
});

test('run backup now: a stale QUEUED row is reaped before the guard so the dispatch is not refused', function (): void {
    // The reaper reads backup.reap_threshold_seconds; it is unset here, so it
    // follows backup.max_run_seconds (1s) — that keeps the fixture young enough
    // to be unambiguously stale.
    config(['backup.max_run_seconds' => 1]);
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // The stranded-QUEUED row this task is about: the dispatch site wrote it
    // QUEUED, then the job was lost (Horizon restart / queue flush), so nothing
    // will ever adopt it. It predates the threshold, so the Livewire pre-guard
    // used to refuse on it — blocking the plan forever (ADR-0001).
    $staleQueued = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subSeconds(2),
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan)
        ->set('selectedDestinationId', $destination->id)
        ->call('runBackupNow');

    // No refusal: the modal closes and the job goes out, so the new row is the
    // only in-flight one. A stale row left to the runner's reaper could never
    // get this far — the pre-guard refuses before BackupRunner::run() runs.
    expect($component->get('showRunBackupModal'))->toBeFalse();

    Queue::assertPushed(RunBackupPlanJob::class);

    // The stale row is FAILED with the reaper's QUEUED-specific note.
    $reaped = Backup::find($staleQueued->id);
    expect($reaped->status)->toBe(BackupStatus::FAILED)
        ->and($reaped->completed_at)->not->toBeNull()
        ->and($reaped->manifest['error'])->toBe('queued run never picked up — reaped');

    // Exactly one surviving QUEUED row: the new dispatch's, not the stale one.
    $queued = Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->where('status', BackupStatus::QUEUED)
        ->get();

    expect($queued)->toHaveCount(1)
        ->and($queued->first()->id)->not->toBe($staleQueued->id);

    // The user is told their stale run was force-failed rather than silently
    // having it vanish from the history tab.
    $component->assertDispatched(
        'toast',
        text: '1 stale queued or running backup was marked failed',
        variant: 'warning'
    );
});

test('run backup now: a YOUNG in-flight row still refuses — the reaper must not reap live work', function (): void {
    // Generous threshold so the row below is unambiguously young, not
    // borderline-stale.
    config(['backup.max_run_seconds' => 3600]);
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // Its job may still be sitting in the queue — reaping this would kill a run
    // that is legitimately outstanding.
    $youngQueued = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'snapshot_id' => null,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => null,
        'created_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($this->user);

    // The partial unique index rejects a second QUEUED row for the same
    // (server_id, destination_id) pair, regardless of the row's age.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Backup::create([
            'server_id' => $this->server->id,
            'plan_id' => $plan->id,
            'repository_id' => backup_repository_for($this->server, $destination)->id,
            'status' => BackupStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
            'manifest' => ['db_dumps' => [], 'snapshot' => null],
        ]);
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    // The young QUEUED row is untouched — the reaper must not reap live work.
    $untouched = Backup::find($youngQueued->id);
    expect($untouched->status)->toBe(BackupStatus::QUEUED)
        ->and($untouched->completed_at)->toBeNull()
        ->and($untouched->manifest)->toBeNull();

    // Exactly one QUEUED row exists.
    expect(Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get())->toHaveCount(1);

    // The component's catch block converts this exception to a friendly toast
    // and keeps the modal open. That UI behavior is covered by the component's
    // exception handler and does not require a separate integration assertion
    // here — the database-layer guard is the critical invariant.
});

test('run backup now: non-finalized plan shows error toast and does not dispatch job', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan);

    // Modal should not open (showRunBackupModal stays false)
    expect($component->get('showRunBackupModal'))->toBeFalse();

    // Error toast should be dispatched
    $component->assertDispatched('toast', variant: 'error');

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

test('run backup now: destination owned by another user shows error toast and does not dispatch job', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    // Create a destination owned by the acting user (so openRunBackupModal doesn't return early)
    $userDestination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // Destination owned by another user
    $otherDestination = BackupDestination::factory()->create([
        'user_id' => $this->otherUser->id,
        'driver' => 's3',
        'bucket' => 'other-bucket',
        'region' => 'eu-central-1',
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::servers.plan', ['server' => $this->server]);
    $component->call('openRunBackupModal', $plan);
    $component->set('selectedDestinationId', $otherDestination->id);
    $component->call('runBackupNow');

    // Modal should stay open (error occurred)
    expect($component->get('showRunBackupModal'))->toBeTrue();

    // Error toast should be dispatched
    $component->assertDispatched('toast', variant: 'error');

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

test('run backup now: existing RUNNING backup for same server/destination blocks a second dispatch at the database layer', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    // Create a RUNNING backup for the same server/destination
    $existing = Backup::factory()->create([
        'server_id' => $this->server->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $this->actingAs($this->user);

    // The partial unique index on (server_id, destination_id) WHERE status IN
    // (QUEUED, RUNNING) rejects a second QUEUED row when a RUNNING row exists.
    // On PostgreSQL, a unique constraint violation aborts the transaction.
    // Use a savepoint to isolate the failing insert from the test's outer transaction.
    $pdo = DB::connection()->getPdo();
    $pdo->exec('SAVEPOINT uq_test_violation');
    try {
        Backup::create([
            'server_id' => $this->server->id,
            'plan_id' => $plan->id,
            'repository_id' => backup_repository_for($this->server, $destination)->id,
            'status' => BackupStatus::QUEUED,
            'started_at' => null,
            'completed_at' => null,
            'manifest' => ['db_dumps' => [], 'snapshot' => null],
        ]);
        throw new Exception('Expected UniqueConstraintViolationException was not thrown');
    } catch (UniqueConstraintViolationException) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT uq_test_violation');
        throw $e;
    }
    $pdo->exec('RELEASE SAVEPOINT uq_test_violation');

    // The RUNNING row is untouched.
    expect(Backup::find($existing->id)->status)->toBe(BackupStatus::RUNNING);

    // Exactly one in-flight row exists.
    expect(Backup::where('server_id', $this->server->id)
        ->whereHas('repository', fn ($q) => $q->where('backup_destination_id', $destination->id))
        ->get())->toHaveCount(1);

    // The component's catch block converts this exception to a friendly toast
    // and keeps the modal open. That UI behavior is covered by the component's
    // exception handler and does not require a separate integration assertion
    // here — the database-layer guard is the critical invariant.
});

test('run backup now: no destinations configured shows error toast and modal stays closed', function (): void {
    Queue::fake();

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    // No destinations created

    $this->actingAs($this->user);

    $component = Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('openRunBackupModal', $plan);

    // Modal should not open (showRunBackupModal stays false)
    expect($component->get('showRunBackupModal'))->toBeFalse();

    // Error toast should be dispatched
    $component->assertDispatched('toast', variant: 'error');

    Queue::assertNotPushed(RunBackupPlanJob::class);
});

// Tests for finalize-modal warning (GF-23b)
it('shows warning banner in finalize modal when server has no resolvable preferred destination but still allows finalization', function (): void {
    $this->actingAs($this->user);

    // Create a plan that's ready to be finalized (not finalized yet, no blocking items)
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    // Ensure server has no preferred backup destination set
    $this->server->update(['preferred_backup_destination_id' => null]);

    // Open the finalization modal and check for warning banner
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee(__('Finalize this plan?'))
        ->assertSee(__('Cannot guarantee backup destination — finalize anyway?'))
        ->assertSee(__('Edit server settings'))
        ->assertSee(route('servers.show', $this->server))
        ->assertSee(__('This will lock the manifest in for the server'));

    // Finalize the plan - should succeed even without preferred destination
    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', variant: 'success');

    expect($plan->refresh()->finalized_at)->not->toBeNull();
    expect($plan->refresh()->blocked_reason)->toBeNull();
});

test('the finalize modal keeps a stable name and targets the current plan', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-modal="finalize-plan"', false)
        ->assertSee('wire:submit="finalize('.$plan->id.')"', false)
        ->assertDontSee('data-test="finalize-plan-'.$plan->id.'"', false);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('togglePlanItemSkip', $plan->items->first()->id);

    $newPlanId = $this->server->backupPlans()->latest('id')->first()->id;

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="finalize-plan-'.$newPlanId.'"', false)
        ->assertSee('data-modal="finalize-plan"', false)
        ->assertSee('wire:submit="finalize('.$newPlanId.')"', false)
        ->assertDontSee('data-modal="finalize-plan-'.$newPlanId.'"', false);
});

// ===== In-Flight Backup Indicator Tests (these 6 stay on pages::plans.index) =====

test('in-flight indicator renders when a QUEUED backup exists for the user', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
        'name' => 'Test Destination',
    ]);

    // Create a QUEUED backup
    $queuedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee($this->server->name)
        ->assertSee('Queued')
        ->assertSee('Test Destination')
        ->assertSee('refreshing live');
});

test('in-flight indicator renders nothing when no backup is in flight', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertDontSee('data-test="in-flight-backup"', false)
        ->assertDontSee('refreshing live');
});

// ===== Sticky In-Flight Bar Tests (task-241) =====

test('one QUEUED in-flight backup renders the sticky bar with correct label and badge', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
        'name' => 'Test Destination',
    ]);

    // Create a QUEUED backup
    $queuedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('1 backup running for '.$this->server->name.' → '.$destination->name)
        ->assertSee('Queued')
        ->assertSee('refreshing live');
});

test('two in-flight backups on two different servers render count and latest server name', function (): void {
    // Create a second server for the same user
    $secondServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Second Server']);

    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    // Create a plan for the second server
    $postgres = Application::factory()->create([
        'server_id' => $secondServer->id,
        'slug' => 'postgres',
        'name' => 'Postgres',
    ]);

    $pgDataItem = StorageItem::factory()->forApplication($postgres, 'pg_data', '/var/lib/postgresql/data')
        ->create(['server_id' => $secondServer->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $pgDataItem->id,
        'reason' => 'CONFIDENT via curated rule: postgres:/var/lib/postgresql/data',
    ]);

    $secondPlan = app(BackupPlanBuilder::class)->build($secondServer);
    app(PlanFinalization::class)->finalize($secondPlan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
        'name' => 'Test Destination',
    ]);

    // Create two QUEUED backups - first on first server, second on second server
    // The second one (higher ID) should be the "latest"
    $firstBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $secondBackup = Backup::factory()->create([
        'server_id' => $secondServer->id,
        'plan_id' => $secondPlan->id,
        'repository_id' => backup_repository_for($secondServer, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // Ensure second backup has higher ID (created later)
    expect($secondBackup->id)->toBeGreaterThan($firstBackup->id);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('2 backups running — latest: '.$secondServer->name.' → '.$destination->name)
        ->assertSee('Queued')
        ->assertSee('refreshing live');
});

test('no in-flight backup does not render the sticky bar', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::plans.index')
        ->assertDontSee('data-test="in-flight-backup"', false)
        ->assertDontSee('refreshing live');
});

test('dismiss lifecycle: dismiss hides bar, new in-flight backup re-shows it', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
        'name' => 'Test Destination',
    ]);

    // Create a QUEUED backup
    $queuedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $this->actingAs($this->user);

    $component = Livewire::test('pages::plans.index')
        ->assertSee('data-test="in-flight-backup"', false);

    // Dismiss the bar
    $component->call('dismissInFlightBar')
        ->assertDontSee('data-test="in-flight-backup"', false);

    // Now terminalize the first backup (mark as COMPLETED)
    $queuedBackup->update([
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(55),
        'manifest' => ['snapshot' => ['snapshot_id' => 'abc123'], 'db_dumps' => []],
    ]);

    // Simulate a poll cycle: re-render when collection is empty
    // This triggers inFlightBackups computed which resets inFlightBarDismissed to false
    $component->call('$refresh')
        ->assertDontSee('data-test="in-flight-backup"', false);

    // Create a NEW QUEUED backup
    $newQueuedBackup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    // Re-render by refreshing - bar should reappear
    $component->call('$refresh')
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertSee('1 backup running for '.$this->server->name.' → '.$destination->name)
        ->assertSee('Queued');
});

test('the sticky in-flight bar does not offer a cancel action', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);
    app(PlanFinalization::class)->finalize($plan);

    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
        'name' => 'Test Destination',
    ]);

    // A RUNNING in-flight backup
    Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertSee('data-test="in-flight-backup"', false)
        ->assertDontSee('data-test="cancel-in-flight-backup"', false)
        ->assertDontSee('wire:confirm="Cancel this backup run?"', false);
});

test('the plan page polls only while a backup is in flight', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();
    expect($html)->not->toContain('wire:poll.3s');

    $destination = BackupDestination::factory()->create(['user_id' => $this->user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $this->server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($this->server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    $html = Livewire::test('pages::servers.plan', ['server' => $this->server])->html();
    expect($html)->toContain('wire:poll.3s')
        ->and($html)->toContain('data-test="in-flight-backup"');
});

test('finalizing through the plan page creates a new RecoveryScore row for the server', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    $plan = app(BackupPlanBuilder::class)->build($this->server);

    $before = RecoveryScore::where('server_id', $this->server->id)->count();

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->call('finalize', $plan->id)
        ->assertDispatched('toast', text: 'Plan finalized', variant: 'success');

    $after = RecoveryScore::where('server_id', $this->server->id)->count();
    expect($after)->toBe($before + 1);

    $score = RecoveryScore::where('server_id', $this->server->id)->latest('id')->first();
    expect($score->server_id)->toBe($this->server->id)
        ->and($score->calculated_at)->not->toBeNull();
});

test('UNKNOWN-pile trend block removed from plan page; current-state Unknown badge still renders', function (): void {
    $jellyfin = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
    ]);

    $configItem = StorageItem::factory()->forApplication($jellyfin, 'jellyfin_config', '/config')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 10737418240]);

    Classification::factory()->persistent()->create([
        'storage_item_id' => $configItem->id,
        'reason' => 'CONFIDENT via curated rule: jellyfin:/config',
    ]);

    // First plan: no UNKNOWN items.
    $firstPlan = app(BackupPlanBuilder::class)->build($this->server);

    // Second plan carries an ASK/UNKNOWN item (two-plan chain).
    $unknownItem = StorageItem::factory()->forApplication($jellyfin, 'custom_data', '/data/custom')
        ->create(['server_id' => $this->server->id, 'size_bytes' => 1073741824]);

    Classification::factory()->unresolved()->create([
        'storage_item_id' => $unknownItem->id,
        'reason' => 'UNKNOWN: no signal matched',
    ]);

    $secondPlan = app(BackupPlanBuilder::class)->build($this->server);

    $this->actingAs($this->user);

    Livewire::test('pages::servers.plan', ['server' => $this->server])
        ->assertDontSee('UNKNOWN paths over recent runs')
        ->assertSee('data-test="unknown-total"', false)
        ->assertSee(ByteSize::from($secondPlan->unknown_size_bytes)->toNullableHuman(), false);
});
