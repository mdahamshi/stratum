<?php

use App\Enums\DataNature;
use App\Enums\Tier;

test('data_nature enum returns correct labels', function (DataNature $nature, string $expectedLabel): void {
    expect($nature->label())->toBe($expectedLabel);
})->with([
    [DataNature::PERSISTENT, 'Persistent'],
    [DataNature::REGENERATABLE, 'Regeneratable'],
    [DataNature::DERIVED, 'Derived'],
    [DataNature::NOT_BACKABLE, 'Not backable'],
    [DataNature::UNRESOLVED, 'Unresolved'],
]);

test('data_nature enum returns correct badge colors', function (DataNature $nature, string $expectedColor): void {
    expect($nature->badgeColor())->toBe($expectedColor);
})->with([
    [DataNature::PERSISTENT, 'blue'],
    [DataNature::REGENERATABLE, 'amber'],
    [DataNature::DERIVED, 'zinc'],
    [DataNature::NOT_BACKABLE, 'zinc'],
    [DataNature::UNRESOLVED, 'red'],
]);

test('tier enum returns correct labels', function (Tier $tier, string $expectedLabel): void {
    expect($tier->label())->toBe($expectedLabel);
})->with([
    [Tier::EXPLICIT, 'Explicit'],
    [Tier::CONFIDENT, 'Confident'],
    [Tier::LIKELY, 'Likely'],
    [Tier::UNKNOWN, 'Unknown'],
]);

test('tier enum returns correct badge colors', function (Tier $tier, string $expectedColor): void {
    expect($tier->badgeColor())->toBe($expectedColor);
})->with([
    [Tier::EXPLICIT, 'green'],
    [Tier::CONFIDENT, 'blue'],
    [Tier::LIKELY, 'amber'],
    [Tier::UNKNOWN, 'red'],
]);
