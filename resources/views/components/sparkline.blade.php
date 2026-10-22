<?php

/** @var array<int, float|null> $data */
/** @var string $color */

$colors = [
    'amber' => ['stroke' => '#f59e0b', 'fill' => 'rgba(245, 158, 11, 0.1)'],
    'blue' => ['stroke' => 'var(--color-access-blue)', 'fill' => 'color-mix(in oklab, var(--color-access-blue) 10%, transparent)'],
    'emerald' => ['stroke' => 'var(--color-recovery-teal)', 'fill' => 'color-mix(in oklab, var(--color-recovery-teal) 10%, transparent)'],
    'red' => ['stroke' => '#ef4444', 'fill' => 'rgba(239, 68, 68, 0.1)'],
    'zinc' => ['stroke' => 'var(--color-muted-slate)', 'fill' => 'color-mix(in oklab, var(--color-muted-slate) 10%, transparent)'],
];

$colorConfig = $colors[$color] ?? $colors['zinc'];
$strokeColor = $colorConfig['stroke'];
$fillColor = $colorConfig['fill'];

$validData = array_values(array_filter($data, fn($v): bool => $v !== null));
$count = count($validData);

if ($count < 2) {
    echo '<div class="w-full h-full flex items-center justify-center text-zinc-400 dark:text-zinc-500 text-xs">—</div>';
    return;
}

$min = min($validData);
$max = max($validData);
$range = $max - $min;

if ($range <= 0) {
    $range = 1;
}

$width = 100;
$height = 100;
$padding = 10;
$innerWidth = $width - 2 * $padding;
$innerHeight = $height - 2 * $padding;

$points = [];
foreach ($validData as $index => $value) {
    $x = $padding + ($index / max(1, $count - 1)) * $innerWidth;
    $y = $padding + $innerHeight - (($value - $min) / $range) * $innerHeight;
    $points[] = "{$x},{$y}";
}

$polyline = implode(' ', $points);

$fillPoints = $points;
$bottomRightX = $width - $padding;
$bottomRightY = $height - $padding;
$bottomLeftX = $padding;
$bottomLeftY = $height - $padding;
$fillPoints[] = "{$bottomRightX},{$bottomRightY}";
$fillPoints[] = "{$bottomLeftX},{$bottomLeftY}";
$fillPolygon = implode(' ', $fillPoints);

$gradientId = 'sparkline-fill-' . uniqid();

?>

<svg viewBox="0 0 {{ $width }} {{ $height }}" class="w-full h-full" preserveAspectRatio="none" aria-hidden="true">
    <defs>
        <linearGradient id="{{ $gradientId }}" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="{{ $fillColor }}" stop-opacity="0.3" />
            <stop offset="100%" stop-color="{{ $fillColor }}" stop-opacity="0" />
        </linearGradient>
    </defs>

    <polygon points="{{ $fillPolygon }}" fill="url(#{{ $gradientId }})" />
    <polyline points="{{ $polyline }}" fill="none" stroke="{{ $strokeColor }}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
</svg>
