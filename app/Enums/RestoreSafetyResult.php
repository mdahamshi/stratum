<?php

namespace App\Enums;

enum RestoreSafetyResult: string
{
    case PASS = 'pass';
    case FAIL = 'fail';
    case NEUTRAL = 'neutral';
}
