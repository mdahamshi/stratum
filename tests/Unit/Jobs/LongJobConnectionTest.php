<?php

use App\Jobs\CollectStorageMeasurementsJob;
use App\Jobs\RecordDailyMetricsJob;
use Tests\TestCase;

uses(TestCase::class);

it('routes CollectStorageMeasurementsJob onto the redis-long connection and cleanup queue', function (): void {
    $job = new CollectStorageMeasurementsJob;

    expect($job->connection)->toBe('redis-long')
        ->and($job->queue)->toBe('cleanup')
        ->and($job->timeout)->toBe(3600)
        ->and($job->tries)->toBe(1);
});

it('routes RecordDailyMetricsJob onto the redis-long connection and cleanup queue', function (): void {
    $job = new RecordDailyMetricsJob;

    expect($job->connection)->toBe('redis-long')
        ->and($job->queue)->toBe('cleanup')
        ->and($job->timeout)->toBe(300)
        ->and($job->tries)->toBe(1);
});

it('gives both jobs a connection whose retry_after cannot re-reserve them mid-run', function (): void {
    $queue = require base_path('config/queue.php');
    $retryAfter = $queue['connections']['redis-long']['retry_after'];

    expect($retryAfter)->toBeGreaterThan((new CollectStorageMeasurementsJob)->timeout)
        ->and($retryAfter)->toBeGreaterThan((new RecordDailyMetricsJob)->timeout);
});

it('serves the cleanup queue on a redis-long supervisor whose timeout survives the jobs', function (): void {
    $config = require base_path('config/horizon.php');

    expect($config['defaults']['cleanup']['connection'])->toBe('redis-long')
        ->and($config['defaults']['cleanup']['queue'])->toBe(['cleanup'])
        ->and($config['defaults']['cleanup']['timeout'])->toBeGreaterThanOrEqual((new CollectStorageMeasurementsJob)->timeout);
});
