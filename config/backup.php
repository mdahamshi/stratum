<?php

return [
    /**
     * The Docker image to use for restic operations.
     */
    'restic_image' => env('BACKUP_RESTIC_IMAGE', 'restic/restic:0.19.1'),

    /**
     * The Docker image to use for PostgreSQL pg_dump operations. Runs the
     * version probe against the source server and serves as the dump-sidecar
     * fallback when the source-version probe fails.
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
     * Maximum wall-clock time in seconds for restic stats --mode raw-data.
     * Defaults to 5 minutes (300 seconds). This bounds the footprint capture
     * that runs after a successful backup.
     */
    'stats_timeout_seconds' => env('BACKUP_STATS_TIMEOUT_SECONDS', 300),

    /**
     * Age in seconds after which StaleInFlightBackupReaper force-fails a
     * stranded RUNNING/QUEUED row (ADR 0001). The RUNNING arm measures heartbeat
     * age (`updated_at`, refreshed on every poll iteration, before its round
     * trip), the QUEUED arm `created_at`.
     *
     * Null (the default) means the reaper follows `max_run_seconds` AT READ TIME,
     * which is the pre-split behavior. Set it to tune reaping independently of
     * the poll budget — raising the budget then no longer moves what gets reaped.
     * Keep it above the heartbeat-free gap, not just `poll_interval_ms`: a live
     * row's heartbeat age is bounded below by one poll interval
     * (`poll_interval_ms / 1000` seconds) PLUS the longest heartbeat-free window
     * a run takes — several sequential SSH round trips (worst: the stretch from
     * the row flipping RUNNING to the first heartbeat write, four round trips —
     * `docker ps`, `docker inspect`, the cleanup `rm -f` and `docker run -d`),
     * each capped by the ~30s SSH read timeout — so the worst heartbeat-free
     * window is ~2 minutes at the 5s poll default, and a threshold at or below
     * it reaps live rows.
     */
    'reap_threshold_seconds' => env('BACKUP_REAP_THRESHOLD_SECONDS'),

    /**
     * Maximum wall-clock time in seconds for a synchronous per-run snapshot
     * forget. Bounded because the action is synchronous; pruning is not done
     * here (space is reclaimed by the daily 03:30 CleanupOldBackupsJob prune).
     */
    'forget_snapshot_timeout_seconds' => env('BACKUP_FORGET_SNAPSHOT_TIMEOUT_SECONDS', 60),

    /**
     * Maximum wall-clock time in seconds for a per-repository purge
     * (forget --keep-last 0 --prune). Bounded because the action is
     * synchronous and reclaims all repository space.
     */
    'purge_timeout_seconds' => env('BACKUP_PURGE_TIMEOUT_SECONDS', 6900),

    /**
     * Maximum wall-clock time in seconds for the restic forget --prune
     * (cleanup) poll budget.
     */
    'cleanup_timeout_seconds' => env('BACKUP_CLEANUP_TIMEOUT_SECONDS', 6900),
];
