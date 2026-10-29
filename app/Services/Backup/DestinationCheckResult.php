<?php

namespace App\Services\Backup;

use App\Enums\DestinationCheckStatus;
use App\Enums\DestinationProbePhase;

/**
 * Outcome of probing a backup destination for an existing restic repository.
 *
 * The ConnectionCheckResult shape, three-way instead of boolean: an
 * uninitialized destination is a *successful* probe (the caller may go on to
 * let a backup initialise it) and must be distinguishable from a real failure
 * (bad credentials, wrong passphrase, unreachable host), which is not.
 */
final class DestinationCheckResult
{
    private function __construct(
        public readonly DestinationCheckStatus $status,
        public readonly ?string $errorMessage = null,
        public readonly ?DestinationProbePhase $phase = null,
        public readonly ?int $elapsedMs = null,
    ) {}

    public static function initialized(): self
    {
        return new self(DestinationCheckStatus::INITIALIZED);
    }

    public static function uninitialized(): self
    {
        return new self(DestinationCheckStatus::UNINITIALIZED);
    }

    public static function failed(string $errorMessage): self
    {
        return new self(DestinationCheckStatus::FAILED, $errorMessage);
    }

    public static function failedAt(DestinationProbePhase $phase, int $elapsedMs, string $errorMessage): self
    {
        return new self(DestinationCheckStatus::FAILED, $errorMessage, $phase, $elapsedMs);
    }

    /**
     * The reason a FAILED probe failed; empty otherwise.
     */
    public function message(): string
    {
        return $this->errorMessage ?? __('Could not check the backup destination.');
    }
}
