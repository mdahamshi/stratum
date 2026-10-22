<?php

/**
 * Shared stat-card component for the metrics dashboard.
 *
 * Props:
 *   - title (string): Card heading
 *   - description (string|null): Optional sub-heading description
 *   - value (string|null): Main metric value (e.g., "83.3%")
 *   - subValue (string|null): Secondary value (e.g., "5 of 6 successful")
 *   - color (string|null): Color variant — 'emerald', 'blue', 'red', 'amber', 'zinc', or null for default zinc
 *   - rate (float|null): Rate percentage (0-100). When provided, applies emerald/blue/red threshold logic
 *                         (100% = emerald, >=80% = blue, <80% = red). Overrides `color` for the value text.
 *   - valueSize (string|null): Text size for value — 'lg' or '3xl' (default: '3xl')
 *   - variant (string|null): 'metric' | 'trend' (default: 'metric')
 *       - metric: value + subValue render inside h-24 flex container (text-center, 3xl + text-xs mt-1 below)
 *       - trend: slot in plain h-24, then mt-2 value with inline subValue span, then supplemental below
 *   - slot: The h-24 content area (sparkline for UNKNOWN card, empty/placeholder for others)
 *   - supplemental (slot): Additional content below the value (e.g., "Unknown bytes:" line)
 */

/** @var string $title */
/** @var string|null $description */
/** @var string|null $value */
/** @var string|null $subValue */
/** @var string|null $color */
/** @var float|null $rate */
/** @var string|null $valueSize */
/** @var string|null $variant */
$rate ??= null;
$color ??= null;
$valueSize ??= '3xl';
$variant ??= 'metric';
$subValue ??= null;

$rateColorClasses =
    $rate !== null
        ? match (true) {
            $rate === 100.0 => 'text-emerald-600 dark:text-emerald-400',
            $rate >= 80.0 => 'text-blue-600 dark:text-blue-400',
            default => 'text-red-600 dark:text-red-400',
        }
        : null;

$colorClasses =
    $rateColorClasses ??
    ($color !== null
        ? match ($color) {
            'emerald' => 'text-emerald-600 dark:text-emerald-400',
            'blue' => 'text-blue-600 dark:text-blue-400',
            'red' => 'text-red-600 dark:text-red-400',
            'amber' => 'text-amber-600 dark:text-amber-400',
            'zinc' => 'text-zinc-600 dark:text-zinc-400',
            default => 'text-zinc-600 dark:text-zinc-400',
        }
        : 'text-zinc-600 dark:text-zinc-400');

$valueSizeClasses = match ($valueSize) {
    'lg' => 'text-lg',
    default => 'text-3xl',
};

$isMetric = $variant === 'metric';
?>

<div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20 p-4">
    <div class="mb-2">
        <flux:heading level="3" class="text-sm font-medium">{{ $title }}</flux:heading>
        @if ($description)
            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{ $description }}</flux:text>
        @endif
    </div>

    @if ($isMetric)
        <div class="h-24 flex items-end justify-center">
            @if ($value !== null)
                <div class="text-center">
                    <flux:text class="text-3xl font-mono font-medium {{ $colorClasses }}">
                        {{ $value }}
                    </flux:text>
                    @if ($subValue)
                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">
                            {{ $subValue }}
                        </flux:text>
                    @endif
                </div>
            @else
                {{ $slot }}
            @endif
        </div>
    @else
        <div class="h-24">
            {{ $slot }}
        </div>

        @if ($value !== null)
            <flux:text class="mt-2 {{ $valueSizeClasses }} font-mono font-medium {{ $colorClasses }}">
                {{ $value }}
                @if ($subValue)
                    <span class="text-sm font-normal text-zinc-500 dark:text-zinc-400 ml-2">{{ $subValue }}</span>
                @endif
            </flux:text>
        @endif

        @if (isset($supplemental))
            {{ $supplemental }}
        @endif
    @endif
</div>
