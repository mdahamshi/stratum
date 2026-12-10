<?php

use App\Contracts\CommandResult;

it('answers the id -u probe with uid 1000', function (): void {
    $result = rootTreeExecutorArms('id -u');

    expect($result?->exitCode)->toBe(0)
        ->and($result?->stdout)->toBe("1000\n");
});

it('answers the id -g probe with gid 1000', function (): void {
    $result = rootTreeExecutorArms('id -g');

    expect($result?->exitCode)->toBe(0)
        ->and($result?->stdout)->toBe("1000\n");
});

it('answers a root-container boundary command with empty success', function (): void {
    $command = "docker run --rm -v '/srv/data':'/srv/data' --entrypoint sh 'restic/restic:latest' -c 'mkdir -p /srv/data/sub && chown 1000:1000 /srv/data/sub'";
    $result = rootTreeExecutorArms($command);

    expect($result?->exitCode)->toBe(0)
        ->and($result?->stdout)->toBe('');
});

it('returns the boundary override for a root-container boundary command', function (): void {
    $override = new CommandResult(1, '', 'prepare failed');
    $command = "docker run --rm --entrypoint sh -c 'mkdir -p /srv/data'";

    expect(rootTreeExecutorArms($command, $override))->toBe($override);
});

it('returns null for a command the caller arms handle', function (): void {
    expect(rootTreeExecutorArms('docker ps -q'))->toBeNull();
});
