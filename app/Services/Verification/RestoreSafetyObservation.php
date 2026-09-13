<?php

namespace App\Services\Verification;

use App\Enums\LxcMountOutcome;

/**
 * Observation data for restore safety evaluation.
 *
 * Captures the post-restore state needed to evaluate the Proxmox-specific
 * restore-safety procedure check (verification-model.md §3).
 */
final class RestoreSafetyObservation
{
    public function __construct(
        public readonly bool $healthCheckPassed,
        public readonly bool $excludedLeakedIntoRestore,
        public readonly ?LxcMountOutcome $lxcMountOutcome,
    ) {}
}
