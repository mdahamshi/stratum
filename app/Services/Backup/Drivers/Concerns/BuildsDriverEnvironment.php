<?php

namespace App\Services\Backup\Drivers\Concerns;

trait BuildsDriverEnvironment
{
    /**
     * Build an environment map, dropping entries whose value is null or blank.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function buildEnvironment(array $values): array
    {
        return array_filter(
            $values,
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
    }
}
