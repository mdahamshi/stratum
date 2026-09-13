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
];
