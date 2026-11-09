<?php

namespace App\Services\Verification;

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunStatus;
use App\Models\VerificationRunApplication;
use Illuminate\Support\Collection;

/**
 * Maps a stack restore-tester result onto the stack's child application rows.
 *
 * The runner owns persistence; this service owns the success-path decision:
 * match each child's compose service against the tester's per-service rows,
 * apply the pass rule (a healthcheck must be healthy; without one the service
 * must be running or have exited zero), derive the child's health check, and
 * attribute the stack failure to the service named by `failing_service`.
 */
final class StackVerificationChildResults
{
    /**
     * @param  Collection<int, VerificationRunApplication>  $children
     * @param  array{status: VerificationRunStatus, health_check: string, rto_seconds: int, services: array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>, error: ?string, failure_class: ?RestoreTestFailureClass, failing_service: string|null}  $testerResult
     * @return array<int, array{status: VerificationRunApplicationStatus, health_check: string|null, rto_seconds: int|null, error: string|null, failure_class: RestoreTestFailureClass|null}>
     */
    public function summarise(Collection $children, array $testerResult, bool $passed): array
    {
        $summary = [];

        foreach ($children as $child) {
            $application = $child->application;
            $serviceName = $application !== null ? ($application->compose_service ?? '') : '';
            $serviceResult = $testerResult['services'][$serviceName] ?? null;

            $summary[(int) $child->getKey()] = $serviceResult === null
                ? $this->aggregateResult($testerResult, $passed)
                : $this->serviceResult($serviceResult, $testerResult, $serviceName, $passed);
        }

        return $summary;
    }

    /**
     * @param  array{status: VerificationRunStatus, health_check: string, rto_seconds: int, services: array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>, error: ?string, failure_class: ?RestoreTestFailureClass, failing_service: string|null}  $testerResult
     * @return array{status: VerificationRunApplicationStatus, health_check: string|null, rto_seconds: int|null, error: string|null, failure_class: RestoreTestFailureClass|null}
     */
    private function aggregateResult(array $testerResult, bool $passed): array
    {
        return [
            'status' => $passed ? VerificationRunApplicationStatus::PASSED : VerificationRunApplicationStatus::FAILED,
            'health_check' => $testerResult['health_check'],
            'rto_seconds' => $testerResult['rto_seconds'],
            'error' => $passed ? null : ($testerResult['error'] ?? null),
            'failure_class' => $passed ? null : ($testerResult['failure_class'] ?? null),
        ];
    }

    /**
     * @param  array{state: ?string, health: ?string, exit: int, exit_code: int}  $serviceResult
     * @param  array{status: VerificationRunStatus, health_check: string, rto_seconds: int, services: array<string, array{state: ?string, health: ?string, exit: int, exit_code: int}>, error: ?string, failure_class: ?RestoreTestFailureClass, failing_service: string|null}  $testerResult
     * @return array{status: VerificationRunApplicationStatus, health_check: string|null, rto_seconds: int|null, error: string|null, failure_class: RestoreTestFailureClass|null}
     */
    private function serviceResult(array $serviceResult, array $testerResult, string $serviceName, bool $passed): array
    {
        $health = $serviceResult['health'];
        $state = $serviceResult['state'];
        $exitCode = (int) $serviceResult['exit_code'];

        // With a healthcheck, only "healthy" passes. Without one, a running
        // service or a clean exit is the pass signal.
        $childPassed = $health !== null
            ? strtolower($health) === 'healthy'
            : str_contains(strtolower((string) $state), 'running') || $exitCode === 0;

        $healthCheck = $health;
        if ($healthCheck === null && $state !== null) {
            $stateLower = strtolower($state);
            if (str_contains($stateLower, 'exited')) {
                $healthCheck = 'exited';
            } elseif (str_contains($stateLower, 'running')) {
                $healthCheck = 'running';
            }
        }
        $healthCheck ??= $testerResult['health_check'];

        $failureClass = null;
        $error = null;
        if (! $passed && ($testerResult['failing_service'] ?? null) === $serviceName) {
            $failureClass = $testerResult['failure_class'];
            $error = $testerResult['error'];
        }

        return [
            'status' => $childPassed ? VerificationRunApplicationStatus::PASSED : VerificationRunApplicationStatus::FAILED,
            'health_check' => $healthCheck,
            'rto_seconds' => $testerResult['rto_seconds'],
            'error' => $error,
            'failure_class' => $failureClass,
        ];
    }
}
