<?php

use App\Services\Classification\DisposablePatternMatcher;

/**
 * Shared disposable pattern matching logic — locks the core signal
 * semantics so both HeuristicPatternMatcher (step 4 resolution) and
 * WithinTierConfidenceAdjuster (corroboration nudge) delegate to one source.
 *
 * Matching rule — `cache` is matched case-insensitively as a substring of
 * any path segment (so `docker-cache`, `mycache_data`, `Cache` match); the
 * other patterns keep strict full-segment equality; `.next/cache` stays a
 * two-segment sequence. Patterns match anywhere in the path, not just at the
 * leaf. A false positive only surfaces an ASK prompt — never a silent
 * exclusion.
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
    expect($matcher->matches('/app/tmpdata'))->toBeFalse();
});

it('matches cache as a substring of a .cache segment too', function () use ($matcher): void {
    expect($matcher->matches('/app/.cache'))->toBeTrue(); // .cache IS a pattern
    expect($matcher->matchedPatterns('/app/.cache'))->toEqual(['cache', '.cache']);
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

// Cache pattern — case-insensitive substring of any path segment

it('matches cache as a substring in docker-cache', function () use ($matcher): void {
    expect($matcher->matches('/app/docker-cache'))->toBeTrue();
    expect($matcher->matchedPatterns('/app/docker-cache'))->toEqual(['cache']);
});

it('matches cache as a substring in mycache_data', function () use ($matcher): void {
    expect($matcher->matches('/app/mycache_data'))->toBeTrue();
    expect($matcher->matchedPatterns('/app/mycache_data'))->toEqual(['cache']);
});

it('matches cache case-insensitively in Cache', function () use ($matcher): void {
    expect($matcher->matches('/app/Cache'))->toBeTrue();
    expect($matcher->matchedPatterns('/app/Cache'))->toEqual(['cache']);
});

it('does not match tmp as a substring in tmpdata', function () use ($matcher): void {
    expect($matcher->matches('/app/tmpdata'))->toBeFalse();
});
