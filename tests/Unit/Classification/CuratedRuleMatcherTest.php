<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/*
 * Resolution step 3 of §3.1 — CONFIDENT via the curated rule table
 * (config/classification_rules.php).
 *
 * Locks the contract for CuratedRuleMatcher: a known application slug plus a
 * mount_path matching one of that app's curated rule entries settles the
 * classification at CONFIDENT tier, with data_nature taken directly from the
 * matched rule (never inferred by the matcher) and confidence from the rule's
 * curated specificity band. On a miss it returns null to fall through to
 * LIKELY. It never touches UserClassificationCorrection (step 2) or the docker
 * label / .backup-policy file (step 1) — those are resolved before this step.
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests. The app
 * slug is reused from ContainerMountParser::imageSlug() via Application.slug,
 * the single source of app identification.
 *
 * The rules array is passed in directly (a slice of config/classification_rules.php)
 * so the matcher is a pure lookup with no app/container dependency.
 */

$rules = [
    'jellyfin' => [
        ['match' => '/cache*', 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'confidence' => 98, 'reason' => 'Known Jellyfin transcode/cache path'],
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Jellyfin config and library metadata'],
    ],
    'immich' => [
        ['match' => '/data/thumbs*', 'data_nature' => DataNature::REGENERATABLE, 'tier' => Tier::CONFIDENT, 'confidence' => 92, 'reason' => 'Generated thumbnails — costly to rebuild on a large library'],
        ['match' => '/data/library*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Original user media'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'jellyfin']): StorageItem
{
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));

    return $item;
}

// An exact known path for a positively-identified app → CONFIDENT with the
// rule's data_nature in the 95–99% specificity band. Here `/config` is a
// wildcard-free literal rule matched exactly → fresh from the curated 99.

it('resolves CONFIDENT from an exact known path on a positively-identified app', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/config'], ['slug' => 'jellyfin']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBeBetween(95, 99)
        ->and($classification?->confidence)->toBe(99);
});

// A partial/pattern match within a known app's directory tree → CONFIDENT with
// confidence in the 85–94% band. Real curated example: an Immich thumbnail path
// under the `/data/thumbs*` pattern is REGENERATABLE (costly to rebuild on a
// large library) and authored at 92.

it('resolves CONFIDENT from a partial/pattern match within a known directory tree', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/data/thumbs/2024/01.jpg'], ['slug' => 'immich']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($classification?->confidence)->toBeBetween(85, 94)
        ->and($classification?->confidence)->toBe(92);
});

// No app detected (no Application / no recognizable slug) → falls through.

it('falls through to null when no app is detected', function () use ($matcher): void {
    $itemWithNoApp = new StorageItem(['mount_path' => '/cache/transcodes']);

    $classification = $matcher->resolve($itemWithNoApp);

    expect($classification)->toBeNull();
});

// An unknown app slug with no curated entries → falls through.

it('falls through to null when the app slug has no curated rules', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/something'], ['slug' => 'unrecognized-app']),
    );

    expect($classification)->toBeNull();
});

// App detected but the path doesn't match any of that app's rule entries. Don't
// match on app identity alone — a Jellyfin container with an unmapped path must
// fall through rather than inheriting some unrelated Jellyfin classification.

it('falls through to null when the app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'jellyfin']),
    );

    expect($classification)->toBeNull();
});

// A wildcard rule matches both the bare directory and any descendant mount. The
// jellyfin `/cache*` rule pins `/cache/transcodes` as a known DERIVED cache path.

it('resolves CONFIDENT DERIVED for a Jellyfin transcode cache path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/cache/transcodes'], ['slug' => 'jellyfin']),
    );

    expect($classification)?->tier->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->confidence)->toBe(98);
});

// The reason string follows the established "tier via source: raw signal"
// convention, embedding the actual rule (app slug + match expression) that fired.

it('renders the reason string in the established format, embedding the actual rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedRuleItem(['mount_path' => '/cache/transcodes'], ['slug' => 'jellyfin']),
    );

    expect($classification?->reason)
        ->toBe('CONFIDENT via curated rule: jellyfin:/cache*');
});

// A malformed rule entry — missing/invalid data_nature — is a config error
// surfaced loudly, never silently defaulted (classification-model.md §2.2).

it('surfaces a curated rule with a missing data_nature as a loud config error', function (): void {
    $brokenMatcher = new CuratedRuleMatcher([
        'broken' => [
            ['match' => '/data', 'data_nature' => 'derived', 'tier' => Tier::CONFIDENT, 'confidence' => 98],
        ],
    ]);

    $brokenMatcher->resolve(curatedRuleItem(['mount_path' => '/data'], ['slug' => 'broken']));
})->throws(RuntimeException::class, 'missing or invalid `data_nature`');

// ---------------------------------------------------------------------------
// Config-integrity sweep — validates EVERY entry in the real curated table.
//
// The matcher above only validates a rule lazily, at the moment a StorageItem
// happens to match it, so a malformed rule for an app nobody has hit yet could
// sit undetected (the app-boot / DI resolution path only binds the array; it
// does not validate contents). This standalone test iterates over every app and
// every rule in config/classification_rules.php — independent of any matching
// scenario — and asserts the same invariants the matcher enforces at match time.
// It matters more as the table grows from today's 3 seed apps toward ~25.
// ---------------------------------------------------------------------------

it('every curated rule in config/classification_rules.php is well-formed', function (): void {
    // Read the real curated table directly (a __DIR__-relative path, since this
    // DB-less unit test has no booted container for base_path()).
    $config = require dirname(__DIR__, 3).'/config/classification_rules.php';

    expect($config)->toBeArray()->not->toBeEmpty();

    foreach ($config as $appSlug => $appRules) {
        expect($appSlug)->toBeString()->not->toBeEmpty();
        expect($appRules)->toBeArray();

        foreach ($appRules as $rule) {
            expect($rule)->toBeArray();

            // `match` — every rule must have a non-empty string match expression.
            expect($rule['match'] ?? null)->toBeString()->not->toBeEmpty();

            // `tier` — only the curated CONFIDENT table lives here.
            expect($rule['tier'] ?? null)->toBe(Tier::CONFIDENT);

            // `data_nature` — must be a real DataNature enum (never inferred).
            expect($rule['data_nature'] ?? null)->toBeInstanceOf(DataNature::class)
                ->not->toBe(DataNature::UNRESOLVED);

            // `confidence` — an integer in the CONFIDENT specificity bands
            // (85–99): 100 is EXPLICIT's marker, and CONFIDENT is never above it.
            expect($rule['confidence'] ?? null)->toBeInt()
                ->toBeGreaterThanOrEqual(85)
                ->toBeLessThanOrEqual(99);
        }
    }
});
