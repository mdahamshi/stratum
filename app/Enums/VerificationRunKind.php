<?php

namespace App\Enums;

enum VerificationRunKind: string
{
    case INTEGRITY = 'integrity';
    case RESTORE_TEST = 'restore_test';
    case RESTORE_SAFETY = 'restore_safety';
}
