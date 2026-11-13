<?php

namespace App\Enums;

enum BackupTrigger: string
{
    case SCHEDULED = 'scheduled';
    case MANUAL = 'manual';
    case MIGRATION = 'migration';

    public function label(): string
    {
        return match ($this) {
            self::SCHEDULED => 'Scheduled',
            self::MANUAL => 'Manual',
            self::MIGRATION => 'Migration',
        };
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::SCHEDULED->value => 'Scheduled',
            self::MANUAL->value => 'Manual',
            self::MIGRATION->value => 'Migration',
        ];
    }
}
