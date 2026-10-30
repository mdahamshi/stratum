<?php

use App\Enums\RestoreStatus;
use Tests\TestCase;

uses(TestCase::class);

test('restore status enum label and badgeColor mappings', function (): void {
    expect(RestoreStatus::QUEUED->label())->toBe('Queued')
        ->and(RestoreStatus::QUEUED->badgeColor())->toBe('gray')
        ->and(RestoreStatus::RUNNING->label())->toBe('Running')
        ->and(RestoreStatus::RUNNING->badgeColor())->toBe('blue')
        ->and(RestoreStatus::COMPLETED->label())->toBe('Completed')
        ->and(RestoreStatus::COMPLETED->badgeColor())->toBe('teal')
        ->and(RestoreStatus::FAILED->label())->toBe('Failed')
        ->and(RestoreStatus::FAILED->badgeColor())->toBe('red');
});
