<?php

namespace App\Enums;

enum BackupDriver: string
{
    case S3 = 's3';
    case B2 = 'b2';
    case R2 = 'r2';
    case WASABI = 'wasabi';
    case MINIO = 'minio';
    case HETZNER = 'hetzner';

    public function resticBackend(): string
    {
        return match ($this) {
            self::S3, self::R2, self::WASABI, self::MINIO, self::HETZNER => 's3',
            self::B2 => 'b2',
        };
    }

    public function requiresEndpoint(): bool
    {
        return match ($this) {
            self::S3 => false,
            self::R2, self::WASABI, self::MINIO, self::HETZNER, self::B2 => true,
        };
    }
}
