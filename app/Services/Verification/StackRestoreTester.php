<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Contracts\StackRestoreTesterInterface;
use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunStatus;
use App\Exceptions\BuiltImageFidelityException;
use App\Exceptions\RestoreTestStageException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Services\Deploy\ComposeStackLauncher;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;

/**
 * Boots a restored compose stack for a verified restore test and polls it until
 * it is ready (or fails).
 *
 * Responsibilities:
 *  - pull project images via ComposeStackLauncher::pull()
 *  - start the project via ComposeStackLauncher::up()
 *  - poll `docker compose ... ps --format json` until every service with a
 *    healthcheck is healthy, no service has exited non-zero (exit-0 one-shots
 *    are allowed), and at least one application service (matched by the unit's
 *    compose_service values) is healthy or running
 *  - tear the stack down with `down -v --remove-orphans` in finally
 *
 * Returns the structured result array; throws RestoreTestStageException on
 * launch failure.
 */
final class StackRestoreTester implements StackRestoreTesterInterface
{
    protected VerificationLogCapture $logCapture;

    public function __construct(
        protected ServerExecutor $executor,
        protected ComposeCommandBuilder $compose,
        protected ComposeStackLauncher $launcher,
    ) {
        $this->logCapture = new VerificationLogCapture($executor);
    }

    /**
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<mixed>,
     *     databases: list<mixed>,
     *     verification?: bool,
     *     services?: list<array<string, mixed>>,
     * }  $project
     * @return array{status: VerificationRunStatus, health_check: string, rto_seconds: int, services: array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>, error: ?string, failure_class: ?RestoreTestFailureClass, failing_service: string|null}
     *
     * @throws RestoreTestStageException On launch failure.
     */
    public function run(Server $server, array $project, RestoreTestSubject $subject): array
    {
        $startedAt = microtime(true);
        $slug = (string) $project['slug'];
        $appServices = $this->applicationServices($subject);

        $services = [];
        $failureClass = null;
        $failingService = null;
        $errorMessage = null;
        $healthCheck = 'healthy';
        $passed = false;

        try {
            $missingServices = [];
            foreach (($project['services'] ?? []) as $service) {
                $name = $service['name'] ?? null;
                $image = $service['image'] ?? null;
                if (! is_string($name) || $name === '') {
                    continue;
                }
                if (! is_string($image) || $image === '') {
                    continue;
                }

                // Resolve the backup-time image id for this service (locally built
                // images only). Looked up from the manifest image entries by
                // compose_service, passed in via the project or the service entry.
                $backupImageId = $this->backupImageIdFor($project, $service, $name);

                $message = "Built image {$image} on the source host no longer matches this backup (backup-time image id ".($backupImageId ?? 'unknown').') - the image was rebuilt or removed since the backup; push the image to a registry to make restores verifiable.';

                $inspectResult = $this->executor->execute($server, 'docker image inspect '.ShellQuote::quote($image));
                $isBuiltImage = ! str_contains($image, '@sha256:');

                if ($isBuiltImage) {
                    if ($inspectResult->failed()) {
                        // Missing locally built image -> unverifiable, not pulled.
                        throw new BuiltImageFidelityException($message);
                    }

                    // Resolve the host image's id.
                    $idResult = $this->executor->execute($server, 'docker image inspect '.ShellQuote::quote($image)." --format '{{.Id}}'");
                    $hostImageId = $idResult->failed() ? null : trim($idResult->stdout);

                    if ($backupImageId === null
                        || $hostImageId === null
                        || $hostImageId === ''
                        || $hostImageId !== $backupImageId) {
                        throw new BuiltImageFidelityException($message);
                    }

                    // Exact backup-time bytes: keep the reference, do not pull.
                    continue;
                }

                if ($inspectResult->failed()) {
                    $missingServices[] = $name;
                }
            }

            if ($missingServices !== []) {
                try {
                    $this->launcher->pull($server, $project, $missingServices);
                } catch (\Throwable $e) {
                    $message = "image pull failed for project {$slug}: ".$e->getMessage();
                    $tail = (string) $this->launcher->lastLogTail();
                    if ($tail !== '') {
                        $message .= "\n\n".$tail;
                    }
                    throw new RestoreTestStageException(
                        RestoreTestFailureClass::ImagePrepare,
                        new \RuntimeException($message, 0, $e),
                    );
                }
            }

            try {
                $this->launcher->up($server, $project);
            } catch (\Throwable $e) {
                $message = "compose up failed for project {$slug}: ".$e->getMessage();
                $tail = (string) $this->launcher->lastLogTail();
                if ($tail !== '') {
                    $message .= "\n\n".$tail;
                }
                throw new RestoreTestStageException(
                    RestoreTestFailureClass::ComposeUp,
                    new \RuntimeException($message, 0, $e),
                );
            }

            $timeout = (int) Config::get('restore.stack_up_timeout_seconds', 300);
            $intervalMs = (int) Config::get('verification.poll_interval_ms', 1000);
            $deadline = microtime(true) + max(0, $timeout);
            $readySince = null;

            while (true) {
                $psCmd = $this->compose->build($project, 'ps --format json');

                try {
                    $result = $this->executor->execute($server, $psCmd, 60);
                } catch (TimeoutException) {
                    // Drop-tolerant: a transient SSH drop during the ps poll must
                    // not fail an otherwise healthy stack test. Mirror
                    // RemoteContainerProbe's poll-loop behaviour (catch the drop,
                    // back off one poll interval, retry) — bounded by the same
                    // stack_up_timeout deadline as the rest of the loop.
                    if (microtime(true) >= $deadline) {
                        $errorMessage = 'docker compose ps timed out (SSH)';
                        $failureClass = RestoreTestFailureClass::StackReadiness;
                        $failingService = $appServices[0] ?? $slug;
                        $healthCheck = 'timeout';
                        break;
                    }

                    usleep($intervalMs * 1000);

                    continue;
                }

                if ($result->failed()) {
                    // Treat a failed ps as a readiness failure on the stack.
                    $errorMessage = trim($result->stderr) !== '' ? trim($result->stderr) : 'docker compose ps failed';
                    $failureClass = RestoreTestFailureClass::StackReadiness;
                    $failingService = $appServices[0] ?? $slug;
                    $healthCheck = 'unhealthy';
                    break;
                }

                $parsed = $this->parsePs($result->stdout);
                $services = $this->normaliseServices($parsed);

                // Immediate non-zero exit check.
                $exitedNonZero = null;
                foreach ($services as $name => $state) {
                    $stateValue = strtolower((string) ($state['state'] ?? ''));
                    $exitCode = (int) $state['exit'];
                    if (str_contains($stateValue, 'exit') && $exitCode !== 0) {
                        $exitedNonZero = $name;
                        break;
                    }
                    if ($stateValue === 'exited' && $exitCode !== 0) {
                        $exitedNonZero = $name;
                        break;
                    }
                }

                if ($exitedNonZero !== null) {
                    $failureClass = RestoreTestFailureClass::ServiceExited;
                    $failingService = $exitedNonZero;
                    $healthCheck = 'exited';
                    $errorMessage = "service {$exitedNonZero} exited with code ".($services[$exitedNonZero]['exit'] ?? -1);
                    break;
                }

                // Success condition.
                $allHealthchecksHealthy = true;
                foreach ($services as $state) {
                    $health = $state['health'];
                    if ($health !== null && strtolower((string) $health) !== 'healthy') {
                        $allHealthchecksHealthy = false;
                        break;
                    }
                }

                $appReady = false;
                $readyAppService = null;
                foreach ($appServices as $appService) {
                    if (! isset($services[$appService])) {
                        continue;
                    }
                    $stateValue = strtolower((string) ($services[$appService]['state'] ?? ''));
                    $health = $services[$appService]['health'];
                    $isHealthy = $health !== null && strtolower((string) $health) === 'healthy';
                    $isRunning = str_contains($stateValue, 'running');
                    if ($isHealthy || $isRunning) {
                        $appReady = true;
                        $readyAppService = $appService;
                        break;
                    }
                }

                if ($allHealthchecksHealthy && $appReady) {
                    // Soak: a service without a healthcheck is only proven by
                    // time. When at least one app service relies on 'running'
                    // (health null), hold the ready state for the soak window
                    // before certifying.
                    $needsSoak = false;
                    foreach ($appServices as $appService) {
                        if (isset($services[$appService]) && $services[$appService]['health'] === null) {
                            $needsSoak = true;
                            break;
                        }
                    }

                    if (! $needsSoak) {
                        $passed = true;
                        $healthCheck = 'healthy';
                        break;
                    }

                    if ($readySince === null) {
                        $readySince = microtime(true);
                    }

                    $soakSeconds = (int) Config::get('restore.scratch_soak_seconds', 120);
                    if (microtime(true) - $readySince >= $soakSeconds) {
                        $passed = true;
                        $healthCheck = 'healthy';
                        break;
                    }
                } else {
                    $readySince = null;
                }

                if (microtime(true) >= $deadline) {
                    // If a service is still unhealthy at the deadline, fail as unhealthy
                    // (Docker may report unhealthy transiently while starting).
                    $unhealthyAtDeadline = null;
                    foreach ($services as $name => $state) {
                        $health = $state['health'];
                        if ($health !== null && strtolower((string) $health) === 'unhealthy') {
                            $unhealthyAtDeadline = $name;
                            break;
                        }
                    }

                    if ($unhealthyAtDeadline !== null) {
                        $failureClass = RestoreTestFailureClass::StackReadiness;
                        $failingService = $unhealthyAtDeadline;
                        $healthCheck = 'unhealthy';
                        $errorMessage = "service {$unhealthyAtDeadline} is unhealthy";
                        break;
                    }

                    // Timeout: name the first not-ready service.
                    $timeoutService = null;
                    foreach ($services as $name => $state) {
                        $health = $state['health'];
                        if ($health !== null && strtolower((string) $health) !== 'healthy') {
                            $timeoutService = $name;
                            break;
                        }
                    }
                    if ($timeoutService === null) {
                        foreach ($appServices as $appService) {
                            if (isset($services[$appService])) {
                                $stateValue = strtolower((string) ($services[$appService]['state'] ?? ''));
                                $health = $services[$appService]['health'];
                                $isHealthy = $health !== null && strtolower((string) $health) === 'healthy';
                                $isRunning = str_contains($stateValue, 'running');
                                if (! ($isHealthy || $isRunning)) {
                                    $timeoutService = $appService;
                                    break;
                                }
                            }
                        }
                    }
                    if ($timeoutService === null) {
                        $timeoutService = $appServices[0] ?? (array_key_first($services) ?: $slug);
                    }

                    $failureClass = RestoreTestFailureClass::StackReadiness;
                    $failingService = $timeoutService;
                    $healthCheck = 'timeout';
                    $errorMessage = "service {$timeoutService} did not become ready within {$timeout}s";
                    break;
                }

                usleep($intervalMs * 1000);
            }

            // Capture logs for all failing services before teardown
            $logTails = $this->captureFailingServiceLogs($server, $project, $services, $failingService, $failureClass);
            if ($logTails !== '') {
                $errorMessage = ($errorMessage ?? '')."\n\n--- Service logs (last 200 lines, redacted) ---\n".$logTails;
            }
        } finally {
            $downCmd = $this->compose->build($project, 'down -v --remove-orphans');
            try {
                $this->executor->execute($server, $downCmd, 300);
            } catch (\Throwable) {
                // Best effort.
            }
        }

        $rtoSeconds = (int) round(microtime(true) - $startedAt);

        if ($failureClass !== null) {
            $errorMessage = $errorMessage ?? "stack readiness failed for {$failingService}";

            return [
                'status' => VerificationRunStatus::FAILED,
                'health_check' => $healthCheck,
                'rto_seconds' => $rtoSeconds,
                'services' => $services,
                'error' => $errorMessage,
                'failure_class' => $this->classifyReadinessFailure($failureClass, $errorMessage),
                'failing_service' => $failingService,
            ];
        }

        if (! $passed) {
            $fallbackService = $appServices[0] ?? (array_key_first($services) ?: $slug);

            return [
                'status' => VerificationRunStatus::FAILED,
                'health_check' => 'unhealthy',
                'rto_seconds' => $rtoSeconds,
                'services' => $services,
                'error' => "stack did not become ready (service: {$fallbackService})",
                'failure_class' => $this->classifyReadinessFailure(RestoreTestFailureClass::StackReadiness, $errorMessage),
                'failing_service' => $fallbackService,
            ];
        }

        return [
            'status' => VerificationRunStatus::PASSED,
            'health_check' => $healthCheck,
            'rto_seconds' => $rtoSeconds,
            'services' => $services,
            'error' => null,
            'failure_class' => null,
            'failing_service' => null,
        ];
    }

    /**
     * Promote a StackReadiness failure to OfflineBoot when the captured
     * failing-service logs carry the boot-time package-install signature
     * ('Package not found' / 'Unable to locate package'). The isolated scratch
     * network has no egress, so a service that installs packages at boot can
     * never reach readiness — the failure is an app packaging gap, not an
     * unhealthy service/data problem.
     */
    private function classifyReadinessFailure(RestoreTestFailureClass $class, ?string $error): RestoreTestFailureClass
    {
        if ($class === RestoreTestFailureClass::StackReadiness
            && $error !== null
            && (str_contains($error, 'Package not found') || str_contains($error, 'Unable to locate package'))) {
            return RestoreTestFailureClass::OfflineBoot;
        }

        return $class;
    }

    /**
     * @return list<string>
     */
    private function applicationServices(RestoreTestSubject $subject): array
    {
        $services = [];
        foreach ($subject->applications as $application) {
            $service = $application->compose_service ?? null;
            if (is_string($service) && $service !== '') {
                $services[] = $service;
            }
        }

        return array_values(array_unique($services));
    }

    /**
     * Resolve the backup-time image id for a service from the project payload.
     *
     * @param  array<string, mixed>  $project
     * @param  array<string, mixed>  $service
     */
    private function backupImageIdFor(array $project, array $service, string $name): ?string
    {
        $serviceImageId = $service['image_id'] ?? null;
        if (is_string($serviceImageId) && $serviceImageId !== '') {
            return $serviceImageId;
        }

        $projectImageIds = $project['image_ids'] ?? null;
        if (is_array($projectImageIds)) {
            $imageId = $projectImageIds[$name] ?? null;
            if (is_string($imageId) && $imageId !== '') {
                return $imageId;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parsePs(string $stdout): array
    {
        $stdout = trim($stdout);
        if ($stdout === '') {
            return [];
        }

        // JSON array.
        $decoded = json_decode($stdout, true);
        if (is_array($decoded) && array_is_list($decoded)) {
            return $decoded;
        }
        if (is_array($decoded) && ! array_is_list($decoded)) {
            // Single object / associative array.
            return [$decoded];
        }

        // Line-delimited objects.
        $rows = [];
        foreach ((preg_split('/\r?\n/', $stdout) ?: []) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $obj = json_decode($line, true);
            if (is_array($obj)) {
                $rows[] = $obj;
            }
        }

        // If the whole stdout was a non-list associative array not caught above.
        if ($rows === [] && is_array($decoded)) {
            $rows[] = $decoded;
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $parsed
     * @return array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>
     */
    private function normaliseServices(array $parsed): array
    {
        $services = [];
        foreach ($parsed as $row) {
            $name = $row['Service'] ?? $row['service'] ?? $row['Name'] ?? $row['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }

            $state = $row['State'] ?? $row['state'] ?? null;
            $health = $row['Health'] ?? $row['health'] ?? null;
            if (is_string($health) && trim($health) === '') {
                $health = null;
            }
            $exit = $row['ExitCode'] ?? $row['exit_code'] ?? $row['Exit'] ?? $row['exit'] ?? 0;
            if (! is_numeric($exit)) {
                $exit = 0;
            }

            $services[$name] = [
                'state' => is_string($state) ? $state : (is_null($state) ? null : (string) $state),
                'health' => is_string($health) ? $health : (is_null($health) ? null : (string) $health),
                'exit' => (int) $exit,
                'exit_code' => (int) $exit,
            ];
        }

        return $services;
    }

    /**
     * Capture logs for all services that are in a failed state.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<mixed>,
     *     databases: list<mixed>,
     *     verification?: bool,
     *     services?: list<array<string, mixed>>,
     * }  $project
     * @param  array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>  $services
     * @return string Combined log tails for all failing services, separated by newlines.
     */
    private function captureFailingServiceLogs(
        Server $server,
        array $project,
        array $services,
        ?string $failingService,
        ?RestoreTestFailureClass $failureClass
    ): string {
        $failingServices = [];

        // Identify all failing services based on their state
        foreach ($services as $name => $state) {
            $stateValue = strtolower((string) ($state['state'] ?? ''));
            $health = $state['health'];
            $exitCode = (int) $state['exit'];

            $isFailed = false;

            // Non-zero exit
            if ((str_contains($stateValue, 'exit') || $stateValue === 'exited') && $exitCode !== 0) {
                $isFailed = true;
            }
            // Unhealthy
            elseif ($health !== null && strtolower((string) $health) === 'unhealthy') {
                $isFailed = true;
            }
            // Not ready (health not healthy) - for timeout case
            elseif ($failureClass === RestoreTestFailureClass::StackReadiness && $health !== null && strtolower((string) $health) !== 'healthy') {
                $isFailed = true;
            }

            if ($isFailed) {
                $failingServices[] = $name;
            }
        }

        // If no specific failing services identified but we have a failingService, use that
        if ($failingServices === [] && $failingService !== null) {
            $failingServices = [$failingService];
        }

        // Capture logs for each failing service
        $logTails = [];
        foreach ($failingServices as $serviceName) {
            $logTail = $this->logCapture->captureService($server, $project, $serviceName);
            if ($logTail !== '') {
                $logTails[] = "=== Service: {$serviceName} ===\n".$logTail;
            }
        }

        return implode("\n\n", $logTails);
    }
}
