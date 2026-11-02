<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects a retention set where daily, weekly, and monthly are all explicitly
 * zero: that triple would make `restic forget` purge every snapshot. A full
 * deletion must instead go through the typed-path Purge action.
 *
 * The check is data-aware so it can see all three submitted values. A null,
 * blank, or non-numeric value for any of the three keeps the per-field
 * behaviour: the triple fails only when all three submitted values are numeric
 * zero.
 */
class RetentionSetNotAllZero implements DataAwareRule, ValidationRule
{
    /**
     * @param  string  $dailyKey  The data key holding the daily retention value.
     * @param  string  $weeklyKey  The data key holding the weekly retention value.
     * @param  string  $monthlyKey  The data key holding the monthly retention value.
     */
    public function __construct(
        protected string $dailyKey,
        protected string $weeklyKey,
        protected string $monthlyKey,
    ) {}

    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        $daily = $this->data[$this->dailyKey] ?? null;
        $weekly = $this->data[$this->weeklyKey] ?? null;
        $monthly = $this->data[$this->monthlyKey] ?? null;

        if ($this->isNumericZero($daily)
            && $this->isNumericZero($weekly)
            && $this->isNumericZero($monthly)) {
            $fail('A full deletion must go through the typed-path Purge action.');
        }
    }

    protected function isNumericZero(mixed $value): bool
    {
        if (is_bool($value)) {
            return false;
        }

        if (is_int($value) || is_float($value)) {
            return $value === 0 || $value === 0.0;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return false;
            }

            if (is_numeric($trimmed)) {
                return (float) $trimmed === 0.0;
            }

            return false;
        }

        return false;
    }
}
