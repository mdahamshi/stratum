<?php

namespace App\Enums;

enum Policy: string
{
    case REQUIRED = 'required';
    case EXCLUDE = 'exclude';
    case REVIEW = 'review';
    case ASK = 'ask';
}
