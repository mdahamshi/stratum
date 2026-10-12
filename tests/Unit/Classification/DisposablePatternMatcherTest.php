<?php

use App\Services\Classification\DisposablePatternMatcher;

/**
 * Shared disposable pattern matching logic — locks the core signal
 * semantics so both HeuristicPatternMatcher (step 4 resolution) and
 * WithinTierConfidenceAdjuster (corroboration nudge) delegate to one source.
 *
 * Matching rule — STRICT full-segment equality, never substring: the
 * mount_path is split on '/' and a single-segment pattern (e.g. 'cache')
 * fires only when a complete path segment equals it, so '/app/mycache_data'
 * does NOT match 'cache' ('mycache_data' is not the segment 'cache'). The
 * two-segment pattern '.next/cache' fires when the consecutive segments
 * '.next' then 'cache' appear in the path (e.g. '/app/.next/cache').
 * Patterns match anywhere in the path, not just at the leaf.
 */
$matcher = new DisposablePatternMatcher;

// Single-segment patterns (each of the seven §2.3 patterns fires)

it('matches single-segment pattern cache', function () use ($matcher): void {
    expect($matcher->matches('/app/cache'))->toBeTrue();
});

it('matches single-segment pattern tmp', function () use ($matcher): void {
    expect($matcher->matches('/var/tmp'))->toBeTrue();
});

it('matches single-segment pattern .cache', function () use ($matcher): void {
    expect($matcher->matches('/home/user/.cache'))->toBeTrue();
});

it('matches single-segment pattern node_modules', function () use ($matcher): void {
    expect($matcher->matches('/app/node_modules'))->toBeTrue();
});

it('matches single-segment pattern __pycache__', function () use ($matcher): void {
    expect($matcher->matches('/src/__pycache__'))->toBeTrue();
});

it('matches single-segment pattern build', function () use ($matcher): void {
    expect($matcher->matches('/dist/build'))->toBeTrue();
});

// Multi-segment pattern

it('matches multi-segment pattern .next/cache', function () use ($matcher): void {
    expect($matcher->matches('/app/.next/cache'))->toBeTrue();
});

it('matches .next/cache anywhere in the path, not only at the leaf', function () use ($matcher): void {
    expect($matcher->matches('/app/.next/cache/static'))->toBeTrue();
});

// Non-match paths — strict full-segment equality, never substring

it('does not match when pattern name appears inside a longer segment', function () use ($matcher): void {
    expect($matcher->matches('/app/mycache_data'))->toBeFalse();
});

it('does not match cache against a .cache segment', function () use ($matcher): void {
    expect($matcher->matches('/app/.cache'))->toBeTrue(); // .cache IS a pattern
    expect($matcher->matchedPatterns('/app/.cache'))->toEqual(['.cache']);
});

it('does not match the .next/cache sequence when only .next is present', function () use ($matcher): void {
    expect($matcher->matches('/app/.next'))->toBeFalse();
});

it('returns false for a path with no disposable patterns', function () use ($matcher): void {
    expect($matcher->matches('/data/foo'))->toBeFalse();
});

it('returns empty array from matchedPatterns for non-matching path', function () use ($matcher): void {
    expect($matcher->matchedPatterns('/data/foo'))->toEqual([]);
});

it('returns all matched patterns when a path matches several', function () use ($matcher): void {
    // Patterns are returned in the order they appear in DISPOSABLE_PATTERNS
    expect($matcher->matchedPatterns('/app/tmp/cache'))->toEqual(['cache', 'tmp']);
});

it('returns matched patterns for .next/cache sequence', function () use ($matcher): void {
    // Both 'cache' (single segment) and '.next/cache' (multi-segment) match
    expect($matcher->matchedPatterns('/app/.next/cache'))->toEqual(['cache', '.next/cache']);
});
