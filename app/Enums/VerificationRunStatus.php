<?php

namespace App\Enums;

enum VerificationRunStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case PASSED = 'passed';
    case FAILED = 'failed';
}
