<?php

namespace App\Enums;

enum BackupPhase: string
{
    case DUMPING_DATABASES = 'dumping_databases';
    case STAGING_COMPOSE = 'staging_compose';
    case BACKING_UP = 'backing_up';
    case FINALIZING = 'finalizing';

    public function label(): string
    {
        return match ($this) {
            self::DUMPING_DATABASES => __('Dumping databases'),
            self::STAGING_COMPOSE => __('Staging compose'),
            self::BACKING_UP => __('Backing up'),
            self::FINALIZING => __('Finalizing'),
        };
    }
}
