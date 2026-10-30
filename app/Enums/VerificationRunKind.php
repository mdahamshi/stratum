<?php

namespace App\Enums;

enum VerificationRunKind: string
{
    case INTEGRITY = 'integrity';
    case RESTORE_TEST = 'restore_test';
    case RESTORE_SAFETY = 'restore_safety';

    public function label(): string
    {
        return match ($this) {
            self::INTEGRITY => __('Integrity'),
            self::RESTORE_TEST => __('Restore test'),
            self::RESTORE_SAFETY => __('Restore-safety'),
        };
    }
}
