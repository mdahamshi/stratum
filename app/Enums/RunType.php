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
            self::BACKUP => __('Backup'),
            self::RESTORE => __('Restore'),
            self::VERIFICATION => __('Verification'),
            self::DEPLOYMENT => __('Deployment'),
        };
    }
}
