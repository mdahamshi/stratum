<?php

use App\Contracts\CommandResult;

it('marks exit code 0 as successful', function (): void {
    $result = new CommandResult(exitCode: 0, stdout: 'ok', stderr: '');

    expect($result->successful())->toBeTrue()
        ->and($result->failed())->toBeFalse();
});

it('marks non-zero exit code as failed', function (): void {
    $result = new CommandResult(exitCode: 1, stdout: '', stderr: 'error');

    expect($result->failed())->toBeTrue()
        ->and($result->successful())->toBeFalse();
});

it('defaults stdout and stderr to empty strings', function (): void {
    $result = new CommandResult(exitCode: 0);

    expect($result->stdout)->toBe('')
        ->and($result->stderr)->toBe('');
});

it('is immutable (readonly)', function (): void {
    $result = new CommandResult(exitCode: 0, stdout: 'data');

    expect($result->exitCode)->toBe(0)
        ->and($result->stdout)->toBe('data');

    $reflection = new ReflectionProperty(CommandResult::class, 'exitCode');
    expect(fn () => $reflection->setValue($result, 1))->toThrow(Error::class);
});
