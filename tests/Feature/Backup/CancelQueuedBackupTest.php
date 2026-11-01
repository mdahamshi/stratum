<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunCanceler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * @test
 * Journey: a QUEUED row for (server, destination) is canceled through the Livewire action,
 * then a new QUEUED row for the same pair can be created (the pair is free again).
 */
it('cancels a queued run and frees the pair for a new backup', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    // Create a QUEUED backup run
    $queuedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    $repository = BackupRepository::where('server_id', $server->id)
        ->where('backup_destination_id', $destination->id)
        ->first();

    // Verify the pair is blocked (one-in-flight guard)
    expect(
        Backup::where('server_id', $server->id)
            ->where('repository_id', $repository->id)
            ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
            ->exists()
    )->toBeTrue();

    // Cancel the run via the Livewire component
    Livewire::test('pages::backups.destinations')
        ->set('activeTab', 'history')
        ->call('confirmCancelRun', $queuedBackup)
        ->assertSet('showCancelRunModal', true)
        ->call('cancelRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'success'
                && ($params['slots']['text'] ?? '') === 'Backup run canceled';
        })
        ->assertSet('showCancelRunModal', false);

    // Refresh and verify the backup is now CANCELED
    $queuedBackup->refresh();
    expect($queuedBackup->status)->toBe(BackupStatus::CANCELED)
        ->and($queuedBackup->completed_at)->not->toBeNull()
        ->and($queuedBackup->manifest['canceled_note'] ?? null)->toBe('Canceled by operator');

    // Verify the pair is now free - a new QUEUED row can be created
    expect(
        Backup::where('server_id', $server->id)
            ->where('repository_id', backup_repository_for($server, $destination)->id)
            ->whereIn('status', [BackupStatus::QUEUED, BackupStatus::RUNNING])
            ->exists()
    )->toBeFalse();

    // Create a new QUEUED backup for the same pair - should succeed
    $newBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    expect($newBackup->status)->toBe(BackupStatus::QUEUED);
});

/**
 * @test
 * Service-level: cancel() on a RUNNING row throws RuntimeException and the row is untouched.
 */
it('throws when canceling a running backup and leaves row untouched', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $runningBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    $canceler = app(BackupRunCanceler::class);

    $canceler->cancel($runningBackup);
})->throws(RuntimeException::class, 'Only a QUEUED backup run can be canceled.');

it('leaves running backup untouched after failed cancel', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $runningBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    try {
        app(BackupRunCanceler::class)->cancel($runningBackup);
    } catch (RuntimeException) {
        // Expected
    }

    $runningBackup->refresh();
    expect($runningBackup->status)->toBe(BackupStatus::RUNNING)
        ->and($runningBackup->completed_at)->toBeNull();
});

/**
 * @test
 * Service-level: cancel() on a COMPLETED row throws RuntimeException and the row is untouched.
 */
it('throws when canceling a completed backup and leaves row untouched', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $completedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'snapshot' => ['total_files' => 100]],
    ]);

    try {
        app(BackupRunCanceler::class)->cancel($completedBackup);
    } catch (RuntimeException) {
        // Expected
    }

    $completedBackup->refresh();
    expect($completedBackup->status)->toBe(BackupStatus::COMPLETED);
});

/**
 * @test
 * Service-level: cancel() on a FAILED row throws RuntimeException and the row is untouched.
 */
it('throws when canceling a failed backup and leaves row untouched', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $failedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::FAILED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'error' => 'Some error'],
    ]);

    try {
        app(BackupRunCanceler::class)->cancel($failedBackup);
    } catch (RuntimeException) {
        // Expected
    }

    $failedBackup->refresh();
    expect($failedBackup->status)->toBe(BackupStatus::FAILED);
});

/**
 * @test
 * Service-level: cancel() on a CANCELED row throws RuntimeException and the row is untouched.
 */
it('throws when canceling an already canceled backup and leaves row untouched', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $canceledBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::CANCELED,
        'started_at' => null,
        'completed_at' => now()->subMinutes(5),
        'manifest' => ['canceled_note' => 'Canceled by operator'],
    ]);

    try {
        app(BackupRunCanceler::class)->cancel($canceledBackup);
    } catch (RuntimeException) {
        // Expected
    }

    $canceledBackup->refresh();
    expect($canceledBackup->status)->toBe(BackupStatus::CANCELED);
});

/**
 * @test
 * Visibility: the Cancel action markup appears for a QUEUED row and does not for COMPLETED and RUNNING rows.
 */
it('renders cancel button only for queued rows', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $queuedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // Use a different destination for RUNNING to avoid unique constraint on in-flight backups
    $destination2 = BackupDestination::factory()->create(['user_id' => $user->id]);
    $runningBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination2)->id,
        'status' => BackupStatus::RUNNING,
        'started_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    $completedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'manifest' => ['db_dumps' => [], 'snapshot' => ['snapshot_id' => 'abc123', 'total_files' => 100]],
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->set('activeTab', 'history');

    // Check QUEUED row has cancel button
    $component->assertSeeHtml("data-test=\"cancel-run-{$queuedBackup->id}\"");

    // RUNNING and COMPLETED rows should NOT have cancel button
    $component->assertDontSeeHtml("data-test=\"cancel-run-{$runningBackup->id}\"");
    $component->assertDontSeeHtml("data-test=\"cancel-run-{$completedBackup->id}\"");
});

/**
 * @test
 * Re-validation: when the row flips to RUNNING before submit, the action toasts the warning
 * and leaves the row RUNNING.
 */
it('shows warning toast and leaves row unchanged when backup is no longer queued at submit', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $queuedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    // Simulate the row flipping to RUNNING before submit (e.g., job picked it up)
    $queuedBackup->update([
        'status' => BackupStatus::RUNNING,
        'started_at' => now(),
    ]);

    // Try to cancel via Livewire - should show warning toast and not change the row
    Livewire::test('pages::backups.destinations')
        ->set('activeTab', 'history')
        ->call('confirmCancelRun', $queuedBackup)
        ->assertSet('showCancelRunModal', true)
        ->call('cancelRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'warning'
                && ($params['slots']['text'] ?? '') === 'The run is no longer queued';
        })
        ->assertSet('showCancelRunModal', false);

    // Row should still be RUNNING
    $queuedBackup->refresh();
    expect($queuedBackup->status)->toBe(BackupStatus::RUNNING)
        ->and($queuedBackup->started_at)->not->toBeNull()
        ->and($queuedBackup->completed_at)->toBeNull();
});

/**
 * @test
 * Service-level: successful cancel writes audit log with correct action/result/context.
 */
it('writes audit log with correct action/result/context on successful cancel', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now(),
    ]);

    $queuedBackup = Backup::create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'manifest' => ['db_dumps' => [], 'snapshot' => null],
    ]);

    app(BackupRunCanceler::class)->cancel($queuedBackup);

    $auditLog = AuditLog::latest()->first();

    expect($auditLog)->not->toBeNull()
        ->and($auditLog->action->value)->toBe(AuditAction::BACKUP_RUN->value)
        ->and($auditLog->result->value)->toBe(AuditResult::FAILURE->value)
        ->and($auditLog->resource_type)->toBe(Backup::class)
        ->and($auditLog->resource_id)->toBe($queuedBackup->id)
        ->and($auditLog->resource_label)->toBe("Backup run #{$queuedBackup->id} canceled by operator")
        ->and($auditLog->context['server_id'])->toBe($server->id)
        ->and($auditLog->context['plan_id'])->toBe($plan->id)
        ->and($auditLog->context['repository_id'])->toBe(
            BackupRepository::where('server_id', $server->id)
                ->where('backup_destination_id', $destination->id)
                ->first()
                ->id
        );
});
