<?php

namespace App\Enums;

enum Tier: string
{
    case EXPLICIT = 'explicit';
    case CONFIDENT = 'confident';
    case LIKELY = 'likely';
    case UNKNOWN = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::EXPLICIT => 'Explicit',
            self::CONFIDENT => 'Confident',
            self::LIKELY => 'Likely',
            self::UNKNOWN => 'Unknown',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::EXPLICIT => 'green',
            self::CONFIDENT => 'blue',
            self::LIKELY => 'amber',
            self::UNKNOWN => 'red',
        };
    }
}
