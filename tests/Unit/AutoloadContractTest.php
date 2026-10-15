<?php

use App\Services\PollOptions;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('resolves App\Services\PollOptions from composer PSR-4 in a fresh process', function (): void {
    $autoload = base_path('vendor/autoload.php');

    $process = new Process([
        PHP_BINARY,
        '-r',
        "require '{$autoload}'; var_dump(class_exists('App\\\\Services\\\\PollOptions'));",
    ]);

    $process->mustRun();

    expect($process->getOutput())->toContain('true');
});

it('declares PollOptions in its own PSR-4 file named after the class', function (): void {
    $file = (new ReflectionClass(PollOptions::class))->getFileName();

    expect($file)->toBe(app_path('Services/PollOptions.php'));
});
