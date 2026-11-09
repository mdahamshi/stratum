<?php

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\VerificationRunApplication;
use App\Services\Verification\StackVerificationChildResults;

/**
 * Build an unsaved child row with an in-memory application relation so the
 * mapping can be exercised without touching the database.
 */
function makeStackChild(int $id, ?string $composeService): VerificationRunApplication
{
    $child = new VerificationRunApplication;
    $child->forceFill([
        'id' => $id,
        'application_name' => $composeService ?? 'app-'.$id,
    ]);

    $child->setRelation('application', new Application([
        'compose_service' => $composeService,
    ]));

    return $child;
}

it('passes a healthy service and copies the aggregate RTO', function (): void {
    $children = collect([makeStackChild(11, 'db')]);

    $summary = (new StackVerificationChildResults)->summarise($children, [
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 42,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
        ],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ], true);

    expect($summary)->toBe([
        11 => [
            'status' => VerificationRunApplicationStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 42,
            'error' => null,
            'failure_class' => null,
        ],
    ]);
});

it('passes a service without a healthcheck when it is running or exited zero', function (): void {
    $children = collect([
        makeStackChild(21, 'web'),
        makeStackChild(22, 'worker'),
    ]);

    $summary = (new StackVerificationChildResults)->summarise($children, [
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 17,
        'services' => [
            'web' => ['state' => 'running', 'health' => null, 'exit' => 0, 'exit_code' => 0],
            'worker' => ['state' => 'exited', 'health' => null, 'exit' => 0, 'exit_code' => 0],
        ],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ], true);

    expect($summary[21]['status'])->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($summary[21]['health_check'])->toBe('running')
        ->and($summary[22]['status'])->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($summary[22]['health_check'])->toBe('exited');
});

it('attributes the stack failure class and error only to the failing service', function (): void {
    $children = collect([
        makeStackChild(31, 'db'),
        makeStackChild(32, 'web'),
    ]);

    $summary = (new StackVerificationChildResults)->summarise($children, [
        'status' => VerificationRunStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 30,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
            'web' => ['state' => 'exited', 'health' => null, 'exit' => 1, 'exit_code' => 1],
        ],
        'error' => 'stack did not become ready (service: web)',
        'failure_class' => RestoreTestFailureClass::ServiceExited,
        'failing_service' => 'web',
    ], false);

    expect($summary[31]['status'])->toBe(VerificationRunApplicationStatus::PASSED)
        ->and($summary[31]['health_check'])->toBe('healthy')
        ->and($summary[31]['error'])->toBeNull()
        ->and($summary[31]['failure_class'])->toBeNull()
        ->and($summary[32]['status'])->toBe(VerificationRunApplicationStatus::FAILED)
        ->and($summary[32]['health_check'])->toBe('exited')
        ->and($summary[32]['error'])->toBe('stack did not become ready (service: web)')
        ->and($summary[32]['failure_class'])->toBe(RestoreTestFailureClass::ServiceExited);
});

it('falls back to the aggregate result when the service has no per-service entry', function (): void {
    $children = collect([
        makeStackChild(41, null),
        makeStackChild(42, 'missing'),
    ]);

    $failed = (new StackVerificationChildResults)->summarise($children, [
        'status' => VerificationRunStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 30,
        'services' => [
            'db' => ['state' => 'running', 'health' => 'healthy', 'exit' => 0, 'exit_code' => 0],
        ],
        'error' => 'stack did not become ready',
        'failure_class' => RestoreTestFailureClass::StackReadiness,
        'failing_service' => 'db',
    ], false);

    foreach ([41, 42] as $id) {
        expect($failed[$id])->toBe([
            'status' => VerificationRunApplicationStatus::FAILED,
            'health_check' => 'unhealthy',
            'rto_seconds' => 30,
            'error' => 'stack did not become ready',
            'failure_class' => RestoreTestFailureClass::StackReadiness,
        ]);
    }

    $passed = (new StackVerificationChildResults)->summarise($children, [
        'status' => VerificationRunStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 12,
        'services' => [],
        'error' => null,
        'failure_class' => null,
        'failing_service' => null,
    ], true);

    foreach ([41, 42] as $id) {
        expect($passed[$id])->toBe([
            'status' => VerificationRunApplicationStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 12,
            'error' => null,
            'failure_class' => null,
        ]);
    }
});
