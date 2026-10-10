<?php

$testPostgresScript = dirname(__DIR__, 2).'/bin/ci/test-postgres.sh';

/**
 * A throwaway PATH root holding a fake `docker` that records every invocation in
 * $log and answers per FAKE_DOCKER_READY. Returns [dir, dockerPath, logPath].
 *
 * @return array{0: string, 1: string, 2: string}
 */
function stratumGateSandbox(): array
{
    $dir = sys_get_temp_dir().'/stratum-gate-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    $docker = $dir.'/docker';
    file_put_contents($docker, <<<'SH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${FAKE_DOCKER_LOG:?}"
case "$1" in
    rm) exit 0 ;;
    run) echo "fake-container-id"; exit 0 ;;
    exec) [[ "${FAKE_DOCKER_READY:-0}" == "1" ]] && exit 0 || exit 1 ;;
esac
exit 0
SH);
    chmod($docker, 0755);

    return [$dir, $docker, $dir.'/docker.log'];
}

function stratumGateCleanup(string $dir): void
{
    foreach (glob($dir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

/**
 * Source the real script (the BASH_SOURCE guard keeps `main` from auto-running),
 * run `$body` against the fake docker, and return the combined output.
 *
 * @param-out int $return
 */
function stratumGateRun(string $script, string $body, string $dir, string $log, bool $ready, string $attempts, ?int &$return): string
{
    $command = 'PATH='.escapeshellarg($dir.':'.getenv('PATH'))
        .' FAKE_DOCKER_LOG='.escapeshellarg($log)
        .' FAKE_DOCKER_READY='.escapeshellarg($ready ? '1' : '0')
        .' POSTGRES_GATE_READY_MAX_ATTEMPTS='.escapeshellarg($attempts)
        .' POSTGRES_GATE_PHP_BIN='.escapeshellarg('/bin/echo')
        .' POSTGRES_GATE_PEST_BIN='.escapeshellarg('./vendor/bin/pest')
        .' bash -c '.escapeshellarg('source '.escapeshellarg($script).'; '.$body)
        .' 2>&1';

    $output = [];
    $return = -1;
    exec($command, $output, $return);

    return implode("\n", $output);
}

it('test-postgres.sh is executable and passes bash -n', function () use ($testPostgresScript): void {
    expect(is_executable($testPostgresScript))->toBeTrue();
    $return = 0;
    exec('bash -n '.escapeshellarg($testPostgresScript).' 2>&1', $ignored, $return);
    expect($return)->toBe(0);
});

it('boots under a fixed deterministic name and sweeps a same-named corpse first', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main --compact', $dir, $log, true, '3', $return);

        expect($return)->toBe(0);

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];

        expect($lines[0])->toBe('rm -f stratum-ci-postgres');

        $runLine = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'run -d ')));
        expect($runLine)->toHaveCount(1);
        expect($runLine[0])->toContain('--name stratum-ci-postgres');

        $rmLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'rm -f ')));
        expect($rmLines)->toHaveCount(2)
            ->and($rmLines[1])->toBe('rm -f stratum-ci-postgres');

        expect($output)->toContain('memory_limit=1G ./vendor/bin/pest --compact');
    } finally {
        stratumGateCleanup($dir);
    }
});

it('exits non-zero with a diagnostic after a bounded wait when the container never becomes ready', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main', $dir, $log, false, '3', $return);

        expect($return)->not->toBe(0)
            ->and($output)->toContain('not ready after 3 attempts')
            ->and($output)->toContain('port collision');

        $execLines = array_values(array_filter(
            file($log, FILE_IGNORE_NEW_LINES) ?: [],
            fn (string $line): bool => str_starts_with($line, 'exec '),
        ));
        expect($execLines)->toHaveCount(3);
    } finally {
        stratumGateCleanup($dir);
    }
});
