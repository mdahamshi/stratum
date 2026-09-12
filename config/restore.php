<?php

return [
    /**
     * Base directory on the target host where restores land.
     *
     * Restores are NEVER in-place (architecture rule 9): each run creates a
     * fresh, collision-proof directory under this root and the original
     * tree is recreated beneath it, so the originals are never touched.
     */
    'base_dir' => env('RESTORE_BASE_DIR', '/var/tmp/stratum/restores'),

    /**
     * Poll interval in milliseconds for checking the restore container status.
     */
    'poll_interval_ms' => env('RESTORE_POLL_INTERVAL_MS', 5000),

    /**
     * Maximum wall-clock time in seconds for a single restore run.
     * Defaults to 2 hours (7200 seconds).
     */
    'max_run_seconds' => env('RESTORE_MAX_RUN_SECONDS', 7200),
];
