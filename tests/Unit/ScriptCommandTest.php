<?php

$binCi = dirname(__DIR__, 2).'/bin/ci';

it('lint.sh is executable and passes bash -n', function () use ($binCi): void {
    $script = $binCi.'/lint.sh';
    expect(is_executable($script))->toBeTrue();
    $return = 0;
    exec('bash -n '.escapeshellarg($script).' 2>&1', $ignored, $return);
    expect($return)->toBe(0);
});

it('types.sh is executable and passes bash -n', function () use ($binCi): void {
    $script = $binCi.'/types.sh';
    expect(is_executable($script))->toBeTrue();
    $return = 0;
    exec('bash -n '.escapeshellarg($script).' 2>&1', $ignored, $return);
    expect($return)->toBe(0);
});

it('docker-build-push.sh is executable and passes bash -n', function () use ($binCi): void {
    $script = $binCi.'/docker-build-push.sh';
    expect(is_executable($script))->toBeTrue();
    $return = 0;
    exec('bash -n '.escapeshellarg($script).' 2>&1', $ignored, $return);
    expect($return)->toBe(0);
});

it('docker-build-push.sh fails closed when GHCR_TOKEN is unset', function () use ($binCi): void {
    $script = $binCi.'/docker-build-push.sh';
    $output = [];
    $return = -1;
    exec(
        'env -u GHCR_TOKEN '.escapeshellarg($script).' 2>&1',
        $output,
        $return
    );
    expect($return)->not->toBe(0);
    $outputLower = strtolower(implode('', $output));
    expect($outputLower)->toContain('ghcr_token is not set');
});
