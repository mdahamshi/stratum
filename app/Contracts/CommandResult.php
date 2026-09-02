<?php

namespace App\Contracts;

/**
 * Immutable value object representing the result of a command executed on a remote server.
 *
 * @param  int  $exitCode  Process exit code (0 = success)
 * @param  string  $stdout  Standard output
 * @param  string  $stderr  Standard error output
 */
readonly class CommandResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout = '',
        public string $stderr = '',
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }
}
