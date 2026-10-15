<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Exceptions\TimeoutException;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use Closure;
use Illuminate\Support\Facades\Config;

/**
 * Owns the remote container poll loop and cleanup idiom.
 *
 * Consolidates the three duplicated poll loops from DatabaseDumpEngine, ResticWrapper,
 * and RestoreTestRunner (AUD-04-05). The probe owns:
 * - The start-time budget and poll interval
 * - The docker inspect --format '{{json .State}}' loop
 * - The ResticJsonParser state decode (extended for health)
 * - The docker rm -f {name} 2>/dev/null || true cleanup idiom (via cleanupContainer)
 * - Optional heartbeat of a Backup or Restore row on each iteration
 *
 * Callers are responsible for calling cleanupContainer in a finally block after
 * reading any necessary logs (e.g., restic JSON output).
 */
class RemoteContainerProbe
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Run a detached container and poll until it exits or times out.
     *
     * Does NOT perform post-cleanup — caller must call cleanupContainer in a finally
     * block after reading logs (e.g., for restic JSON parsing).
     *
     * @param  string  $containerName  Unique container name (used for inspect/logs/cleanup)
     * @param  string  $launchCommand  Full `docker run -d --name {$containerName} ...` command
     * @param  PollOptions  $options  Timeout, interval, heartbeat, health-check behavior
     * @return ContainerPollResult Exit code, timed_out flag, health status, and raw state
     */
    public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options): ContainerPollResult
    {
        // Pre-cleanup: remove any leftover container with the same name
        $this->cleanupContainer($server, $containerName);

        // Launch the container
        $launchResult = $this->executor->execute($server, $launchCommand);

        if ($launchResult->failed()) {
            // Cleanup on launch failure (container may not have been created, but best effort)
            $this->cleanupContainer($server, $containerName);

            return ContainerPollResult::launchFailed($launchResult->stderr);
        }

        $containerId = trim($launchResult->stdout);

        // Poll until completion
        $pollResult = $this->pollContainer($server, $containerName, $containerId, $options);

        // NOTE: Post-cleanup is caller's responsibility (in finally block after reading logs)
        return $pollResult;
    }

    /**
     * Poll an already-running container until it exits or times out.
     *
     * Useful when the container was launched externally. Does NOT perform post-cleanup.
     *
     * @param  string  $containerName  Container name for inspect/logs/cleanup
     * @param  string  $containerId  Container ID from docker run
     */
    public function pollExisting(Server $server, string $containerName, string $containerId, PollOptions $options): ContainerPollResult
    {
        $pollResult = $this->pollContainer($server, $containerName, $containerId, $options);

        // NOTE: Post-cleanup is caller's responsibility
        return $pollResult;
    }

    /**
     * Best-effort container cleanup. Never throws.
     */
    public function cleanupContainer(Server $server, string $containerName): void
    {
        try {
            $this->executor->execute($server, "docker rm -f {$containerName} 2>/dev/null || true");
        } catch (\Throwable) {
            // Best effort only — the container may not exist, host may be unreachable, etc.
        }
    }

    /**
     * Core poll loop: inspect container state until not running or timeout.
     */
    private function pollContainer(Server $server, string $containerName, string $containerId, PollOptions $options): ContainerPollResult
    {
        $pollIntervalMs = $options->pollIntervalMs ?? Config::get('backup.poll_interval_ms');
        $maxRunSeconds = $options->maxRunSeconds ?? Config::get('backup.max_run_seconds');
        $startTime = time();

        $lastState = null;

        while (true) {
            // Check max run time
            if (time() - $startTime >= $maxRunSeconds) {
                // Kill the container on timeout if requested
                if ($options->killOnTimeout) {
                    try {
                        $this->executor->execute($server, "docker kill {$containerName} 2>/dev/null || true");
                    } catch (\Throwable) {
                        // Best effort
                    }
                }

                return ContainerPollResult::timedOut($lastState);
            }

            // Heartbeat: touch the row's updated_at before the round trip
            if ($options->heartbeat !== null) {
                ($options->heartbeat)();
            }

            try {
                $result = $this->executor->execute($server, "docker inspect --format '{{json .State}}' {$containerName}");
            } catch (TimeoutException) {
                // Session dropped, executor will reconnect on next call
                // Retry after usleep - no tight reconnect loop
                usleep($pollIntervalMs * 1000);

                continue;
            }

            $state = ResticJsonParser::parseContainerStateExtended($result->stdout);
            $lastState = $state;

            if (! $state['running']) {
                return ContainerPollResult::exited($state);
            }

            // Health check logic: if container has a health check, evaluate it
            if ($options->checkHealth && $state['health'] !== null) {
                $healthStatus = $state['health']['status'];

                if ($healthStatus === 'healthy') {
                    return ContainerPollResult::healthy($state);
                }

                if ($healthStatus === 'unhealthy') {
                    return ContainerPollResult::unhealthy($state);
                }

                // Still starting or running — keep polling
                // Fall through to usleep before next iteration
            }

            // No health check or health check disabled — wait for container to exit
            // usleep before next iteration
            usleep($pollIntervalMs * 1000);
        }
    }
}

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
    ) {}

    /** Default options for backup/restic operations (heartbeats backup row). */
    public static function forBackup(int $backupId): self
    {
        return new self(
            maxRunSeconds: Config::get('backup.max_run_seconds'),
            pollIntervalMs: Config::get('backup.poll_interval_ms'),
            heartbeat: fn () => Backup::whereKey($backupId)->update(['updated_at' => now()]),
        );
    }

    /** Default options for restore operations (heartbeats restore row). */
    public static function forRestore(int $restoreId): self
    {
        return new self(
            maxRunSeconds: Config::get('backup.max_run_seconds'),
            pollIntervalMs: Config::get('backup.poll_interval_ms'),
            heartbeat: fn () => Restore::whereKey($restoreId)->update(['updated_at' => now()]),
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

/**
 * Result of a container poll operation.
 */
class ContainerPollResult
{
    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null}  $state
     */
    public function __construct(
        public bool $timed_out,
        public int $exit_code,
        public ?string $health_status,
        public array $state,
        public ?string $launch_error = null,
    ) {}

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null}  $state
     */
    public static function exited(array $state): self
    {
        $exitCode = $state['exit_code'] ?? -1;
        $health = $state['health'] ?? null;
        $healthStatus = $health ? $health['status'] : 'exited';

        return new self(
            timed_out: false,
            exit_code: $exitCode,
            health_status: $healthStatus,
            state: $state,
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null}|null  $lastState
     */
    public static function timedOut(?array $lastState): self
    {
        return new self(
            timed_out: true,
            exit_code: -1,
            health_status: 'timeout',
            state: $lastState ?? ['running' => true, 'exit_code' => null, 'health' => null],
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null}  $state
     */
    public static function healthy(array $state): self
    {
        return new self(
            timed_out: false,
            exit_code: 0,
            health_status: 'healthy',
            state: $state,
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null}  $state
     */
    public static function unhealthy(array $state): self
    {
        return new self(
            timed_out: false,
            exit_code: $state['exit_code'] ?? 1,
            health_status: 'unhealthy',
            state: $state,
        );
    }

    public static function launchFailed(string $stderr): self
    {
        return new self(
            timed_out: false,
            exit_code: -1,
            health_status: 'launch_failed',
            state: ['running' => false, 'exit_code' => -1, 'health' => null],
            launch_error: $stderr,
        );
    }

    public function isSuccess(): bool
    {
        return ! $this->timed_out
            && $this->exit_code === 0
            && ! in_array($this->health_status, ['unhealthy', 'launch_failed'], true);
    }

    public function isHealthy(): bool
    {
        return $this->health_status === 'healthy';
    }
}
