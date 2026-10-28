<?php

namespace App\Enums;

enum DeploymentStatus: string
{
    case PENDING = 'pending';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('Pending'),
            self::RUNNING => __('Running'),
            self::SUCCEEDED => __('Succeeded'),
            self::FAILED => __('Failed'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PENDING => 'gray',
            self::RUNNING => 'blue',
            self::SUCCEEDED => 'teal',
            self::FAILED => 'red',
        };
    }
}
