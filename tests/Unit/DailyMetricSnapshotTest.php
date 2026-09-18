<?php

use App\Models\DailyMetricSnapshot;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('DailyMetricSnapshot factory creates a row with all columns', function (): void {
    $snapshot = DailyMetricSnapshot::factory()->create();

    expect($snapshot->recorded_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($snapshot->classified_items)->toBeInt()
        ->and($snapshot->unknown_items)->toBeInt()
        ->and($snapshot->unknown_bytes)->toBeInt()
        ->and($snapshot->included_bytes)->toBeInt()
        ->and($snapshot->excluded_bytes)->toBeInt()
        ->and($snapshot->restores_total)->toBeInt()
        ->and($snapshot->restores_failed)->toBeInt()
        ->and($snapshot->verification_runs_total)->toBeInt()
        ->and($snapshot->verification_runs_failed)->toBeInt()
        ->and($snapshot->avg_rto_seconds)->toBeInt()
        ->and($snapshot->first_backup_seconds)->toBeInt()
        ->and($snapshot->server_id)->toBeInt();
});

test('DailyMetricSnapshot persists nullable columns as null when explicitly set', function (): void {
    $snapshot = DailyMetricSnapshot::factory()->create([
        'unknown_bytes' => null,
        'avg_rto_seconds' => null,
        'first_backup_seconds' => null,
    ]);

    expect($snapshot->unknown_bytes)->toBeNull()
        ->and($snapshot->avg_rto_seconds)->toBeNull()
        ->and($snapshot->first_backup_seconds)->toBeNull();
});
