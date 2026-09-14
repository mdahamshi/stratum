<?php

namespace App\Enums;

enum AlertType: string
{
    case VOLUME_GROWTH = 'volume_growth';
    case DISK_USAGE = 'disk_usage';

    public function label(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'Volume Growth',
            self::DISK_USAGE => 'Disk Usage',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'amber',
            self::DISK_USAGE => 'red',
        };
    }
}
