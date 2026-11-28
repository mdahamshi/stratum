<?php

namespace App\Support;

final class BadgeColors
{
    /**
     * Map a badge color token to its brand-token Tailwind classes.
     */
    public static function classFor(string $color): string
    {
        return match ($color) {
            'teal' => 'text-recovery-teal',
            'blue' => 'text-access-blue',
            'red' => 'text-red-600 dark:text-red-400',
            'amber' => 'text-amber-600 dark:text-amber-400',
            'zinc' => 'text-zinc-600 dark:text-zinc-400',
            'slate' => 'text-slate-600 dark:text-slate-400',
            'gray' => 'text-gray-600 dark:text-gray-400',
            'indigo' => 'text-indigo-600 dark:text-indigo-400',
            default => 'text-zinc-600 dark:text-zinc-400',
        };
    }
}
