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
    case RUSTFS = 'rustfs';
}
