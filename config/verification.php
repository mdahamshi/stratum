<?php

return [
    /**
     * Interval in minutes between integrity checks (restic check / repository integrity).
     *
     * @see verification-model.md §6
     */
    'integrity_interval_minutes' => env('VERIFICATION_INTEGRITY_INTERVAL_MINUTES', 10080),

    /**
     * Interval in minutes between full verified-restore tests (scratch-container restore).
     *
     * @see verification-model.md §6
     */
    'restore_test_interval_minutes' => env('VERIFICATION_RESTORE_TEST_INTERVAL_MINUTES', 10080),

    /**
     * Multiplier applied to the restore test interval to compute the staleness window.
     * A verified restore test is considered stale if it hasn't passed within
     * (restore_test_interval_minutes * staleness_multiplier) minutes.
     *
     * @see verification-model.md §4
     */
    'staleness_multiplier' => env('VERIFICATION_STALENESS_MULTIPLIER', 2),

    /**
     * Maximum seconds to wait for a scratch container's health check before failing.
     *
     * @see verification-model.md §1
     */
    'health_check_timeout_seconds' => env('VERIFICATION_HEALTH_CHECK_TIMEOUT_SECONDS', 300),

    /**
     * Age in seconds after which an in-flight verification run is treated as
     * orphaned by StaleInFlightVerificationReaper and force-failed: a RUNNING
     * row whose `updated_at` heartbeat is older than this, or a QUEUED row
     * (never adopted, so it has no heartbeat) whose `created_at` is older.
     *
     * Named after the backup domain's equivalent knob
     * (`backup.max_run_seconds`, itself the fallback for
     * `backup.reap_threshold_seconds`) so the two domains read the same way.
     * It is NOT a wall-clock ceiling on a live run — that is
     * `RunVerificationJob::$timeout` (7800s, matching the `verification`
     * Horizon supervisor) and `queue.connections.redis-long.retry_after`
     * (8100s).
     *

     * @see StaleInFlightVerificationReaper
     */
    'max_run_seconds' => env('VERIFICATION_MAX_RUN_SECONDS', 7800),

    /**
     * Age in seconds after which StaleInFlightVerificationReaper force-fails a
     * QUEUED or RUNNING verification run. Its OWN knob, so reaping can be tuned
     * without re-tuning the live run's timeout. When unset it FOLLOWS
     * `max_run_seconds` at read time (see the reaper's `??` logic).
     *
     * @see StaleInFlightVerificationReaper
     */
    'reap_threshold_seconds' => env('VERIFICATION_REAP_THRESHOLD_SECONDS'),

    /**
     * Milliseconds between docker inspect polls during health check.
     *
     * @see verification-model.md §1
     */
    'poll_interval_ms' => env('VERIFICATION_POLL_INTERVAL_MS', 1000),
];
