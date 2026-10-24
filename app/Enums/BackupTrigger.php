<?php

namespace App\Enums;

enum BackupTrigger: string
{
    case SCHEDULED = 'scheduled';
    case MANUAL = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::SCHEDULED => 'Scheduled',
            self::MANUAL => 'Manual',
        };
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::SCHEDULED->value => 'Scheduled',
            self::MANUAL->value => 'Manual',
        ];
    }
}
