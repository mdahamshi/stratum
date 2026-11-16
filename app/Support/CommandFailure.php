<?php

namespace App\Support;

use App\Contracts\CommandResult;
use App\Services\Backup\ResticJsonParser;
use RuntimeException;

/**
 * Shared epilogue for a failed remote command: tail stderr and throw.
 */
final class CommandFailure
{
    /**
     * Throw a RuntimeException with the tail of stderr unless the command succeeded.
     *
     * @throws RuntimeException If the command failed.
     */
    public static function throwUnlessSuccessful(CommandResult $result, string $context): void
    {
        if ($result->failed()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);
            throw new RuntimeException("{$context}: {$errorTail}");
        }
    }
}
