<?php

use App\Services\StorageDiscovery\BackupPolicyDeclarationParser;

it('parses a .backup-policy file declaring persistent', function (): void {
    expect(BackupPolicyDeclarationParser::parse("persistent\n"))->toBe('persistent');
});

it('parses a .backup-policy file declaring cache', function (): void {
    expect(BackupPolicyDeclarationParser::parse("cache\n"))->toBe('cache');
});

it('tolerates leading/trailing whitespace and CRLF line endings', function (): void {
    expect(BackupPolicyDeclarationParser::parse("   persistent\r\n"))->toBe('persistent');
});

it('returns null for the absent file (empty stdout)', function (): void {
    expect(BackupPolicyDeclarationParser::parse(''))->toBeNull();
});

it('returns null for whitespace-only output', function (): void {
    expect(BackupPolicyDeclarationParser::parse("\n  \n"))->toBeNull();
});

it('keeps unrecognized content verbatim for the engine to judge', function (): void {
    // Discovery records the fact as-is; whether it is a valid declaration
    // (`persistent` / `cache`) is a classification-time judgement (§2.1).
    expect(BackupPolicyDeclarationParser::parse("keep everything\n"))->toBe('keep everything');
});

it('parses a batched sentinel-framed stream into per-path sections', function (): void {
    $raw = "[P:/mnt/media/jellyfin]\npersistent\n[P:/srv/cache]\ncache\n[P:/srv/empty]\n[P:/srv/plain]\n";

    expect(BackupPolicyDeclarationParser::parseBatched($raw))->toBe([
        ['path' => '/mnt/media/jellyfin', 'declaration' => 'persistent'],
        ['path' => '/srv/cache', 'declaration' => 'cache'],
        ['path' => '/srv/empty', 'declaration' => null],
        ['path' => '/srv/plain', 'declaration' => null],
    ]);
});

it('keeps multi-line declarations verbatim and preserves the parse() trim semantics', function (): void {
    $raw = "[P:/data]\n  keep everything\n  second line  \n";

    expect(BackupPolicyDeclarationParser::parseBatched($raw))->toBe([
        ['path' => '/data', 'declaration' => "keep everything\n  second line"],
    ]);
});

it('returns no sections for empty output', function (): void {
    expect(BackupPolicyDeclarationParser::parseBatched(''))->toBe([]);
});
