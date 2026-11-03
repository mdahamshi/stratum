<?php

namespace Tests\Unit;

use App\Support\CronSchedule;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Unit tests for the CronSchedule helper.
 */
class CronScheduleTest extends TestCase
{
    public function test_next_run_for_daily_cron(): void
    {
        $from = CarbonImmutable::create(2026, 9, 11, 1, 0, 0, 'UTC');

        $next = CronSchedule::nextRun('0 2 * * *', 'UTC', $from);

        $this->assertNotNull($next);
        $this->assertEquals('2026-09-11 02:00:00', $next->format('Y-m-d H:i:s'));
    }

    public function test_next_run_rolls_to_next_day_when_passed(): void
    {
        $from = CarbonImmutable::create(2026, 9, 11, 5, 0, 0, 'UTC');

        $next = CronSchedule::nextRun('0 2 * * *', 'UTC', $from);

        $this->assertNotNull($next);
        $this->assertEquals('2026-09-12 02:00:00', $next->format('Y-m-d H:i:s'));
    }

    public function test_next_run_respects_timezone(): void
    {
        // 23:00 UTC on Sep 10 == 03:00 on Sep 11 in Europe/Berlin (+02 in summer)
        $from = CarbonImmutable::create(2026, 9, 10, 23, 0, 0, 'UTC');

        $utc = CronSchedule::nextRun('0 2 * * *', 'UTC', $from);
        $berlin = CronSchedule::nextRun('0 2 * * *', 'Europe/Berlin', $from);

        $this->assertNotNull($utc);
        $this->assertEquals('2026-09-11 02:00:00', $utc->format('Y-m-d H:i:s'));

        // In Berlin it is already 01:00 on Sep 11, so the 02:00 run is next.
        $this->assertNotNull($berlin);
        $this->assertEquals('2026-09-11 02:00:00', $berlin->format('Y-m-d H:i:s'));
        $this->assertEquals('Europe/Berlin', $berlin->timezoneName);
    }

    public function test_next_run_defaults_from_and_timezone_to_config(): void
    {
        $next = CronSchedule::nextRun('* * * * *');
        $this->assertNotNull($next);
    }

    public function test_invalid_cron_returns_null(): void
    {
        $this->assertNull(CronSchedule::nextRun('not a cron', 'UTC'));
    }

    public function test_invalid_timezone_returns_null(): void
    {
        $this->assertNull(CronSchedule::nextRun('0 2 * * *', 'il'));
    }

    public function test_valid_timezone_is_valid(): void
    {
        $this->assertTrue(CronSchedule::isValidTimezone('Asia/Jerusalem'));
        $this->assertTrue(CronSchedule::isValidTimezone('UTC'));
        $this->assertTrue(CronSchedule::isValidTimezone('Europe/Berlin'));
    }

    public function test_empty_timezone_is_valid_and_inherits_app_timezone(): void
    {
        $this->assertTrue(CronSchedule::isValidTimezone(null));
        $this->assertTrue(CronSchedule::isValidTimezone(''));
    }

    public function test_next_run_with_empty_timezone_inherits_app_timezone(): void
    {
        $next = CronSchedule::nextRun('0 2 * * *', '');

        $this->assertNotNull($next);
        $this->assertEquals(config('app.timezone'), $next->timezoneName);
    }

    public function test_invalid_timezone_is_invalid(): void
    {
        $this->assertFalse(CronSchedule::isValidTimezone('il'));
        $this->assertFalse(CronSchedule::isValidTimezone('Not/AZone'));
    }

    public function test_never_matching_cron_returns_null(): void
    {
        $this->assertNull(CronSchedule::nextRun('0 0 30 2 *', 'UTC'));
    }

    public function test_resolve_timezone_falls_back_to_app_timezone(): void
    {
        $this->assertSame(config('app.timezone'), CronSchedule::resolveTimezone(null));
        $this->assertSame(config('app.timezone'), CronSchedule::resolveTimezone(''));
        $this->assertSame('Asia/Jerusalem', CronSchedule::resolveTimezone('Asia/Jerusalem'));
    }

    public function test_invalid_cron_is_invalid(): void
    {
        $this->assertFalse(CronSchedule::isValid('bogus'));
    }

    public function test_valid_cron_is_valid(): void
    {
        $this->assertTrue(CronSchedule::isValid('0 2 * * *'));
        $this->assertTrue(CronSchedule::isValid('*/5 * * * *'));
    }
}
