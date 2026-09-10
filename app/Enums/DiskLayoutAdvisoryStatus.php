<?php

namespace App\Enums;

enum DiskLayoutAdvisoryStatus: string
{
    case DETECTED = 'detected';
    case SCRIPT_GENERATED = 'script_generated';
    case USER_CONFIRMED_RUN = 'user_confirmed_run';
    case RESTORE_VERIFIED = 'restore_verified';
    case STALE = 'stale';

    public function label(): string
    {
        return match ($this) {
            self::DETECTED => 'Detected',
            self::SCRIPT_GENERATED => 'Script generated',
            self::USER_CONFIRMED_RUN => 'Confirmed run',
            self::RESTORE_VERIFIED => 'Restore verified',
            self::STALE => 'Stale',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::DETECTED => 'amber',
            self::SCRIPT_GENERATED => 'blue',
            self::USER_CONFIRMED_RUN => 'emerald',
            self::RESTORE_VERIFIED => 'emerald',
            self::STALE => 'red',
        };
    }
}
