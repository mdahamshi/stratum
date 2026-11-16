<?php

namespace App\Enums;

enum RunState: string
{
    case IN_FLIGHT = 'in_flight';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELED = 'canceled';
    case SKIPPED = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::IN_FLIGHT => __('In flight'),
            self::SUCCEEDED => __('Succeeded'),
            self::FAILED => __('Failed'),
            self::CANCELED => __('Canceled'),
            self::SKIPPED => __('Skipped'),
        };
    }
}
