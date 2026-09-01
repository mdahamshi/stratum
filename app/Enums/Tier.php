<?php

namespace App\Enums;

enum Tier: string
{
    case EXPLICIT = 'explicit';
    case CONFIDENT = 'confident';
    case LIKELY = 'likely';
    case UNKNOWN = 'unknown';
}
