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
            self::INTEGRITY => 'Integrity',
            self::RESTORE_TEST => 'Restore test',
            self::RESTORE_SAFETY => 'Restore-safety',
        };
    }
}
