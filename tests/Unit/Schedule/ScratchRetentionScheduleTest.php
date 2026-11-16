<?php

use App\Jobs\SweepScratchRetentionJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('registers the scratch sweeper on the daily scheduler', function (): void {
    $exitCode = Artisan::call('schedule:list');
    $output = Artisan::output();

    expect($exitCode)->toBe(0);
    expect($output)->toContain(SweepScratchRetentionJob::class);
});

it('does not double-register the scratch sweeper', function (): void {
    $exitCode = Artisan::call('schedule:list');
    $output = Artisan::output();

    expect($exitCode)->toBe(0);
    expect(substr_count($output, SweepScratchRetentionJob::class))->toBe(1);
});
