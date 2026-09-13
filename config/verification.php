<?php

return [
    /**
     * Interval in minutes between integrity checks (restic check / repository integrity).
     *
     * @see verification-model.md §6
     */
    'integrity_interval_minutes' => env('VERIFICATION_INTEGRITY_INTERVAL_MINUTES', 360),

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
     * Milliseconds between docker inspect polls during health check.
     *
     * @see verification-model.md §1
     */
    'poll_interval_ms' => env('VERIFICATION_POLL_INTERVAL_MS', 1000),
];
