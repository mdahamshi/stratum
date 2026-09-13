<?php

namespace App\Services\Verification;

use App\Enums\LxcMountOutcome;
use App\Enums\ProxmoxGuestType;
use App\Enums\RestoreSafetyResult;
use App\Models\DiskLayoutAdvisory;

/**
 * Pure read-only domain service that evaluates the Proxmox-specific
 * restore-safety procedure check (verification-model.md §3).
 *
 * Branches on guest type (VM vs LXC). Called by the verified restore test
 * flow (RestoreTestRunner); its result feeds the Recovery Score's
 * restore-safety component. Not a standing daily check.
 *
 * @see EscalationResolver for pure evaluate() precedent
 */
final class RestoreSafetyChecker
{
    /**
     * Evaluate the restore safety outcome.
     *
     * @param  ?DiskLayoutAdvisory  $advisory  Null → NEUTRAL (not applicable)
     * @param  ?ProxmoxGuestType  $guestType  Null → FAIL closed (never NEUTRAL, which would fold 10 safe points)
     * @param  RestoreSafetyObservation  $observation  Post-restore observations
     */
    public function evaluate(
        ?DiskLayoutAdvisory $advisory,
        ?ProxmoxGuestType $guestType,
        RestoreSafetyObservation $observation,
    ): RestoreSafetyOutcome {
        if ($advisory === null) {
            return new RestoreSafetyOutcome(RestoreSafetyResult::NEUTRAL, ['No escalated advisory present']);
        }

        if ($guestType === null) {
            return new RestoreSafetyOutcome(RestoreSafetyResult::FAIL, ['Guest type unknown']);
        }

        return match ($guestType) {
            ProxmoxGuestType::VM => $this->evaluateVm($observation),
            ProxmoxGuestType::LXC => $this->evaluateLxc($observation),
        };
    }

    /**
     * VM branch: excluded disk recreated empty, remounted, app regenerated cache
     * without manual intervention.
     *
     * Pass = !excludedLeakedIntoRestore AND healthCheckPassed
     */
    private function evaluateVm(RestoreSafetyObservation $observation): RestoreSafetyOutcome
    {
        $reasons = [];

        if ($observation->excludedLeakedIntoRestore) {
            $reasons[] = 'Excluded data leaked into restore';
        }

        if (! $observation->healthCheckPassed) {
            $reasons[] = 'Health check failed';
        }

        if ($reasons === []) {
            return new RestoreSafetyOutcome(RestoreSafetyResult::PASS, []);
        }

        return new RestoreSafetyOutcome(RestoreSafetyResult::FAIL, $reasons);
    }

    /**
     * LXC branch: mount point survived restore OR was correctly recreated per
     * documented procedure, with explicit confirmation the data that should have
     * been excluded was NOT silently wiped along with data that should not have been.
     *
     * The LXC pass condition intentionally does NOT require healthCheckPassed.
     * Per verification-model.md §3, the LXC wording focuses solely on mount
     * survival/recreation and exclusion integrity — the health check is a
     * container-level concern covered by the separate verified-restore-test
     * component (§2, 20 points). The VM branch requires it because "app
     * regenerated cache without manual intervention" implies the app must boot
     * successfully after the excluded disk is recreated.
     *
     * Pass = !excludedLeakedIntoRestore AND lxcMountOutcome ∈ {SURVIVED, RECREATED_PER_PROCEDURE}
     */
    private function evaluateLxc(RestoreSafetyObservation $observation): RestoreSafetyOutcome
    {
        $reasons = [];

        if ($observation->excludedLeakedIntoRestore) {
            $reasons[] = 'Excluded data leaked into restore';
        }

        if ($observation->lxcMountOutcome === null) {
            $reasons[] = 'LXC mount outcome not observed';
        } elseif ($observation->lxcMountOutcome === LxcMountOutcome::SILENTLY_WIPED) {
            $reasons[] = 'Mount point silently wiped';
        }

        if ($reasons === []) {
            return new RestoreSafetyOutcome(RestoreSafetyResult::PASS, []);
        }

        return new RestoreSafetyOutcome(RestoreSafetyResult::FAIL, $reasons);
    }
}
