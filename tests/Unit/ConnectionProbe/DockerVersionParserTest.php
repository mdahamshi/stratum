<?php

use App\Services\ConnectionProbe\DockerVersionParser;

it('extracts the daemon Server.Version from real docker version JSON', function (): void {
    $raw = '{"Client":{"Version":"27.1.1","ApiVersion":"1.46","GoVersion":"go1.22.6","GitCommit":"","Built":"Thu Jan  1 00:00:00 1970","Os/Arch":"linux/amd64","Context":"default"},"Server":{"Version":"27.1.1","ApiVersion":"1.46","MinAPIVersion":"1.24","GoVersion":"go1.22.6","GitCommit":"","Built":"Thu Jan  1 00:00:00 1970","Os":"linux","Arch":"amd64"}}';

    expect(DockerVersionParser::parse($raw))->toBe('27.1.1');
});

it('falls back to the top-level Version when Server is absent', function (): void {
    $raw = '{"Version":"26.1.4","Client":{"Version":"26.1.4","ApiVersion":"1.45"}}';

    expect(DockerVersionParser::parse($raw))->toBe('26.1.4');
});

it('returns null for output that is not JSON', function (): void {
    expect(DockerVersionParser::parse('docker: command not found'))->toBeNull();
});

it('returns null for empty output', function (): void {
    expect(DockerVersionParser::parse(''))->toBeNull();
});
