<?php

namespace App\Services\Reaping;

enum CompletedAtStamp: string
{
    case OriginalStart = 'original-start';
    case Now = 'now';
}
