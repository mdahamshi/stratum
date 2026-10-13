<?php

use App\Support\OutputLines;
use Tests\TestCase;

uses(TestCase::class);

test('nonEmpty splits on any newline convention', function () {
    expect(OutputLines::nonEmpty("a\nb\r\nc\rd"))->toBe(['a', 'b', 'c', 'd']);
});

test('nonEmpty trims surrounding whitespace from each line', function () {
    expect(OutputLines::nonEmpty("  /var/tmp/a  \n\t/var/tmp/b\t"))
        ->toBe(['/var/tmp/a', '/var/tmp/b']);
});

test('nonEmpty drops blank and whitespace-only lines', function () {
    expect(OutputLines::nonEmpty("\n  \n/var/tmp/valid\n\t\n"))
        ->toBe(['/var/tmp/valid']);
});

test('nonEmpty reindexes the result as a list', function () {
    $lines = OutputLines::nonEmpty("\n\nkeep\n\n");

    expect($lines)->toBe(['keep'])
        ->and(array_keys($lines))->toBe([0]);
});

test('nonEmpty returns an empty list for empty or whitespace-only output', function () {
    expect(OutputLines::nonEmpty(''))->toBe([])
        ->and(OutputLines::nonEmpty("\n\n  \t\n"))->toBe([]);
});
