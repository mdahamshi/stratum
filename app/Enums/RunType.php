<?php

namespace App\Enums;

enum RunType: string
{
    case BACKUP = 'backup';
    case RESTORE = 'restore';
    case VERIFICATION = 'verification';
    case DEPLOYMENT = 'deployment';

    public function label(): string
    {
        return match ($this) {
            self::BACKUP => 'Backup',
            self::RESTORE => 'Restore',
            self::VERIFICATION => 'Verification',
            self::DEPLOYMENT => 'Deployment',
        };
    }
}
