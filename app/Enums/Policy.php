<?php

namespace App\Enums;

enum Policy: string
{
    case REQUIRED = 'required';
    case EXCLUDE = 'exclude';
    case REVIEW = 'review';
    case ASK = 'ask';

    public function label(): string
    {
        return match ($this) {
            self::REQUIRED => 'Required',
            self::EXCLUDE => 'Excluded',
            self::REVIEW => 'Review',
            self::ASK => 'Ask',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::REQUIRED => 'blue',
            self::EXCLUDE => 'slate',
            self::REVIEW => 'amber',
            self::ASK => 'red',
        };
    }
}
