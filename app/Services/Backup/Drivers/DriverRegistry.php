<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;

class DriverRegistry
{
    /**
     * @return array<string, BackupDriverDefinition>
     */
    public static function all(): array
    {
        return [
            BackupDriver::S3->value => new S3CompatibleDriverDefinition(BackupDriver::S3, false, 'us-east-1', 'Amazon S3', 'orange'),
            BackupDriver::R2->value => new S3CompatibleDriverDefinition(BackupDriver::R2, true, 'auto', 'Cloudflare R2', 'blue'),
            BackupDriver::WASABI->value => new S3CompatibleDriverDefinition(BackupDriver::WASABI, true, null, 'Wasabi', 'green'),
            BackupDriver::MINIO->value => new S3CompatibleDriverDefinition(BackupDriver::MINIO, true, null, 'MinIO', 'purple'),
            BackupDriver::HETZNER->value => new S3CompatibleDriverDefinition(BackupDriver::HETZNER, true, null, 'Hetzner', 'gray'),
            BackupDriver::RUSTFS->value => new S3CompatibleDriverDefinition(BackupDriver::RUSTFS, true, 'us-east-1', 'RustFS', 'teal'),
            BackupDriver::B2->value => new B2DriverDefinition(BackupDriver::B2, false, null, 'Backblaze B2', 'red'),
        ];
    }

    public static function for(BackupDriver $driver): BackupDriverDefinition
    {
        return self::all()[$driver->value];
    }
}
