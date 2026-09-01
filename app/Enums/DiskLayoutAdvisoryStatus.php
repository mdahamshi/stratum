<?php

namespace App\Enums;

enum DiskLayoutAdvisoryStatus: string
{
    case DETECTED = 'detected';
    case SCRIPT_GENERATED = 'script_generated';
    case USER_CONFIRMED_RUN = 'user_confirmed_run';
    case RESTORE_VERIFIED = 'restore_verified';
    case STALE = 'stale';
}
