<?php

namespace App\Services\Verification;

use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\BackupPlan;
use App\Models\VerificationRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class VerificationCadence
{
    public function integrityIntervalMinutes(BackupPlan $plan): int
    {
        return $plan->verification_integrity_interval_minutes
            ?? config('verification.integrity_interval_minutes', 360);
    }

    public function restoreTestIntervalMinutes(BackupPlan $plan): int
    {
        return $plan->verification_restore_interval_minutes
            ?? config('verification.restore_test_interval_minutes', 10080);
    }

    public function stalenessWindowMinutes(BackupPlan $plan): int
    {
        return $this->restoreTestIntervalMinutes($plan)
            * config('verification.staleness_multiplier', 2);
    }

    public function isDue(BackupPlan $plan, VerificationRunKind $kind, ?CarbonInterface $now = null): bool
    {
        $now = $now ?? now();

        if (! $plan->verification_enabled) {
            return false;
        }

        if ($plan->finalized_at === null || $plan->blocked_reason !== null) {
            return false;
        }

        // Check for in-flight run (QUEUED or RUNNING) for this server + kind
        $inFlight = VerificationRun::query()
            ->where('server_id', $plan->server_id)
            ->where('kind', $kind)
            ->whereIn('status', [VerificationRunStatus::QUEUED, VerificationRunStatus::RUNNING])
            ->exists();

        if ($inFlight) {
            return false;
        }

        // Determine the interval based on kind
        $intervalMinutes = match ($kind) {
            VerificationRunKind::INTEGRITY => $this->integrityIntervalMinutes($plan),
            VerificationRunKind::RESTORE_TEST => $this->restoreTestIntervalMinutes($plan),
            default => throw new \InvalidArgumentException("Unsupported verification kind: {$kind->value}"),
        };

        // Check for completed run within the interval window
        $windowStart = $now->copy()->subMinutes($intervalMinutes);

        $recentCompleted = VerificationRun::query()
            ->where('server_id', $plan->server_id)
            ->where('kind', $kind)
            ->where('status', VerificationRunStatus::PASSED)
            ->where('completed_at', '>=', $windowStart)
            ->where('completed_at', '<=', $now)
            ->exists();

        if ($recentCompleted) {
            return false;
        }

        // Never-run or run outside window -> due
        return true;
    }

    /**
     * @return Collection<int, BackupPlan>
     */
    public function duePlans(VerificationRunKind $kind, ?CarbonInterface $now = null): Collection
    {
        $now = $now ?? now();

        // Get the latest finalized, unblocked plan per server (regardless of verification_enabled;
        // isDue() below handles that check). Eager-load server to avoid N+1 in jobs.
        $latestPlans = BackupPlan::query()
            ->whereNotNull('finalized_at')
            ->whereNull('blocked_reason')
            ->with('server')
            ->orderBy('finalized_at', 'desc')
            ->get()
            ->groupBy('server_id')
            ->map(fn ($plans) => $plans->first())
            ->values();

        return $latestPlans->filter(fn (BackupPlan $plan) => $this->isDue($plan, $kind, $now));
    }
}
