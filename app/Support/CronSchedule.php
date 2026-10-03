<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Cron\CronExpression;

/**
 * Helper for computing next scheduled run from a cron expression.
 *
 * Uses the cron-expression library (installed via composer) to calculate
 * the next run time given a cron string and optional timezone.
 */
class CronSchedule
{
    /**
     * Compute the next scheduled run after the given reference time.
     *
     * @param  string  $cron  Cron expression (e.g. '0 2 * * *')
     * @param  string|null  $tz  Timezone (e.g. 'UTC', 'America/New_York'). If null, uses app default.
     * @param  CarbonInterface|null  $from  Reference time. Defaults to now() in the given timezone.
     * @return CarbonImmutable|null Next run time, or null if cron is invalid or no computable next run.
     */
    public static function nextRun(string $cron, ?string $tz = null, ?CarbonInterface $from = null): ?CarbonImmutable
    {
        try {
            $expression = CronExpression::factory($cron);
        } catch (\Throwable) {
            return null;
        }

        $timezone = $tz ?? config('app.timezone', 'UTC');

        if (! self::isValidTimezone($timezone)) {
            return null;
        }

        $reference = $from ?? CarbonImmutable::now($timezone);

        // Ensure we're working in the correct timezone
        $reference = $reference->setTimezone($timezone);

        // Get the next run date (the library returns a DateTime or throws)
        try {
            $nextRun = $expression->getNextRunDate($reference, 0, true);
        } catch (\Throwable) {
            return null;
        }

        // @phpstan-ignore-next-line
        if ($nextRun === false) {
            return null;
        }

        return CarbonImmutable::instance($nextRun)->setTimezone($timezone);
    }

    /**
     * Check if a timezone identifier is valid.
     *
     * Null or an empty string is considered valid — it means "inherit the app timezone".
     */
    public static function isValidTimezone(?string $tz): bool
    {
        if ($tz === null || $tz === '') {
            return true;
        }

        return in_array($tz, timezone_identifiers_list(), true);
    }

    /**
     * Check if a cron expression is valid.
     */
    public static function isValid(string $cron): bool
    {
        try {
            CronExpression::factory($cron);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Get a human-readable description of the cron schedule.
     */
    public static function describe(string $cron): string
    {
        if (! self::isValid($cron)) {
            return 'Invalid cron expression';
        }

        // Simple descriptions for common patterns
        $common = [
            '0 2 * * *' => 'Daily at 02:00',
            '0 3 * * *' => 'Daily at 03:00',
            '0 0 * * *' => 'Daily at midnight',
            '0 * * * *' => 'Hourly',
            '*/15 * * * *' => 'Every 15 minutes',
            '*/30 * * * *' => 'Every 30 minutes',
            '0 2 * * 0' => 'Weekly on Sunday at 02:00',
            '0 2 * * 1' => 'Weekly on Monday at 02:00',
            '0 2 1 * *' => 'Monthly on the 1st at 02:00',
        ];

        return $common[$cron] ?? 'Custom schedule';
    }
}
