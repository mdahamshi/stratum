<?php

namespace App\Services;

use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Models\Restore;
use App\Services\Restore\CanceledRestoreException;
use Closure;
use Illuminate\Support\Facades\Config;

/**
 * Configuration options for the poll loop.
 */
class PollOptions
{
    public function __construct(
        /** Maximum run time in seconds. Default: backup.max_run_seconds (7200) */
        public ?int $maxRunSeconds = null,

        /** Poll interval in milliseconds. Default: backup.poll_interval_ms (5000) */
        public ?int $pollIntervalMs = null,

        /** Optional heartbeat callable. Called before each poll iteration. */
        public ?Closure $heartbeat = null,

        /** Whether to check container health status (HEALTHCHECK). Default: false */
        public bool $checkHealth = false,

        /** Whether to kill the container on timeout. Default: true */
        public bool $killOnTimeout = true,

        /** Optional closure invoked once per poll iteration after the running check. */
        public ?Closure $onPoll = null,

        /**
         * Whether to classify a launch TimeoutException as a typed `launch_timed_out`
         * result instead of letting it propagate.
         *
         * This opt-in is ONLY for the verified restore test path (RestoreTestRunner via
         * PollOptions::forHealthCheck()). All other callers (ResticWrapper,
         * DatabaseDumpEngine, ComposeStackLauncher) must let launch timeouts bubble as
         * exceptions so their existing error handling contracts are preserved.
         *
         * Default: false
         */
        public bool $classifyLaunchTimeout = false,
    ) {}

    /** Default options for backup/restic operations (heartbeats backup row). */
    public static function forBackup(int $backupId, ?Closure $onPoll = null): self
    {
        return new self(
            maxRunSeconds: Config::get('backup.max_run_seconds'),
            pollIntervalMs: Config::get('backup.poll_interval_ms'),
            heartbeat: fn () => Backup::whereKey($backupId)->update(['updated_at' => now()]),
            onPoll: $onPoll,
        );
    }

    /** Default options for restore operations (heartbeats restore row). */
    public static function forRestore(int $restoreId, ?Closure $onPoll = null): self
    {
        return new self(
            maxRunSeconds: Config::get('backup.max_run_seconds'),
            pollIntervalMs: Config::get('backup.poll_interval_ms'),
            heartbeat: function () use ($restoreId): void {
                // This closure is shared: ResticWrapper's backup-side polling
                // passes `restoreId ?? 0` through the same forRestore heartbeat,
                // so a zero id means a backup poll — skip the cancel check and
                // heartbeat the row as before.
                if ($restoreId > 0) {
                    $restore = Restore::find($restoreId);
                    if ($restore !== null && $restore->status === RestoreStatus::CANCELED) {
                        throw new CanceledRestoreException("Restore #{$restoreId} was canceled");
                    }
                }
                Restore::whereKey($restoreId)->update(['updated_at' => now()]);
            },
            onPoll: $onPoll,
        );
    }

    /** Options for health-check polling (RestoreTestRunner). */
    public static function forHealthCheck(?int $timeoutSeconds = null, ?int $pollIntervalMs = null): self
    {
        return new self(
            maxRunSeconds: $timeoutSeconds ?? Config::get('verification.health_check_timeout_seconds'),
            pollIntervalMs: $pollIntervalMs ?? Config::get('verification.poll_interval_ms'),
            checkHealth: true,
            killOnTimeout: false, // RestoreTestRunner doesn't kill on timeout, just returns timeout status
            classifyLaunchTimeout: true, // Opt-in: classify launch timeout as typed result for restore test
        );
    }

    /** Options for simple polling without heartbeat or health check. */
    public static function simple(?int $timeoutSeconds = null, ?int $pollIntervalMs = null): self
    {
        return new self(
            maxRunSeconds: $timeoutSeconds ?? Config::get('backup.max_run_seconds'),
            pollIntervalMs: $pollIntervalMs ?? Config::get('backup.poll_interval_ms'),
        );
    }
}
