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
    start) exit 0 ;;
    inspect)
        if [ "${FAKE_DOCKER_NO_RUNNING:-0}" -eq 1 ]; then
            exit 1
        elif [ "${FAKE_DOCKER_INSPECT_RUNNING:-${FAKE_DOCKER_READY:-0}}" -eq 1 ]; then
            printf 'true'
        else
            printf 'false'
        fi
        ;;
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
 *
 * @param  bool  $inspect_ready  Optional: if set, overrides FAKE_DOCKER_INSPECT_RUNNING (defaults to $ready)
 */
/**
 * Source the real script (the BASH_SOURCE guard keeps `main` from auto-running),
 * run `$body` against the fake docker, and return the combined output.
 *
 * @param-out int $return
 *
 * @param  bool  $inspect_ready  Optional: if set, overrides FAKE_DOCKER_INSPECT_RUNNING (defaults to $ready)
 * @param  bool  $ephemeral  Optional: if set, POSTGRES_GATE_EPHEMERAL=1 (old create+destroy behaviour)
 */
function stratumGateRun(string $script, string $body, string $dir, string $log, bool $ready, string $attempts, ?int &$return, ?bool $inspect_ready = null, ?bool $ephemeral = false, ?bool $no_running = false): string
{
    $inspect_ready_val = $inspect_ready !== null ? $inspect_ready : $ready;
    $ephemeral_val = $ephemeral !== false ? $ephemeral : false;
    $no_running_val = $no_running !== false ? $no_running : false;
    $command = 'PATH='.escapeshellarg($dir.':'.getenv('PATH'))
        .' FAKE_DOCKER_LOG='.escapeshellarg($log)
        .' FAKE_DOCKER_READY='.escapeshellarg($ready ? '1' : '0')
        .' FAKE_DOCKER_INSPECT_RUNNING='.escapeshellarg($inspect_ready_val ? '1' : '0')
        .' POSTGRES_GATE_READY_MAX_ATTEMPTS='.escapeshellarg($attempts)
        .' POSTGRES_GATE_EPHEMERAL='.escapeshellarg($ephemeral_val ? '1' : '0')
        .' FAKE_DOCKER_NO_RUNNING='.escapeshellarg($no_running_val ? '1' : '0')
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

it('reuses a running container (no docker run call and no teardown)', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main --compact', $dir, $log, true, '3', $return);

        expect($return)->toBe(0);

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];

        // In keep-warm mode, no unconditional sweep — running container is reused directly
        $rmLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'rm -f ')));
        expect($rmLines)->toHaveCount(0);

        // Reusing a running container: NO docker run -d call
        $runLine = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'run -d ')));
        expect($runLine)->toHaveCount(0);

        // Verify the container was inspected (not destroyed) on the keep-warm path
        $inspectLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'inspect')));
        expect($inspectLines)->toHaveCount(1);

        expect($output)->toContain('memory_limit=1G ./vendor/bin/pest --compact');
    } finally {
        stratumGateCleanup($dir);
    }
});

it('starts a stopped container (docker start, no re-create)', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main --compact', $dir, $log, true, '3', $return, false, false, false);

        expect($return)->toBe(0);

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];

        // In keep-warm mode, no unconditional sweep — stopped container is started directly
        $rmLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'rm -f ')));
        expect($rmLines)->toHaveCount(0);

        // Stopped container: docker start (not docker run -d)
        $startLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'start ')));
        expect($startLines)->toHaveCount(1);
        expect($startLines[0])->toContain('stratum-ci-postgres');

        // NO docker run -d
        $runLine = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'run -d ')));
        expect($runLine)->toHaveCount(0);

        expect($output)->toContain('memory_limit=1G ./vendor/bin/pest --compact');
    } finally {
        stratumGateCleanup($dir);
    }
});

it('boots a new container and keeps it warm (absent -> boot + keep running)', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main --compact', $dir, $log, true, '3', $return, false, false, true);

        expect($return)->toBe(0);

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];

        // Absent container: boot with docker run -d
        $runLine = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'run -d ')));
        expect($runLine)->toHaveCount(1);
        expect($runLine[0])->toContain('--name stratum-ci-postgres');

        // Keep-warm mode: no rm -f on the happy path (no sweep_orphan, no EXIT-trap)
        $rmLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'rm -f ')));
        expect($rmLines)->toHaveCount(0);

        expect($output)->toContain('memory_limit=1G ./vendor/bin/pest --compact');
    } finally {
        stratumGateCleanup($dir);
    }
});

it('ephemeral mode boots and tears down on exit', function () use ($testPostgresScript): void {
    [$dir, , $log] = stratumGateSandbox();

    try {
        $output = stratumGateRun($testPostgresScript, 'main --compact', $dir, $log, true, '3', $return, true, true);

        expect($return)->toBe(0);

        $lines = file($log, FILE_IGNORE_NEW_LINES) ?: [];

        // Ephemeral mode: boot + pre-boot sweep_orphan + EXIT-trap rm -f
        $rmLines = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'rm -f ')));
        expect($rmLines)->toHaveCount(2)
            ->and($rmLines[0])->toBe('rm -f stratum-ci-postgres')
            ->and($rmLines[1])->toBe('rm -f stratum-ci-postgres');

        // docker run -d should have been called
        $runLine = array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'run -d ')));
        expect($runLine)->toHaveCount(1);
        expect($runLine[0])->toContain('--name stratum-ci-postgres');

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
        expect($execLines)->toHaveCount(6);
    } finally {
        stratumGateCleanup($dir);
    }
});
