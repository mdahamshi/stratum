<?php

namespace App\Enums;

enum RunState: string
{
    case IN_FLIGHT = 'in_flight';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELED = 'canceled';

    public function label(): string
    {
        return match ($this) {
            self::IN_FLIGHT => 'In flight',
            self::SUCCEEDED => 'Succeeded',
            self::FAILED => 'Failed',
            self::CANCELED => 'Canceled',
        };
    }
}
