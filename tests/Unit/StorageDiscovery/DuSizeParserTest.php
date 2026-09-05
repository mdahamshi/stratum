<?php

use App\Services\StorageDiscovery\DuSizeParser;

it('parses a single du -sb line into a byte count', function (): void {
    $raw = "12582912\t/var/lib/docker/volumes/jellyfin_config/_data\n";

    expect(DuSizeParser::parse($raw))->toBe(12582912);
});

it('reads the first line only when multiple paths appear', function (): void {
    $raw = <<<'TXT'
4096	/var/lib/docker/volumes/jellyfin_cache/_data
536870912	/var/lib/docker/volumes/pgdata/_data
TXT;

    expect(DuSizeParser::parse($raw))->toBe(4096);
});

it('parses multiple du paths into one size map', function (): void {
    $raw = <<<'TXT'
4096	/var/lib/docker/volumes/jellyfin_cache/_data
536870912	/var/lib/docker/volumes/pgdata/_data
10737418240	/mnt/media/jellyfin
TXT;

    expect(DuSizeParser::parseAll($raw))->toBe([
        ['path' => '/var/lib/docker/volumes/jellyfin_cache/_data', 'size_bytes' => 4096],
        ['path' => '/var/lib/docker/volumes/pgdata/_data', 'size_bytes' => 536870912],
        ['path' => '/mnt/media/jellyfin', 'size_bytes' => 10737418240],
    ]);
});

it('tolerates leading whitespace and CRLF line endings', function (): void {
    $raw = "   8096\t/var/cache\r\n";

    expect(DuSizeParser::parse($raw))->toBe(8096);
});

it('returns null for empty, whitespace-only, or non-numeric output', function (): void {
    expect(DuSizeParser::parse(''))->toBeNull()
        ->and(DuSizeParser::parse("du: cannot access '/gone': No such file or directory\n"))->toBeNull()
        ->and(DuSizeParser::parseAll(''))->toBe([]);
});

it('ignores malformed lines but keeps well-formed siblings', function (): void {
    $raw = "not-a-number\t/path\n1234\t/ok\n";

    expect(DuSizeParser::parseAll($raw))->toBe([
        ['path' => '/ok', 'size_bytes' => 1234],
    ]);
});
