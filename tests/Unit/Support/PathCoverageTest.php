<?php

use App\Support\PathCoverage;

it('returns true for an exact match after rtrimming both sides', function (): void {
    expect(PathCoverage::coveredBy('/srv/app/', ['/srv/app']))->toBeTrue()
        ->and(PathCoverage::coveredBy('/srv/app', ['/srv/app/']))->toBeTrue();
});

it('returns true for a path under a root', function (): void {
    expect(PathCoverage::coveredBy('/srv/app/data/file.txt', ['/srv/app']))->toBeTrue()
        ->and(PathCoverage::coveredBy('/srv/app/data/file.txt', ['/srv/other', '/srv/app']))->toBeTrue();
});

it('returns false when no root covers the path and skips empty and non-string roots', function (): void {
    expect(PathCoverage::coveredBy('/srv/app2', ['/srv/app', '', null, 123]))->toBeFalse()
        ->and(PathCoverage::coveredBy('/srv/app/data', ['/srv/app2', '', null]))->toBeFalse();
});

it('normalizes trailing slashes on both the path and the roots', function (): void {
    expect(PathCoverage::coveredBy('/srv/app///', ['/srv/app//']))->toBeTrue()
        ->and(PathCoverage::coveredBy('/srv/app/sub/', ['/srv/app/']))->toBeTrue();
});

it('returns false for an empty roots list', function (): void {
    expect(PathCoverage::coveredBy('/srv/app', []))->toBeFalse();
});
