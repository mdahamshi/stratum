<?php

namespace App\Enums;

enum SizeUnresolvedReason: string
{
    case DOCKER_INTERNAL_PATH = 'docker_internal_path';
    case DU_NO_DATA = 'du_no_data';
    case DU_TIMED_OUT = 'du_timed_out';
    case DF_TIMED_OUT = 'df_timed_out';
    case VOLUME_MISSING_FROM_DF = 'volume_missing_from_df';
    case VOLUME_NAME_NULL = 'volume_name_null';
    case TMPFS = 'tmpfs';

    public function label(): string
    {
        return match ($this) {
            self::DOCKER_INTERNAL_PATH => 'Docker-internal path, not readable by SSH user',
            self::DU_NO_DATA => 'Path unreadable or no size reported',
            self::DU_TIMED_OUT => 'Size check timed out',
            self::DF_TIMED_OUT => 'Volume scan timed out',
            self::VOLUME_MISSING_FROM_DF => 'Not found in Docker volume scan',
            self::VOLUME_NAME_NULL => 'Unknown volume',
            self::TMPFS => 'Ephemeral, never sized',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::DOCKER_INTERNAL_PATH => 'zinc',
            self::DU_NO_DATA => 'zinc',
            self::DU_TIMED_OUT => 'amber',
            self::DF_TIMED_OUT => 'amber',
            self::VOLUME_MISSING_FROM_DF => 'zinc',
            self::VOLUME_NAME_NULL => 'zinc',
            self::TMPFS => 'zinc',
        };
    }
}
