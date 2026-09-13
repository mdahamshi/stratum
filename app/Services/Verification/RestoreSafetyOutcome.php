<?php

namespace App\Services\Verification;

use App\Enums\RestoreSafetyResult;

/**
 * Outcome of the restore safety evaluation.
 *
 * Pure decision object — the caller orchestrates persistence.
 *
 * @see verification-model.md §3
 */
final class RestoreSafetyOutcome
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public readonly RestoreSafetyResult $result,
        public readonly array $reasons,
    ) {}
}
