<?php

use Tests\TestCase;

uses(TestCase::class);

it('testing environment is correctly pinned', function (): void {
    expect(app()->environment())->toBe('testing');

    expect((int) config('hashing.bcrypt.rounds'))->toBe(4);

    expect(config('cache.default'))->toBe('array');
    expect(config('session.driver'))->toBe('array');
    expect(config('queue.default'))->toBe('sync');
    expect(config('mail.default'))->toBe('array');

    // env('DB_FOREIGN_KEYS') returns 'true' from phpunit.xml but Laravel may cast to '1'
    expect(env('DB_FOREIGN_KEYS'))->toBeTruthy();
    expect(config('database.default'))->toBe('pgsql');

    // Poll intervals pinned to 1ms for testing
    expect((int) config('backup.poll_interval_ms'))->toBeLessThanOrEqual(1);
    expect((int) config('verification.poll_interval_ms'))->toBeLessThanOrEqual(1);
    expect((int) config('deploy.db_poll_interval_ms'))->toBeLessThanOrEqual(1);

    // Documented exception: restore.browse_poll_interval_ms stays at 300
    // because tests/Feature/Restore/TargetHostResticBrowserTest.php:246
    // asserts the production default
    expect((int) config('restore.browse_poll_interval_ms'))->toBe(300);
});
