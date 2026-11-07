<?php

namespace App\Exceptions;

use App\Enums\RestoreTestFailureClass;
use RuntimeException;

class RestoreTestStageException extends RuntimeException
{
    public function __construct(
        public readonly RestoreTestFailureClass $failureClass,
        \Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}
