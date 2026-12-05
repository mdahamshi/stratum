<?php

namespace App\Enums;

enum AlertType: string
{
    case VOLUME_GROWTH = 'volume_growth';
    case DISK_USAGE = 'disk_usage';
    case REQUIRED_MOUNT_GONE = 'required_mount_gone';
    case NEW_MOUNTS = 'new_mounts';
    case NEW_APPS = 'new_apps';
    case BACKUP_FAILED = 'backup_failed';
    case RESTORE_FAILED = 'restore_failed';
    case VERIFICATION_FAILED = 'verification_failed';
    case RESTORE_COMPLETED = 'restore_completed';
    case SERVER_UNREACHABLE = 'server_unreachable';

    public function label(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'Volume Growth',
            self::DISK_USAGE => 'Disk Usage',
            self::REQUIRED_MOUNT_GONE => 'Required Mount Gone',
            self::NEW_MOUNTS => 'New Mounts',
            self::NEW_APPS => 'New Apps',
            self::BACKUP_FAILED => 'Backup Failed',
            self::RESTORE_FAILED => 'Restore Failed',
            self::VERIFICATION_FAILED => 'Verification Failed',
            self::RESTORE_COMPLETED => 'Restore Completed',
            self::SERVER_UNREACHABLE => 'Server Unreachable',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::VOLUME_GROWTH => 'amber',
            self::DISK_USAGE => 'red',
            self::REQUIRED_MOUNT_GONE => 'red',
            self::NEW_MOUNTS => 'amber',
            self::NEW_APPS => 'amber',
            self::BACKUP_FAILED => 'red',
            self::RESTORE_FAILED => 'red',
            self::VERIFICATION_FAILED => 'red',
            self::RESTORE_COMPLETED => 'teal',
            self::SERVER_UNREACHABLE => 'red',
        };
    }
}
