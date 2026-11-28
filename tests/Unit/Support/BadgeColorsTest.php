<?php

use App\Support\BadgeColors;

test('every key of the union returns its brand-token class', function () {
    $expected = [
        'teal' => 'text-recovery-teal',
        'blue' => 'text-access-blue',
        'red' => 'text-red-600 dark:text-red-400',
        'amber' => 'text-amber-600 dark:text-amber-400',
        'zinc' => 'text-zinc-600 dark:text-zinc-400',
        'slate' => 'text-slate-600 dark:text-slate-400',
        'gray' => 'text-gray-600 dark:text-gray-400',
        'indigo' => 'text-indigo-600 dark:text-indigo-400',
    ];

    foreach ($expected as $color => $classes) {
        expect(BadgeColors::classFor($color))->toBe($classes);
    }
});

test('an unknown color returns the zinc fallback', function () {
    expect(BadgeColors::classFor('nope'))->toBe('text-zinc-600 dark:text-zinc-400');
});
