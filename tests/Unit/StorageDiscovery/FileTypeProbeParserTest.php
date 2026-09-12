<?php

use App\Services\StorageDiscovery\FileTypeProbeParser;

it('parses each coreutils file type round-trip', function (): void {
    $raw = <<<'TXT'
directory|/path/to/dir
regular file|/path/to/file
symbolic link|/path/to/symlink
socket|/var/run/docker.sock
fifo|/tmp/myfifo
character special file|/dev/null
block special file|/dev/sda1
TXT;

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/path/to/dir' => 'directory',
        '/path/to/file' => 'regular file',
        '/path/to/symlink' => 'symbolic link',
        '/var/run/docker.sock' => 'socket',
        '/tmp/myfifo' => 'fifo',
        '/dev/null' => 'character special file',
        '/dev/sda1' => 'block special file',
    ]);
});

it('preserves a path containing the pipe separator', function (): void {
    $raw = "directory|/path/with|pipe\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/path/with|pipe' => 'directory',
    ]);
});

it('skips blank lines', function (): void {
    $raw = "directory|/path\n\nregular file|/other\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/path' => 'directory',
        '/other' => 'regular file',
    ]);
});

it('skips separator-less lines', function (): void {
    $raw = "not-a-valid-line\nregular file|/valid\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/valid' => 'regular file',
    ]);
});

it('skips empty-side lines', function (): void {
    $raw = "|/empty-type\nregular file|\ndirectory|/valid\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/valid' => 'directory',
    ]);
});

it('returns empty map for empty or whitespace-only output', function (): void {
    expect(FileTypeProbeParser::parseAll(''))->toBe([])
        ->and(FileTypeProbeParser::parseAll("   \n\t\n"))->toBe([]);
});

it('last write wins on duplicate paths', function (): void {
    $raw = "directory|/same/path\nsocket|/same/path\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toBe([
        '/same/path' => 'socket',
    ]);
});

it('a path absent from the stream is simply absent from the map', function (): void {
    $raw = "directory|/present\n";

    $result = FileTypeProbeParser::parseAll($raw);

    expect($result)->toHaveKey('/present')
        ->and($result)->not->toHaveKey('/absent');
});
