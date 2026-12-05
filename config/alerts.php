<?php

/**
 * Curated v1 alert thresholds. Fixed, in-repo, version-controlled — no settings UI,
 * no user-adjustable storage. See classification-model.md §6 precedent:
 * config/classification_rules.php.
 *
 * Thresholds are deliberately conservative; they can be tuned in a future
 * release once real beta data exists, but v1 ships these exact values.
 */

return [

    /*
     * Volume growth alerts — fire when a classified storage item grows
     * more than the threshold within the window.
     */
    'volume_growth' => [

        /*
         * Global minimum growth to even consider an alert (bytes).
         * 1 GiB = 1073741824 bytes.
         */
        'min_growth_bytes' => 1073741824,

        /*
         * Per-data-nature thresholds (bytes per 24-hour window).
         * These are additive: the effective threshold is the global min
         * PLUS the data-nature-specific threshold, but the specific
         * threshold for DERIVED is LOWER (more sensitive) because cache
         * growth is the primary signal this product was built to catch.
         */
        'per_data_nature' => [
            'PERSISTENT' => 5368709120,    // 5 GiB/24h — user data growing fast is notable
            'REGENERATABLE' => 2147483648, // 2 GiB/24h — expensive-to-rebuild data
            'DERIVED' => 0,                // Any growth on DERIVED paths is interesting
            'UNRESOLVED' => 5368709120,    // 5 GiB/24h — unknown data, be conservative
            'NOT_BACKABLE' => 0,           // Never alert on not-backable (device nodes, etc.)
        ],

        /*
         * Evaluation window in hours. Fixed at 24h for v1.
         */
        'window_hours' => 24,

        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same storage item produces no new alert.
         */
        'dedup_hours' => 6,
    ],

    /*
     * Disk usage alerts — fire when a mount point exceeds the used %
     * threshold, with named-cause breakdown of top contributors.
     */
    'disk_usage' => [

        /*
         * Global used-percent threshold to trigger a disk alert.
         * 85% matches the roadmap mockup: "Disk at 85%..."
         */
        'used_pct_threshold' => 85,

        'max_contributors' => 5,

        /*
         * Growth window for ranking contributors (hours).
         * Uses the same 24h window as volume growth for consistency.
         */
        'window_hours' => 24,

        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same mount target produces no new alert.
         */
        'dedup_hours' => 6,
    ],

    /*
     * Required mount gone alerts — fire when a classified storage item
     * that should be backed up (PERSISTENT or REGENERATABLE) goes stale.
     */
    'required_mount_gone' => [

        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same storage item produces no new alert.
         * A daily nag while the coverage gap persists is deliberate.
         */
        'dedup_hours' => 24,
    ],

    /*
     * New mounts drift alerts — fire when a server's remote container
     * inventory contains mount sources not present in the known baseline.
     */
    'new_mounts' => [

        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same server produces no new alert.
         * A daily nag while the coverage gap persists is deliberate — same coverage-gap semantic as required_mount_gone.
         */
        'dedup_hours' => 24,
    ],

    /*
     * New apps drift alerts — fire when a server's remote container inventory
     * contains a workload container that matches no known Application baseline.
     */
    'new_apps' => [

        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same server produces no new alert.
         * A daily nag while the coverage gap persists is deliberate — same coverage-gap semantic as new_mounts.
         */
        'dedup_hours' => 24,
    ],

    /*
     * Unreachable server alerts — fire when the hourly storage measurement
     * cannot reach the server. An unreachable server nags daily until it is
     * reachable again — silence would repeat the diagnosed 9-day invisibility.
     */
    'unreachable' => [
        /*
         * Deduplication window in hours. A second evaluation within this
         * window for the same server produces no new alert.
         * An unreachable server nags daily until it is reachable again.
         */
        'dedup_hours' => (int) env('ALERTS_UNREACHABLE_DEDUP_HOURS', 24),
    ],
];
