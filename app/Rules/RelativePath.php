<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates that a value is a relative path: no URI scheme (no `://` and no
 * leading `scheme:`), no `..` path segment. Surrounding slashes are tolerated
 * here and trimmed by the caller before persistence.
 */
class RelativePath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_string($value)) {
            $fail('The :attribute must be a relative path.');

            return;
        }

        $trimmed = trim($value, '/');

        if ($trimmed === '') {
            return;
        }

        if (str_contains($value, '://') || str_contains($trimmed, '://')) {
            $fail('The :attribute must be a relative path.');

            return;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $trimmed) === 1) {
            $fail('The :attribute must be a relative path.');

            return;
        }

        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '..') {
                $fail('The :attribute must be a relative path.');

                return;
            }
        }
    }
}
