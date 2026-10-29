<?php

namespace App\Enums;

/**
 * Which phase of the destination probe failed.
 *
 * Mirrors DestinationCheckStatus's string-backed style: `data_nature`-style
 * separate field, never collapsed into a status. SSH means the SSH handshake or
 * the preflight command window ran out; DOCKER means docker itself is
 * unavailable; RESTIC means the restic probe timed out or failed; INTERPRET
 * means the probe ran but its output could not be read as a repository state.
 */
enum DestinationProbePhase: string
{
    case SSH = 'ssh';
    case DOCKER = 'docker';
    case RESTIC = 'restic';
    case INTERPRET = 'interpret';
}
