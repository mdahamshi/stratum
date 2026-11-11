<?php

namespace App\Enums;

enum VerificationRunStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case PASSED = 'passed';
    case FAILED = 'failed';
    case CANCELED = 'canceled';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => __('Queued'),
            self::RUNNING => __('Running'),
            self::PASSED => __('Passed'),
            self::FAILED => __('Failed'),
            self::CANCELED => __('Canceled'),
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::QUEUED => 'zinc',
            self::RUNNING => 'blue',
            self::PASSED => 'teal',
            self::FAILED => 'red',
            self::CANCELED => 'amber',
        };
    }
}
