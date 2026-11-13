<?php

namespace App\Enums;

enum RestoreStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case CANCELED = 'canceled';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => __('Queued'),
            self::RUNNING => __('Running'),
            self::COMPLETED => __('Completed'),
            self::FAILED => __('Failed'),
            self::CANCELED => __('Canceled'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::QUEUED => 'gray',
            self::RUNNING => 'blue',
            self::COMPLETED => 'teal',
            self::FAILED => 'red',
            self::CANCELED => 'amber',
        };
    }

    /** True when the restore is still in flight (queued or running). */
    public function isInFlight(): bool
    {
        return $this === self::QUEUED || $this === self::RUNNING;
    }
}
