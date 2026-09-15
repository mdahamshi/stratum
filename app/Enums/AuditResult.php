<?php

namespace App\Enums;

enum AuditResult: string
{
    case SUCCESS = 'success';
    case FAILURE = 'failure';

    public function label(): string
    {
        return match ($this) {
            self::SUCCESS => 'Success',
            self::FAILURE => 'Failure',
        };
    }
}
