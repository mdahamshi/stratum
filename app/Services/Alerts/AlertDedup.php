<?php

namespace App\Services\Alerts;

use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\Server;

/**
 * Shared alert dedup/silence guard.
 *
 * Three inline "same key within the dedup window?" checks existed before this
 * service (AlertEvaluator::isDeduped, RemoteInventoryDriftCheck::check,
 * CollectStorageMeasurementsJob's SERVER_UNREACHABLE path). Adding a fourth
 * consumer — per-key dismissal — is the rule-of-three trigger, so the window
 * semantics and the dismissal check live here once.
 *
 * Volume growth and disk usage are deliberately NOT dismissible (delete-only):
 * they are episodic thresholds with no clean resolve event, and their 6h dedup
 * windows make recurrence less painful. Only the coverage-gap family
 * (REQUIRED_MOUNT_GONE, NEW_MOUNTS, and future NEW_APPS) carries a dismiss
 * action and a resolve-side purge that re-arms it.
 */
class AlertDedup
{
    public function silenced(Server $server, string $dedupKey, int $dedupHours): bool
    {
        $windowStart = now()->subHours($dedupHours);

        $hasRecentAlert = Alert::query()
            ->where('server_id', $server->id)
            ->where('dedup_key', $dedupKey)
            ->where('created_at', '>=', $windowStart)
            ->exists();

        if ($hasRecentAlert) {
            return true;
        }

        return AlertDismissal::query()
            ->where('server_id', $server->id)
            ->where('dedup_key', $dedupKey)
            ->exists();
    }
}
