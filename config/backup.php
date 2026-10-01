<?php

return [
    /**
     * The Docker image to use for restic operations.
     */
    'restic_image' => env('BACKUP_RESTIC_IMAGE', 'restic/restic:latest'),

    /**
     * The Docker image to use for PostgreSQL pg_dump operations.
     */
    'pg_image' => env('BACKUP_PG_IMAGE', 'postgres:16-alpine'),

    /**
     * The Docker image to use for MySQL/MariaDB mysqldump operations.
     */
    'mysql_image' => env('BACKUP_MYSQL_IMAGE', 'mysql:8.0'),

    /**
     * Base staging directory on the target host for database dumps.
     * Defaults to /var/tmp/stratum.
     */
    'staging_dir' => env('BACKUP_STAGING_DIR', '/var/tmp/stratum'),

    /**
     * Poll interval in milliseconds for checking container status.
     */
    'poll_interval_ms' => env('BACKUP_POLL_INTERVAL_MS', 5000),

    /**
     * Maximum wall-clock time in seconds for a backup run.
     * Defaults to 2 hours (7200 seconds). This is the POLL BUDGET: the ceiling
     * ResticWrapper / DatabaseDumpEngine give a live run before `docker kill`.
     */
    'max_run_seconds' => env('BACKUP_MAX_RUN_SECONDS', 7200),

    /**
     * Age in seconds after which StaleInFlightBackupReaper force-fails a
     * stranded RUNNING/QUEUED row (ADR 0001).
     *
     * Null (the default) means the reaper follows `max_run_seconds` AT READ TIME,
     * which is the pre-split behavior. Set it to tune reaping independently of
     * the poll budget — raising the budget then no longer moves what gets reaped.
     */
    'reap_threshold_seconds' => env('BACKUP_REAP_THRESHOLD_SECONDS'),
];
