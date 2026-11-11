<?php

namespace App\Enums;

enum VerificationRunApplicationStatus: string
{
    case PENDING = 'pending';
    case PASSED = 'passed';
    case FAILED = 'failed';
    case UNVERIFIABLE = 'unverifiable';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('Pending'),
            self::PASSED => __('Passed'),
            self::FAILED => __('Failed'),
            self::UNVERIFIABLE => __('Unverifiable'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PENDING => 'gray',
            self::PASSED => 'teal',
            self::FAILED => 'red',
            self::UNVERIFIABLE => 'amber',
        };
    }
}
