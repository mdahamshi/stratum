<?php

namespace App\Rules;

use App\Support\CronSchedule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates that a value is a valid IANA timezone identifier.
 *
 * Null and the empty string are accepted (meaning "inherit the app default").
 * All other validity checks delegate to CronSchedule::isValidTimezone().
 */
class Timezone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value) || ! CronSchedule::isValidTimezone($value)) {
            $fail(__('Use an IANA timezone, e.g. Asia/Jerusalem or UTC'));
        }
    }
}
