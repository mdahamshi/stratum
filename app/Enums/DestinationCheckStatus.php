<?php

namespace App\Enums;

/**
 * Outcome of the pre-backup destination probe.
 *
 * Deliberately three-way and NOT a confidence/tier pair: the question is a
 * fact about the destination (does a restic repository already live there?),
 * so `UNINITIALIZED` is a successful answer — a brand-new destination — while
 * only `FAILED` means the question could not be answered at all.
 */
enum DestinationCheckStatus: string
{
    case INITIALIZED = 'initialized';
    case UNINITIALIZED = 'uninitialized';
    case FAILED = 'failed';
}
