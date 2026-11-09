<?php

namespace App\Services\Deploy;

use App\Data\Deploy\StackPlanIssue;
use InvalidArgumentException;

class StackPlanBuildException extends InvalidArgumentException
{
    public function __construct(
        public readonly StackPlanIssue $issue,
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
