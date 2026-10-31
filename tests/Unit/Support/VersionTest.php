<?php

use App\Support\Version;

test('shortens a 40-hex SHA to its first 7 characters', function () {
    $sha = str_repeat('a', 40);

    expect(Version::display($sha))->toBe('aaaaaaa');
});

test('leaves dev and short tags unchanged', function () {
    expect(Version::display('dev'))->toBe('dev')
        ->and(Version::display('v1.2.3'))->toBe('v1.2.3');
});

test('empty value becomes dev', function () {
    expect(Version::display(null))->toBe('dev')
        ->and(Version::display(''))->toBe('dev')
        ->and(Version::display('   '))->toBe('dev');
});
