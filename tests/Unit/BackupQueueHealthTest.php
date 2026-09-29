<?php

use App\Support\BackupQueueHealth;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use RedisException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The probe is a total function: whatever redis does, online() answers a bool
 * and never throws. These pin the two decisions that make it usable as a
 * pre-dispatch guard — it asks the connection it was given (the one the long
 * queue resolves) and the one thing it does is a single PING.
 */
test('a PING that answers reads as online', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')->once()->with('ping')->andReturn(true);

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->once()->with('long-queue-redis')->andReturn($connection);

    expect((new BackupQueueHealth($redis, 'long-queue-redis'))->online())->toBeTrue();
});

test('an unreachable redis reads as offline instead of throwing', function (): void {
    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->andThrow(new RedisException('Connection refused'));

    expect((new BackupQueueHealth($redis, 'default'))->online())->toBeFalse();
});

test('a connection that breaks mid-PING reads as offline', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('command')->with('ping')->andThrow(new RedisException('read error on connection'));

    $redis = Mockery::mock(RedisFactory::class);
    $redis->shouldReceive('connection')->andReturn($connection);

    expect((new BackupQueueHealth($redis, 'default'))->online())->toBeFalse();
});

test('a connection name missing from the redis config fails closed, on the real manager', function (): void {
    // No stubbing: the real RedisManager refuses a name that is not in
    // config/database.php, and that refusal has to surface as offline rather
    // than as a dispatch-time crash.
    expect((new BackupQueueHealth(app('redis'), 'no-such-connection'))->online())->toBeFalse();
});
