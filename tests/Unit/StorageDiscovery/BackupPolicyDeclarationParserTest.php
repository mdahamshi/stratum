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
