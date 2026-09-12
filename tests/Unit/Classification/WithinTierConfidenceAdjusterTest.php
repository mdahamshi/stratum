<?php

use App\Enums\Tier;
use App\Models\StorageItem;
use App\Services\Classification\WithinTierConfidenceAdjuster;

/**
 * Within-tier corroborating confidence nudge (display-only) —
 * classification-model.md §3 / build-order.md §7.5 GF-3.
 *
 * Locks the contract for WithinTierConfidenceAdjuster: a LIKELY classification
 * whose mount_path matches a disposable pattern may have its displayed
 * confidence nudged up within the 50–75 LIKELY band based on file-level
 * corroboration signals. The adjuster never changes tier or data_nature,
 * never leaves the LIKELY band, and never touches non-LIKELY tiers.
 *
 * Pure logic — no DB, no SSH. Fixtures are unsaved StorageItem models.
 */
$adjuster = new WithinTierConfidenceAdjuster;

function storageItem(array $attrs = []): StorageItem
{
    return new StorageItem($attrs);
}

// Non-LIKELY tiers are never touched.

it('returns confidence unchanged for EXPLICIT tier', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/app/cache']);
    $result = $adjuster->adjust($item, Tier::EXPLICIT, 100);

    expect($result)->toBe(100);
});

it('returns confidence unchanged for CONFIDENT tier', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/app/cache']);
    $result = $adjuster->adjust($item, Tier::CONFIDENT, 98);

    expect($result)->toBe(98);
});

it('returns confidence unchanged for UNKNOWN tier', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/app/cache']);
    $result = $adjuster->adjust($item, Tier::UNKNOWN, 0);

    expect($result)->toBe(0);
});

// LIKELY tier with non-matching path is unchanged.

it('returns confidence unchanged for LIKELY with non-cache path', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/data/foo']);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

// LIKELY tier with matching path but no corroborating signals is unchanged.

it('returns confidence unchanged for LIKELY cache path with no file/cache_dir_hits signals', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/app/cache']);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

it('returns confidence unchanged for LIKELY tmp path with no signals', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/var/tmp']);
    $result = $adjuster->adjust($item, Tier::LIKELY, 65);

    expect($result)->toBe(65);
});

it('returns confidence unchanged for LIKELY .cache path with no signals', function () use ($adjuster): void {
    $item = storageItem(['mount_path' => '/home/user/.cache']);
    $result = $adjuster->adjust($item, Tier::LIKELY, 75);

    expect($result)->toBe(75);
});

// File-count pair alone nudges +5.

it('nudges +5 for LIKELY cache path with file-count corroboration', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'file_count' => 100,
        'recently_modified_file_count' => 20,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(65);
});

it('nudges +5 for LIKELY tmp path with file-count corroboration', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/tmp',
        'file_count' => 50,
        'recently_modified_file_count' => 10,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 65);

    expect($result)->toBe(70);
});

it('does not nudge when file_count < 50', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'file_count' => 49,
        'recently_modified_file_count' => 20,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

it('does not nudge when recently_modified_file_count < 10', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'file_count' => 100,
        'recently_modified_file_count' => 9,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

// cache_dir_hits alone nudges +5.

it('nudges +5 for LIKELY cache path with cache_dir_hits', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache', 'transcodes'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(65);
});

it('nudges +5 for LIKELY node_modules path with cache_dir_hits', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/node_modules',
        'cache_dir_hits' => ['.cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(65);
});

it('does not nudge when cache_dir_hits is empty array', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => [],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

it('does not nudge when cache_dir_hits is null', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => null,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

// Both signals nudge +10.

it('nudges +10 for LIKELY cache path with both cache_dir_hits and file-count signals', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache'],
        'file_count' => 100,
        'recently_modified_file_count' => 20,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(70);
});

it('nudges +10 for LIKELY .next/cache path with both signals', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/.next/cache',
        'cache_dir_hits' => ['.next/cache'],
        'file_count' => 200,
        'recently_modified_file_count' => 50,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 65);

    expect($result)->toBe(75);
});

// Hard cap at 75 (LIKELY ceiling).

it('caps at 75 when base 75 gets +10 nudge', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache'],
        'file_count' => 100,
        'recently_modified_file_count' => 20,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 75);

    expect($result)->toBe(75);
});

it('caps at 75 when base 70 gets +10 nudge', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache'],
        'file_count' => 100,
        'recently_modified_file_count' => 20,
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 70);

    expect($result)->toBe(75);
});

it('caps at 75 when base 72 gets +5 nudge', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 72);

    expect($result)->toBe(75);
});

// Strict segment matching — same semantics as HeuristicPatternMatcher.

it('does not match when pattern name appears inside a longer segment', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/mycache_data',
        'cache_dir_hits' => ['cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

it('matches .cache as a distinct segment', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/home/user/.cache',
        'cache_dir_hits' => ['.cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(65);
});

it('matches .next/cache sequence anywhere in path', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/.next/cache/static',
        'cache_dir_hits' => ['.next/cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(65);
});

it('does not match .next/cache when only .next is present', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/.next',
        'cache_dir_hits' => ['.next/cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 60);

    expect($result)->toBe(60);
});

it('matches all seven disposable patterns', function () use ($adjuster): void {
    $patterns = [
        '/app/cache',
        '/var/tmp',
        '/home/user/.cache',
        '/app/node_modules',
        '/src/__pycache__',
        '/dist/build',
        '/app/.next/cache',
    ];

    foreach ($patterns as $path) {
        $item = storageItem([
            'mount_path' => $path,
            'cache_dir_hits' => ['test'],
        ]);
        $result = $adjuster->adjust($item, Tier::LIKELY, 60);
        expect($result)->toBe(65);
    }
});

// Confidence can be null in the classification row.

it('handles null confidence gracefully (treats as 0)', function () use ($adjuster): void {
    $item = storageItem([
        'mount_path' => '/app/cache',
        'cache_dir_hits' => ['cache'],
    ]);
    $result = $adjuster->adjust($item, Tier::LIKELY, 0);

    expect($result)->toBe(5);
});
