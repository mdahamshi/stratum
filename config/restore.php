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
     * Days a FAILED verified restore test keeps its scratch tree on the host.
     *
     * One window for the tree kinds `App\Services\Restore\RestoreTreeRetention`
     * decides between — both runners materialise a copy of a snapshot under
     * `base_dir`, and this is the only retention knob either reads:
     *
     * - A FAILED verified restore test keeps its scratch tree for this window,
     *   so the failure stays inspectable; `ScratchRetentionSweeper` reaps it
     *   once it ages past the window.
     * - A FAILED restore keeps nothing whatever this window says: its target
     *   is a partial copy of a whole snapshot that can never be delivered, so
     *   it is removed on the spot.
     * - A PASSED verified restore test keeps nothing (proven data is not
     *   scratch); a COMPLETED restore keeps its target — that tree IS the
     *   delivered data and no window ever deletes it.
     *
     * Set to 0 to delete a failed verified restore test's tree immediately.
     */
    'scratch_failed_retention_days' => env('RESTORE_SCRATCH_FAILED_RETENTION_DAYS', 7),

    /**
     * Network mode for the scratch container booted by a verified restore test.
     *
     * The restored application is started to prove the DATA boots, never to
     * serve traffic, so it gets no network by default. A value that is not a
     * plain docker network mode falls back to this default.
     */
    'scratch_network' => env('RESTORE_SCRATCH_NETWORK', 'none'),

    /**
     * Memory cap for the scratch container (`docker run --memory`).
     *
     * A pathological snapshot must not be able to OOM the host that is being
     * verified. A value docker would reject falls back to this default; invalid
     * values fall back to `1g`. Zero is invalid (Docker treats `--memory 0` as
     * no limit) and falls back to `1g`. There is no per-application override;
     * the env override is `RESTORE_SCRATCH_MEMORY_LIMIT`.
     */
    'scratch_memory_limit' => env('RESTORE_SCRATCH_MEMORY_LIMIT', '1g'),

    /**
     * CPU cap for the scratch container (`docker run --cpus`).
     *
     * The health check is a bounded proof, not a benchmark: a runaway restore
     * is capped rather than allowed to saturate the host. A value that is not
     * a plain CPU count falls back to this default.
     */
    'scratch_cpu_limit' => env('RESTORE_SCRATCH_CPU_LIMIT', '1.0'),

    /**
     * Free bytes required on the scratch base dir filesystem on top of the
     * snapshot size before a verified restore test may write a restored copy.
     *
     * A verified restore test is the most space-hungry thing Stratum does on a
     * host: it materialises a second copy of the snapshot. Checking the headroom
     * up front turns "the restore died halfway through a full disk" into a
     * clear, early failure with the numbers attached.
     */
    'scratch_min_free_bytes' => env('RESTORE_SCRATCH_MIN_FREE_BYTES', 2 * 1024 * 1024 * 1024),

    /**
     * Free bytes required on the restore base dir filesystem on top of the
     * snapshot size before a restore may write a restored copy.
     *
     * A restore is space-hungry: it materialises a copy of the snapshot.
     * Checking the headroom up front turns "the restore died halfway through
     * a full disk" into a clear, early failure with the numbers attached.
     *
     * LIMITATION (v1): this gate applies to full-snapshot restores only, i.e.
     * restores whose `include_paths` is null. Path-selected restores
     * (include_paths !== null) are NOT size-gated, because their written bytes
     * can be far smaller than the snapshot size.
     */
    'min_free_bytes' => env('RESTORE_MIN_FREE_BYTES', 2 * 1024 * 1024 * 1024),

    /**
     * Age in seconds after which StaleInFlightRestoreReaper force-fails a
     * stranded QUEUED or RUNNING restore row. Its OWN knob, so reaping can be
     * tuned without re-tuning a live run's wall-clock ceiling.
     *
     * There is NO restore-domain run budget: a restore drives its restic and
     * dump poll loops through the backup engine, so the operational restore
     * budget — the ceiling a live run actually answers to — is
     * `backup.max_run_seconds`. When this key is unset it FOLLOWS that budget
     * at read time (see the reaper's `??` logic). The budget arithmetic that
     * makes a separate restore ceiling dangerous is tracked by B2E-2.
     *
     * @see StaleInFlightRestoreReaper
     */
    'reap_threshold_seconds' => env('RESTORE_REAP_THRESHOLD_SECONDS'),

    /**
     * Timeout in seconds that bounds the `docker run` create/start call only
     * when launching a remote container via RemoteContainerProbe.
     *
     * This caps how long the control plane waits for the `docker run -d` SSH
     * command itself to return; it does NOT bound the container's runtime
     * (that is governed by the poll loop's own max-run budget). If exceeded,
     * the launch is treated as `launch_timed_out` and the container is cleaned
     * up best-effort.
     */
    'container_launch_timeout_seconds' => env('RESTORE_CONTAINER_LAUNCH_TIMEOUT_SECONDS', 120),

    /**
     * Timeout in seconds that bounds the `docker pull` (and `docker image
     * inspect`) preflight that prepares an image before a container launch.
     *
     * This is the bounded image pull before a container launch: it caps how
     * long the control plane waits for a missing image to be pulled onto the
     * target host before booting the container. If exceeded, the launch is
     * treated as `image_failed` and the container is never started.
     */
    'image_pull_timeout_seconds' => env('RESTORE_IMAGE_PULL_TIMEOUT_SECONDS', 600),
    /**
     * Timeout in seconds for a restic ls browse operation.
     *
     * Browse is stateless (no DB row exists to heartbeat), so this is a hard
     * ceiling on the detached container's wall-clock time. If exceeded, the
     * container is killed and a friendly timeout exception is thrown.
     */
    'browse_timeout_seconds' => env('RESTORE_BROWSE_TIMEOUT_SECONDS', 60),

    /**
     * Poll interval in milliseconds for checking the restic ls container state.
     *
     * A shorter interval reduces latency for quick listings but increases SSH
     * round trips. The default balances responsiveness with connection overhead.
     */
    'browse_poll_interval_ms' => env('RESTORE_BROWSE_POLL_INTERVAL_MS', 300),

    /**
     * Maximum number of directory entries to return from restic ls.
     *
     * When the entry count exceeds this cap, the result is truncated and the
     * caller should paginate or inform the user. This prevents OOM on the
     * control plane when listing very large directories.
     */
    'browse_max_entries' => env('RESTORE_BROWSE_MAX_ENTRIES', 1000),

    /**
     * Maximum bytes to read from `docker logs` for a restic ls container.
     *
     * Caps the raw output before parsing to protect against pathological output
     * sizes. Default 2MB.
     */
    'browse_max_output_bytes' => env('RESTORE_BROWSE_MAX_OUTPUT_BYTES', 2097152),

    /**
     * Maximum number of snapshot paths that may be selected in the restore file
     * browser across all browsed directories (`RESTORE_BROWSE_MAX_SELECTED`).
     *
     * This is a HARD server-side cap enforced by
     * `App\Livewire\Restore\FileBrowser`, never a client-side convenience: an
     * over-cap selection is refused whole with a visible message — a per-path
     * toggle is rejected and a select-all that would breach the cap is not
     * partially applied. It also bounds what `Restore.include_paths` can hold,
     * so a hostile client cannot inflate a restore with thousands of paths.
     */
    'browse_max_selected' => env('RESTORE_BROWSE_MAX_SELECTED', 50),

    /**
     * Local restic cache directory for control-plane browse (`RESTORE_BROWSE_CACHE_DIR`).
     *
     * This is restic's local cache location for ControlPlaneResticBrowser (mirrors
     * the RESTORE_BASE_DIR convention). Web and containerized contexts have no
     * usable ambient HOME, so restic cannot locate a cache directory otherwise.
     * A fixed directory also keeps the cache warm across browse clicks, which is
     * the latency point of the browse UX.
     */
    'browse_cache_dir' => env('RESTORE_BROWSE_CACHE_DIR', '/var/tmp/stratum/restic-cache'),

    /**
     * Browse runtime selector (`RESTORE_BROWSE_RUNTIME`).
     *
     * Determines where `restic ls` and `restic snapshots` execute:
     *
     * - 'target'      → TargetHostResticBrowser: runs restic in a throwaway Docker
     *                   container on the target host via SSH (legacy behavior).
     * - 'control_plane' (default) → ControlPlaneResticBrowser: runs the local
     *                   restic binary (pinned 0.19.1) on the control plane, talking
     *                   directly to the backup bucket. No container, no SSH.
     *
     * ANY value other than 'target' (including 'control_plane', unknown junk,
     * or an empty string) resolves to ControlPlaneResticBrowser — unknown values
     * fail toward the documented default, mirroring the repo's env-key
     * fall-through convention.
     */
    'browse_runtime' => env('RESTORE_BROWSE_RUNTIME', 'control_plane'),

    /**
     * Timeout in seconds that bounds booting a stack's database services from
     * a restored volume during a verified restore test.
     *
     * When a data volume was restored, the database container is started against
     * the restored data (no dump import) and polled for readiness; this caps
     * how long that wait may take before a `DbBoot` failure is raised.
     */
    'stack_db_timeout_seconds' => (int) env('RESTORE_STACK_DB_TIMEOUT_SECONDS', 300),

    /**
     * Timeout in seconds that bounds booting a restored stack's services during
     * a verified restore test.
     *
     * The stack is brought up and its services are polled for readiness; this
     * caps how long that wait may take before a `StackReadiness` failure is
     * raised.
     */
    'stack_up_timeout_seconds' => (int) env('RESTORE_STACK_UP_TIMEOUT_SECONDS', 300),

    /**
     * Readiness soak in seconds for healthcheck-less services during a verified
     * restore test. A service without a healthcheck is only proven by time — the
     * ready state must hold for this window before the run passes, so an init
     * that is about to fail gets the time to fail honestly.
     */
    'scratch_soak_seconds' => (int) env('RESTORE_SCRATCH_SOAK_SECONDS', 120),
];
