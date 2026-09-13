<?php

namespace App\Enums;

enum VerificationRunStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case PASSED = 'passed';
    case FAILED = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => 'Queued',
            self::RUNNING => 'Running',
            self::PASSED => 'Passed',
            self::FAILED => 'Failed',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::QUEUED => 'zinc',
            self::RUNNING => 'blue',
            self::PASSED => 'emerald',
            self::FAILED => 'red',
        };
    }
}
