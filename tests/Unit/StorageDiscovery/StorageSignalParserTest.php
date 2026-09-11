<?php

use App\Services\StorageDiscovery\StorageSignalParser;

it('parses cache/tmp directory hits as relative paths', function (): void {
    $raw = "cache\nconfig/cache\ntmp\n.cache\n";

    expect(StorageSignalParser::parseCacheDirHits($raw))->toBe([
        'cache',
        'config/cache',
        'tmp',
        '.cache',
    ]);
});

it('returns an empty list when no cache-named directories are found', function (): void {
    expect(StorageSignalParser::parseCacheDirHits(''))->toBe([])
        ->and(StorageSignalParser::parseCacheDirHits("\n\n  \n"))->toBe([]);
});

it('parses labelled file and recently-modified counts', function (): void {
    $raw = "file_count=     2481\nrecently_modified=12\n";

    expect(StorageSignalParser::parseCounts($raw))->toBe([
        'file_count' => 2481,
        'recently_modified_file_count' => 12,
    ]);
});

it('leaves missing or non-numeric counts null', function (): void {
    expect(StorageSignalParser::parseCounts(''))->toBe([
        'file_count' => null,
        'recently_modified_file_count' => null,
    ])
        ->and(StorageSignalParser::parseCounts("file_count=abc\nrecently_modified=\n"))->toBe([
            'file_count' => null,
            'recently_modified_file_count' => null,
        ])
        ->and(StorageSignalParser::parseCounts("recently_modified=3\nx_count=9\n"))->toBe([
            'file_count' => null,
            'recently_modified_file_count' => 3,
        ]);
});

it('parses batched file records from epoch|path lines', function (): void {
    $raw = "1678898231.123456\t/premature\n1678899000.00000|/path/one\nnot-a-line\n|empty\n123|/path/two\nbad.record /no\n";

    expect(StorageSignalParser::parseFileRecords($raw))->toHaveCount(2)
        ->and(StorageSignalParser::parseFileRecords($raw))->toContainEqual(['path' => '/path/one', 'modified_at' => 1678899000.0])
        ->and(StorageSignalParser::parseFileRecords($raw))->toContainEqual(['path' => '/path/two', 'modified_at' => 123.0]);
});

it('returns an empty record set for empty or unparseable output', function (): void {
    expect(StorageSignalParser::parseFileRecords(''))->toBe([])
        ->and(StorageSignalParser::parseFileRecords("\n\n  \n"))->toBe([])
        ->and(StorageSignalParser::parseFileRecords("no separator here\n"))->toBe([]);
});
