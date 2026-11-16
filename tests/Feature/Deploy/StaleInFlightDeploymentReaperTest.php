<?php

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Services\Deploy\StaleInFlightDeploymentReaper;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'deploy.reap_threshold_seconds' => 2,
    ]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('force-fails a RUNNING row whose updated_at is older than the threshold', function (): void {
    $restore = Restore::factory()->create();

    $startedAt = now()->subSeconds(5);

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::RUNNING,
        'started_at' => $startedAt,
        'updated_at' => now()->subSeconds(5),
        'completed_at' => null,
        'phase' => 'volumes',
        'log_tail' => 'some log tail',
    ]);

    $reaped = app(StaleInFlightDeploymentReaper::class)->reap($restore);

    $deployment->refresh();

    expect($reaped)->toBe(1)
        ->and($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->completed_at)->not->toBeNull()
        ->and($deployment->completed_at->getTimestamp())->toBeGreaterThan($startedAt->getTimestamp())
        ->and($deployment->phase)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->error)->toBe('orphaned run — process died mid-run; auto-reaped');
});

it('force-fails a PENDING row whose updated_at is older than the threshold', function (): void {
    $restore = Restore::factory()->create();

    $deployment = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::PENDING,
        'started_at' => null,
        'completed_at' => null,
        'phase' => 'volumes',
        'log_tail' => 'pending log tail',
    ]);
    $deployment->forceFill(['created_at' => now()->subSeconds(5), 'updated_at' => now()->subSeconds(5)])->saveQuietly();

    $beforeReap = now();

    $reaped = app(StaleInFlightDeploymentReaper::class)->reap($restore);

    $deployment->refresh();

    expect($reaped)->toBe(1)
        ->and($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->completed_at)->not->toBeNull()
        ->and($deployment->completed_at->getTimestamp())->toBeGreaterThanOrEqual($beforeReap->getTimestamp())
        ->and($deployment->phase)->toBeNull()
        ->and($deployment->log_tail)->toBeNull()
        ->and($deployment->error)->toBe('queued run never picked up — reaped');
});

it('leaves a deployment inside the threshold alone', function (): void {
    $restore = Restore::factory()->create();

    $running = Deployment::factory()->create([
        'restore_id' => $restore->id,
        'status' => DeploymentStatus::RUNNING,
        'started_at' => now(),
        'updated_at' => now(),
        'completed_at' => null,
    ]);

    $reaped = app(StaleInFlightDeploymentReaper::class)->reap($restore);

    expect($reaped)->toBe(0)
        ->and($running->fresh()->status)->toBe(DeploymentStatus::RUNNING);
});

it('never touches terminal rows', function (): void {
    $restore = Restore::factory()->create();

    foreach ([DeploymentStatus::SUCCEEDED, DeploymentStatus::FAILED, DeploymentStatus::SKIPPED] as $status) {
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'status' => $status,
            'updated_at' => now()->subSeconds(5),
            'completed_at' => now(),
        ]);
    }

    $reaped = app(StaleInFlightDeploymentReaper::class)->reap($restore);

    expect($reaped)->toBe(0);
});
