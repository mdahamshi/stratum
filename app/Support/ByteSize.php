<?php

namespace App\Support;

/**
 * Immutable value object that auto-scales a byte count into a human-readable string.
 *
 * Unit ladder (binary / base-1024, matching DockerVolumeSizeParser's direction):
 *   B → KB → MB → GB → TB → PB
 *
 * Threshold: value ≥ 1024 in the current unit promotes to the next.
 * Presentation precision: 1 decimal for KB, 2 for MB/GB/TB/PB (trailing zeros stripped).
 *
 * Null vs zero: null means "never measured / sizing failed" and is decoded by
 * the caller (toHuman() returns null, toNullableHuman() returns '—'). Zero means
 * "measured, genuinely empty" and renders as '0 B'. These are never collapsed
 * to the same string.
 *
 * Negative inputs are clamped to 0 (size_bytes is a stored count; negatives are
 * data-integrity noise, not a valid state).
 */
final class ByteSize
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

    /**
     * Decimals shown per unit (trailing zeros are stripped from the final output).
     *
     * @var array<string, int>
     */
    private const DECIMALS = [
        'B' => 0,
        'KB' => 1,
        'MB' => 2,
        'GB' => 2,
        'TB' => 2,
        'PB' => 2,
    ];

    public function __construct(private ?int $bytes)
    {
        if ($this->bytes !== null && $this->bytes < 0) {
            $this->bytes = 0;
        }
    }

    public static function from(?int $bytes): self
    {
        return new self($bytes);
    }

    /**
     * True when the underlying value is null (never measured / sizing failed).
     */
    public function isNull(): bool
    {
        return $this->bytes === null;
    }

    /**
     * The raw byte count, or null when unknown.
     */
    public function raw(): ?int
    {
        return $this->bytes;
    }

    /**
     * Returns the formatted string, or '—' when the value is null.
     *
     * Convenience for Blade and other UI contexts where '—' is the standard
     * null-sigma. For non-UI contexts (CLI, CSV, JSON), prefer toHuman()
     * and handle null yourself.
     */
    public function toNullableHuman(): string
    {
        return $this->toHuman() ?? '—';
    }

    /**
     * Human-readable string with auto-scaled unit.
     *
     * Returns '0 B' for zero, and a scaled value (e.g. '4 KB', '1.5 GB')
     * for positive byte counts. Returns null when the input was null —
     * callers decide how to render unknown/unmeasured (e.g. '—' in Blade,
     * null in a manifest). Use toNullableHuman() for the common
     * Blade convention.
     */
    public function toHuman(): ?string
    {
        if ($this->bytes === null) {
            return null;
        }

        if ($this->bytes === 0) {
            return '0 B';
        }

        $value = (float) $this->bytes;
        $unitIndex = 0;

        while ($value >= 1024 && $unitIndex < count(self::UNITS) - 1) {
            $value /= 1024;
            $unitIndex++;
        }

        $unit = self::UNITS[$unitIndex];

        $decimals = self::DECIMALS[$unit];

        $formatted = number_format($value, $decimals, '.', '');
        $formatted = preg_replace('/\.?0+$/', '', $formatted);

        return $formatted.' '.$unit;
    }
}
