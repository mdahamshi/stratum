<?php

namespace App\Enums;

enum AlertType: string
{
    case VOLUME_GROWTH = 'volume_growth';
    case DISK_USAGE = 'disk_usage';
    case REQUIRED_MOUNT_GONE = 'required_mount_gone';

    public function label(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'Volume Growth',
            self::DISK_USAGE => 'Disk Usage',
            self::REQUIRED_MOUNT_GONE => 'Required Mount Gone',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'amber',
            self::DISK_USAGE => 'red',
            self::REQUIRED_MOUNT_GONE => 'red',
        };
    }
}
