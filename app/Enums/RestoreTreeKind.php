<?php

namespace App\Enums;

/**
 * The kinds of tree Stratum materialises on a host under `restore.base_dir`,
 * which decide whether a tree survives a failed run.
 *
 * A verified restore test's scratch tree is the EVIDENCE of that failure, so it
 * is kept for inspection. A restore's own target is the user's delivered data —
 * and after a failed run it is not data at all, just a partial copy of a whole
 * snapshot, so it is removed on the spot.
 */
enum RestoreTreeKind: string
{
    case SCRATCH_TEST = 'scratch_test';
    case RESTORE_TARGET = 'restore_target';
}
