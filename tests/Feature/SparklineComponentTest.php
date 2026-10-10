<?php

test('flat float series [1.5, 1.5] renders polyline without division by zero', function (): void {
    $html = view('components.sparkline', ['data' => [1.5, 1.5], 'color' => 'amber'])->render();

    expect($html)->toContain('<polyline');
});

test('flat int series [2, 2] renders polyline without division by zero', function (): void {
    $html = view('components.sparkline', ['data' => [2, 2], 'color' => 'amber'])->render();

    expect($html)->toContain('<polyline');
});

test('single-point series renders placeholder div', function (): void {
    $html = view('components.sparkline', ['data' => [1.5], 'color' => 'amber'])->render();

    expect($html)->toContain('w-full h-full flex items-center justify-center text-zinc-400 dark:text-zinc-500 text-xs');
});
