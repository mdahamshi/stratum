<?php

namespace App\Services;

/**
 * Outcome of a pre-save host connectivity check.
 *
 * Carried as a plain value object so the three distinct SSH failure outcomes
 * (host unreachable / auth failed / timed out) can each render a specific
 * user-facing message without the component re-translating exception types.
 */
final class ConnectionCheckResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $errorMessage = null,
    ) {}

    public static function ok(): self
    {
        return new self(true);
    }

    public static function failed(string $errorMessage): self
    {
        return new self(false, $errorMessage);
    }

    public function failedWithMessage(): string
    {
        return $this->errorMessage ?? __('Connection failed.');
    }
}
