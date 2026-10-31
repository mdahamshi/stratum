<?php

namespace App\Enums;

enum Policy: string
{
    case REQUIRED = 'required';
    case EXCLUDE = 'exclude';
    case REVIEW = 'review';
    case ASK = 'ask';
    case SKIP = 'skip';

    public function label(): string
    {
        return match ($this) {
            self::REQUIRED => 'Required',
            self::EXCLUDE => 'Excluded',
            self::REVIEW => 'Review',
            self::ASK => 'Ask',
            self::SKIP => 'Skip',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::REQUIRED => 'blue',
            self::EXCLUDE => 'slate',
            self::REVIEW => 'amber',
            self::ASK => 'red',
            self::SKIP => 'zinc',
        };
    }
}
