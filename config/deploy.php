<?php

return [
    /**
     * Base directory on the target host where deployments are staged.
     *
     * The deployment bundle (compose files, .env, data directories, override)
     * is materialised under a project-specific slug beneath this root.
     */
    'base_dir' => env('DEPLOY_BASE_DIR'),

    /**
     * Docker image used for the compose helper container.
     *
     * This container runs `docker compose` commands against the host's Docker
     * daemon via the mounted socket. The default is the minimal `docker:cli`
     * image which provides only the CLI without a daemon.
     */
    'compose_helper_image' => env('DEPLOY_COMPOSE_HELPER_IMAGE', 'docker:cli'),

    /**
     * Timeout in seconds for database readiness polling.
     *
     * After `docker compose up -d <service>`, the importer polls the database
     * service until it accepts connections or this budget is exhausted.
     */
    'db_ready_timeout_seconds' => (int) env('DEPLOY_DB_READY_TIMEOUT_SECONDS', 120),

    /**
     * Poll interval in milliseconds for database readiness checks.
     *
     * A shorter interval reduces latency for quick-starting databases but
     * increases SSH round trips. The default balances responsiveness with
     * connection overhead.
     */
    'db_poll_interval_ms' => (int) env('DEPLOY_DB_POLL_INTERVAL_MS', 2000),

    /**
     * Timeout in seconds for `docker compose up -d <service>`.
     *
     * The up command must bring the database service to a state where
     * readiness polling can begin. This timeout applies to the up call itself.
     */
    'up_timeout_seconds' => (int) env('DEPLOY_UP_TIMEOUT_SECONDS', 900),

    /**
     * Timeout in seconds for database dump imports (pg_restore / mysql).
     *
     * Sized for large dumps; the readiness-check timeout (60s) is not
     * appropriate here.
     */
    'import_timeout_seconds' => (int) env('DEPLOY_IMPORT_TIMEOUT_SECONDS', 900),

    /**
     * Number of lines to tail from container logs on failure.
     *
     * When a compose command fails, this many lines from the container's
     * logs are included in the error message (after redaction).
     */
    'log_tail_lines' => (int) env('DEPLOY_LOG_TAIL_LINES', 200),

    /**
     * Reap threshold in seconds for stale in-flight deployment rows.
     *
     * Rows stuck in PENDING/RUNNING whose updated_at is older than this are
     * flipped to FAILED. Sized as RunDeploymentJob's 7200s timeout + 900s margin.
     */
    'reap_threshold_seconds' => (int) env('DEPLOY_REAP_THRESHOLD_SECONDS', 8100),
];
