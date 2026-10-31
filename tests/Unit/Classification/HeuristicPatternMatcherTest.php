<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\StorageItem;
use App\Services\Classification\HeuristicPatternMatcher;

/*
 * Resolution step 4 of §3.1 — LIKELY via generic heuristic pattern
 * (classification-model.md §2.3).
 *
 * Locks the contract for HeuristicPatternMatcher: a mount_path containing a
 * segment that matches one of the seven known disposable-data patterns, or a
 * StorageItem whose is_tmpfs fact is true, settles the classification at
 * LIKELY tier with DERIVED data_nature. tmpfs ALONE fires — no name-pattern
 * corroboration required (the "strong independent signal" reading, documented
 * in .ai/rules/classification.md). The `cache` pattern is matched
 * case-insensitively as a substring of any path segment, so '/app/mycache_data'
 * resolves to LIKELY; the other patterns keep strict full-segment equality
 * ('/app/tmpdata' falls through to null). On a total miss the matcher returns
 * null so the engine continues to step 5 (UNKNOWN).
 *
 * The matcher is app-agnostic by design (§2.3's "no app identified" fallback
 * tier) and reads only facts StorageItem already carries — it needs no
 * Application, no Server, and no DB or SSH.
 *
 * It never touches rate-confirmed signals (steps 1–3): no docker label, no
 * .backup-policy file, no corrections, no curated rules.
 */

$matcher = new HeuristicPatternMatcher;

/**
 * A StorageItem with the given attributes — no relations attached, since this
 * matcher must not read any.
 *
 * @param  array<string, mixed>  $attrs
 */
function heuristicItem(array $attrs): StorageItem
{
    return new StorageItem($attrs);
}

// Each of the seven §2.3 patterns fires LIKELY with DERIVED data_nature and a
// confidence in the 50–75% band, matched as a strict path segment anywhere in
// the path.

it('resolves LIKELY DERIVED when a path segment matches cache', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache']));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->confidence)->toBeBetween(50, 75);
});

it('resolves LIKELY DERIVED when a path segment matches tmp', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/tmp']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

it('resolves LIKELY DERIVED when a path segment matches .cache', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/home/app/.cache']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

it('resolves LIKELY DERIVED when a path segment matches node_modules', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/node_modules']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

it('resolves LIKELY DERIVED when a path segment matches __pycache__', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/srv/app/__pycache__']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

it('resolves LIKELY DERIVED when a path segment matches build', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/build']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

it('resolves LIKELY DERIVED when a path contains the .next/cache segment sequence', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/.next/cache']));

    expect($classification)?->tier->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

// tmpfs alone (decision: fires LIKELY) — §2.3's "or ... a strong independent
// signal" reading. No pattern match needed.

it('resolves LIKELY from a tmpfs mount even when the path matches no pattern', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/import-data', 'is_tmpfs' => true]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED);
});

// Both signals together score at the top of the LIKELY band.

it('scores both signals higher than either signal alone', function () use ($matcher): void {
    $patternOnly = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache', 'is_tmpfs' => false]));
    $tmpfsOnly = $matcher->resolve(heuristicItem(['mount_path' => '/app/import-data', 'is_tmpfs' => true]));
    $both = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache', 'is_tmpfs' => true]));

    expect($patternOnly?->confidence)->toBe(60)
        ->and($tmpfsOnly?->confidence)->toBe(65)
        ->and($both?->confidence)->toBe(75)
        ->and($both?->confidence)->toBeGreaterThan($tmpfsOnly?->confidence);
});

// Strict segment matching — a substring that merely contains a pattern name
// is not a match, so the path falls through to null.

it('does not match when a pattern name only appears inside a longer segment', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/tmpdata']));

    expect($classification)->toBeNull();
});

it('matches cache as a substring of a .cache segment', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/.cache']));

    expect($classification?->reason)->toBe('LIKELY via heuristic pattern: cache, .cache');
});

it('does not match the .next/cache sequence when only .next is present', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/.next']));

    expect($classification)->toBeNull();
});

it('matches the .next/cache sequence anywhere in the path, not only at the leaf', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/.next/cache/static']));

    expect($classification)?->tier->toBe(Tier::LIKELY);
});

// A total miss — no pattern segment, not a tmpfs mount — falls through to null.

it('returns null when no pattern matches and the mount is not tmpfs', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/data/foo']));

    expect($classification)->toBeNull();
});

// Reason string — the established "TIER via SOURCE: raw signal" convention,
// embedding exactly which signal(s) fired.

it('renders the reason with the matched pattern as the raw signal', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache']));

    expect($classification?->reason)->toBe('LIKELY via heuristic pattern: cache');
});

it('renders every matched pattern when a path matches several', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/tmp/cache']));

    expect($classification?->reason)->toBe('LIKELY via heuristic pattern: cache, tmp');
});

it('renders the tmpfs mount type as the raw signal when only tmpfs fires', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/import-data', 'is_tmpfs' => true]));

    expect($classification?->reason)->toBe('LIKELY via tmpfs mount type');
});

it('renders both signals in the reason when both fire', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache', 'is_tmpfs' => true]));

    expect($classification?->reason)->toBe('LIKELY via heuristic pattern: cache; tmpfs mount type');
});

// Confidence is display-only within the tier — the same LIKELY-tier contract
// regardless of which signal fired or the confidence magnitude.

it('keeps tier and data_nature constant across the confidence band', function () use ($matcher): void {
    $patternOnly = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache']));
    $both = $matcher->resolve(heuristicItem(['mount_path' => '/app/cache', 'is_tmpfs' => true]));

    expect($patternOnly?->tier)->toBe(Tier::LIKELY)
        ->and($both?->tier)->toBe(Tier::LIKELY)
        ->and($patternOnly?->data_nature)->toBe(DataNature::DERIVED)
        ->and($both?->data_nature)->toBe(DataNature::DERIVED);
});

// Host-path collection — cache-named host path with generic mount path

it('resolves LIKELY DERIVED from a cache-named host_path with a generic mount_path', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem([
        'mount_path' => '/data',
        'host_path' => '/mnt/docker-cache',
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::LIKELY)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->reason)->toBe('LIKELY via heuristic pattern: cache');
});

it('reports cache only once when both mount_path and host_path match', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem([
        'mount_path' => '/app/cache',
        'host_path' => '/mnt/docker-cache',
    ]));

    expect($classification?->reason)->toBe('LIKELY via heuristic pattern: cache');
});

it('skips a null host_path', function () use ($matcher): void {
    $classification = $matcher->resolve(heuristicItem([
        'mount_path' => '/data',
        'host_path' => null,
    ]));

    expect($classification)->toBeNull();
});
