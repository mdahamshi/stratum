<?php

namespace App\Enums;

enum LxcMountOutcome: string
{
    case SURVIVED = 'survived';
    case RECREATED_PER_PROCEDURE = 'recreated_per_procedure';
    case SILENTLY_WIPED = 'silently_wiped';
}
