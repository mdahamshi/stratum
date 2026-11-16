<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Enums\RestoreTestFailureClass;
use App\Exceptions\TimeoutException;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Support\ShellQuote;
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
    public function runAndPoll(Server $server, string $containerName, string $launchCommand, PollOptions $options, ?string $image = null): ContainerPollResult
    {
        // Image preflight: when an image is supplied, make sure it is present on
        // the target host before we ever issue `docker run`. A missing image is
        // pulled (bounded by the pull budget); a failed/timeout pull returns an
        // `image_failed` result and `docker run` is never issued.
        if ($image !== null && $image !== '') {
            $quotedImage = ShellQuote::quote($image);
            $pullBudget = (int) Config::get('restore.image_pull_timeout_seconds', 600);

            try {
                $inspectResult = $this->executor->execute($server, "docker image inspect {$quotedImage}", $pullBudget);
            } catch (TimeoutException $e) {
                return ContainerPollResult::imageFailed($image, 'docker image inspect timed out');
            }

            if ($inspectResult->failed()) {
                try {
                    $pullResult = $this->executor->execute($server, "docker pull {$quotedImage}", $pullBudget);
                } catch (TimeoutException $e) {
                    return ContainerPollResult::imageFailed($image, $e->getMessage());
                }

                if ($pullResult->failed()) {
                    return ContainerPollResult::imageFailed($image, $pullResult->stderr);
                }
            }
        }

        // Pre-cleanup: remove any leftover container with the same name
        $this->cleanupContainer($server, $containerName);

        // Launch the container. The timeout bounds only the `docker run` create/start
        // call; it does not bound the container's runtime (that is the poll loop's
        // job). A hang here surfaces as `launch_timed_out` rather than an SSH
        // timeout bubbling up untyped.
        $launchTimeout = (int) Config::get('restore.container_launch_timeout_seconds', 120);

        try {
            $launchResult = $this->executor->execute($server, $launchCommand, $launchTimeout);
        } catch (TimeoutException $e) {
            // Only classify as launch_timed_out when the caller explicitly opts in
            // (RestoreTestRunner via PollOptions::forHealthCheck()). All other
            // callers must receive the exception to preserve their error contracts.
            if (! $options->classifyLaunchTimeout) {
                throw $e;
            }

            // A connection-shaped timeout means the SSH session/channel died; it
            // must keep propagating so existing callers and leak regressions
            // behave as before. Check before cleanup: an unreachable host must
            // not pay a second ~30s connect on a doomed cleanup. Every other
            // launch TimeoutException (including the transport's "SSH command
            // timed out: ..." form used in production) is classified as a
            // bounded launch timeout.
            if (str_starts_with($e->getMessage(), 'SSH connection to ')) {
                throw $e;
            }

            $this->cleanupContainer($server, $containerName);

            return ContainerPollResult::launchTimedOut($launchTimeout);
        }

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
        $indeterminate = false;

        while (true) {
            // Check max run time
            if (time() - $startTime >= $maxRunSeconds) {
                // Kill the container on timeout if requested — but never when the
                // last observed state was indeterminate (unknown state never
                // destroys: no kill, no cleanup on a possibly-live container).
                if ($options->killOnTimeout && ! $indeterminate) {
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
                $indeterminate = true;
                usleep($pollIntervalMs * 1000);

                continue;
            }

            // An inspect that does not yield a parseable running state is
            // indeterminate (e.g. docker daemon restart mid-poll): retry within
            // the existing timeout budget exactly like TimeoutException. A
            // parseable running:false keeps today's semantics (container gone).
            $stdout = trim($result->stdout);
            $decoded = json_decode($result->stdout, true);
            if ($result->failed() || $stdout === '' || ! is_array($decoded)) {
                $indeterminate = true;
                usleep($pollIntervalMs * 1000);

                continue;
            }

            $indeterminate = false;
            $state = ResticJsonParser::parseContainerStateExtended($result->stdout);
            $lastState = $state;

            if (! $state['running']) {
                return ContainerPollResult::exited($state);
            }

            // onPoll: progress capture hook, invoked once per iteration while running
            if ($options->onPoll !== null) {
                try {
                    ($options->onPoll)();
                } catch (\Throwable) {
                    // Progress capture must never fail the run
                }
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
 * Result of a container poll operation.
 */
class ContainerPollResult
{
    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed?: bool}  $state
     */
    public function __construct(
        public bool $timed_out,
        public int $exit_code,
        public ?string $health_status,
        public array $state,
        public ?string $launch_error = null,
        public bool $oom_killed = false,
    ) {}

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed?: bool}  $state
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
            oom_killed: (bool) ($state['oom_killed'] ?? false),
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed?: bool}|null  $lastState
     */
    public static function timedOut(?array $lastState): self
    {
        return new self(
            timed_out: true,
            exit_code: -1,
            health_status: 'timeout',
            state: $lastState ?? ['running' => true, 'exit_code' => null, 'health' => null, 'oom_killed' => false],
            oom_killed: (bool) ($lastState['oom_killed'] ?? false),
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed?: bool}  $state
     */
    public static function healthy(array $state): self
    {
        return new self(
            timed_out: false,
            exit_code: 0,
            health_status: 'healthy',
            state: $state,
            oom_killed: (bool) ($state['oom_killed'] ?? false),
        );
    }

    /**
     * @param  array{running: bool, exit_code: int|null, health: array{status: string, failing_streak: int|null, log: array<array{start: string, end: string, exit_code: int, output: string}>}|null, oom_killed?: bool}  $state
     */
    public static function unhealthy(array $state): self
    {
        return new self(
            timed_out: false,
            exit_code: $state['exit_code'] ?? 1,
            health_status: 'unhealthy',
            state: $state,
            oom_killed: (bool) ($state['oom_killed'] ?? false),
        );
    }

    public static function launchFailed(string $stderr): self
    {
        return new self(
            timed_out: false,
            exit_code: -1,
            health_status: 'launch_failed',
            state: ['running' => false, 'exit_code' => -1, 'health' => null, 'oom_killed' => false],
            launch_error: $stderr,
            oom_killed: false,
        );
    }

    public static function launchTimedOut(int $timeoutSeconds): self
    {
        return new self(
            timed_out: false,
            exit_code: -1,
            health_status: 'launch_timed_out',
            state: ['running' => false, 'exit_code' => -1, 'health' => null, 'oom_killed' => false],
            launch_error: "docker run did not return within {$timeoutSeconds}s",
            oom_killed: false,
        );
    }

    public static function imageFailed(string $image, string $detail): self
    {
        return new self(
            timed_out: false,
            exit_code: -1,
            health_status: 'image_failed',
            state: ['running' => false, 'exit_code' => -1, 'health' => null, 'oom_killed' => false],
            launch_error: 'image '.$image.' could not be prepared: '.ResticJsonParser::tailErrorOutput($detail),
            oom_killed: false,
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

    public function failureClass(): ?RestoreTestFailureClass
    {
        if ($this->health_status === 'image_failed') {
            return RestoreTestFailureClass::ImagePrepare;
        }

        if ($this->health_status === 'launch_timed_out') {
            return RestoreTestFailureClass::ContainerCreate;
        }

        if ($this->health_status === 'launch_failed') {
            $launchError = (string) ($this->launch_error ?? '');

            if (preg_match('/pull access denied|manifest unknown|no such image|unable to find image|unauthorized/i', $launchError) === 1) {
                return RestoreTestFailureClass::ImagePrepare;
            }

            return RestoreTestFailureClass::ContainerCreate;
        }

        if ($this->health_status === 'unhealthy') {
            return RestoreTestFailureClass::Readiness;
        }

        if ($this->timed_out
            && $this->state['running'] === true
            && $this->state['health'] !== null) {
            return RestoreTestFailureClass::Readiness;
        }

        if ($this->state['running'] === false && $this->exit_code !== 0) {
            return RestoreTestFailureClass::ContainerStart;
        }

        if ($this->state['running'] === false && $this->state['health'] !== null) {
            return RestoreTestFailureClass::Readiness;
        }

        return null;
    }
}
