<?php

use App\Enums\RestoreTestFailureClass;
use Tests\TestCase;

uses(TestCase::class);

test('every restore test failure class has a non-empty label and hint', function (): void {
    foreach (RestoreTestFailureClass::cases() as $case) {
        expect($case->label())->not->toBeEmpty();
        expect($case->hint())->not->toBeEmpty();
    }
});

test('stack failure classes have exact values and labels', function (): void {
    expect(RestoreTestFailureClass::ComposeStage->value)->toBe('compose_stage')
        ->and(RestoreTestFailureClass::ComposeStage->label())->toBe('Compose staging error')
        ->and(RestoreTestFailureClass::ComposeStage->hint())->toBe('Inspect the captured compose files and the scratch staging path, then retry.')

        ->and(RestoreTestFailureClass::ComposeUp->value)->toBe('compose_up')
        ->and(RestoreTestFailureClass::ComposeUp->label())->toBe('Stack startup failure')
        ->and(RestoreTestFailureClass::ComposeUp->hint())->toBe('Inspect the stack launch logs and Docker daemon health, then retry.')

        ->and(RestoreTestFailureClass::DbBoot->value)->toBe('db_boot')
        ->and(RestoreTestFailureClass::DbBoot->label())->toBe('Database startup failure')
        ->and(RestoreTestFailureClass::DbBoot->hint())->toBe('Inspect the database service logs and the restored data volume, then retry.')

        ->and(RestoreTestFailureClass::StackReadiness->value)->toBe('stack_readiness')
        ->and(RestoreTestFailureClass::StackReadiness->label())->toBe('Stack readiness failure')
        ->and(RestoreTestFailureClass::StackReadiness->hint())->toBe('Review the unhealthy service logs and its healthcheck, then retry.')

        ->and(RestoreTestFailureClass::ServiceExited->value)->toBe('service_exited')
        ->and(RestoreTestFailureClass::ServiceExited->label())->toBe('Service exited')
        ->and(RestoreTestFailureClass::ServiceExited->hint())->toBe('Review the exited service logs and its startup command, then fix and retry.');
});

test('stack failure class retryable matrix', function (): void {
    expect(RestoreTestFailureClass::ComposeStage->isRetryable())->toBeTrue()
        ->and(RestoreTestFailureClass::ComposeUp->isRetryable())->toBeTrue()
        ->and(RestoreTestFailureClass::DbBoot->isRetryable())->toBeFalse()
        ->and(RestoreTestFailureClass::StackReadiness->isRetryable())->toBeFalse()
        ->and(RestoreTestFailureClass::ServiceExited->isRetryable())->toBeFalse();
});
