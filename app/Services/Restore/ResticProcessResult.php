<?php

namespace App\Services\Restore;

/**
 * Result of a restic process execution via ResticProcessRunner.
 *
 * Carries the exit code, stdout, stderr, and a timed-out flag. This is a
 * plain value object — no behavior, just data.
 */
final class ResticProcessResult
{
    /**
     * @param  int  $exitCode  Process exit code (negative on signal, null if timed out)
     * @param  string  $stdout  Captured stdout
     * @param  string  $stderr  Captured stderr
     * @param  bool  $timedOut  Whether the process was terminated due to timeout
     */
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly bool $timedOut = false,
    ) {}

    /**
     * Create a result representing a timeout.
     */
    public static function timeout(string $stdout = '', string $stderr = ''): self
    {
        return new self(-1, $stdout, $stderr, true);
    }

    /**
     * Whether the process exited successfully (exit code 0).
     */
    public function isSuccessful(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut;
    }
}
