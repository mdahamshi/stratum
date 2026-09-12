<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\CuratedRuleMatcher;
use App\Services\Classification\ExplicitMetadataMatcher;
use App\Services\Classification\HeuristicPatternMatcher;
use App\Services\Classification\NotBackablePathMatcher;
use App\Services\Classification\UnknownFallbackMatcher;
use App\Services\Classification\UserClassificationCorrectionLookupMatcher;
use App\Services\ClassificationEngine;
use Illuminate\Support\Collection;

/*
 * Tier / data_nature matrix — the product's core IP (classification-model.md §1–§2).
 *
 * These tests lock the contract for ClassificationEngine::resolve(). All five
 * §3.1 matchers are implemented (Phase 2 build-order): EXPLICIT metadata
 * (docker label / .backup-policy file), EXPLICIT personal correction, CONFIDENT
 * curated-rule, LIKELY heuristic-pattern, and the terminal UNKNOWN fallback.
 * resolve() has no throwing seams left — when steps 1–4 all return null, the
 * UNKNOWN fallback yields a real UNKNOWN/UNRESOLVED Classification, never an
 * exception.
 *
 * Resolution order under test is §3.1:
 *
 *   1. EXPLICIT  — app-declared metadata (docker label / .backup-policy file)
 *   2. EXPLICIT  — this user's own UserClassificationCorrection (path_signature)
 *   3. CONFIDENT — curated rule table (config/classification_rules.php)
 *   4. LIKELY    — generic heuristic pattern (cache/tmp/tmpfs)
 *   5. UNKNOWN   — no signal, always ask
 *
 * Both EXPLICIT metadata signals are gathered during discovery, never derived
 * here: the docker label lives on Application.metadata.labels (Phase 1.4), and
 * the .backup-policy file is read by StorageDiscoveryService Step 4 into
 * StorageItem.backup_policy_declaration. The label → data_nature mapping under
 * test is the confirmed table in classification-model.md §2.1.
 *
 * Fixtures are unsaved (factory -> make() + ->setRelation()) so no DB / SSH is
 * needed — consistent with the other Unit tests in this codebase.
 */

beforeEach(function (): void {
    // A slice of config/classification_rules.php matching the fixtures below —
    // passed directly so the engine's CuratedRuleMatcher is a pure lookup in
    // this DB-less unit test (the app container isn't booted here).
    $curatedRules = [
        'jellyfin' => [
            ['match' => '/cache*', 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'confidence' => 98, 'reason' => 'Known Jellyfin transcode/cache path'],
        ],
        'postgres' => [
            ['match' => '/var/lib/postgresql/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Primary database data directory'],
        ],
    ];

    $this->engine = new ClassificationEngine(
        new NotBackablePathMatcher,
        new ExplicitMetadataMatcher,
        new UserClassificationCorrectionLookupMatcher,
        new CuratedRuleMatcher($curatedRules),
        new HeuristicPatternMatcher,
        new UnknownFallbackMatcher,
    );
});

/**
 * Build a StorageItem whose related Application (and, for the correction cases,
 * Server) is set without touching the DB.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs  Application attributes (slug, metadata, ...)
 * @param  array<string, mixed>  $serverAttrs  Server attributes (user_id, ...)
 */
function storageItemFor(array $itemAttrs, array $appAttrs, array $serverAttrs = []): StorageItem
{
    $application = new Application($appAttrs);
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', $application);

    if ($serverAttrs !== []) {
        $item->setRelation('server', new Server($serverAttrs));
    }

    return $item;
}

/** @return Collection<int, UserClassificationCorrection> */
function emptyCorrections(): Collection
{
    return new Collection;
}

/**
 * Build a collection of user corrections.
 *
 * @param  list<UserClassificationCorrection>  $corrections
 * @return Collection<int, UserClassificationCorrection>
 */
function correctionsFor(array $corrections): Collection
{
    return new Collection($corrections);
}

// ---------------------------------------------------------------------------
// §3.1 step-by-step: each of the five resolution-order steps in isolation
// ---------------------------------------------------------------------------

// Step 1a — EXPLICIT via docker label (application.metadata.labels.backup)

it('resolves EXPLICIT from a docker backup label, honoring its data_nature', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/cache'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'none']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: none');
});

it('resolves EXPLICIT PERSISTENT from a docker backup label set to daily', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data'],
        ['slug' => 'postgres', 'metadata' => ['labels' => ['backup' => 'daily']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: daily');
});

it('resolves EXPLICIT PERSISTENT from a docker backup label set to hourly', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'hourly']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: hourly');
});

it('resolves EXPLICIT PERSISTENT from a docker backup label set to weekly', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'weekly']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: weekly');
});

// Step 1b — EXPLICIT via .backup-policy file at the mount root
// (recorded by StorageDiscoveryService Step 4 as StorageItem.backup_policy_declaration)

it('resolves EXPLICIT from a .backup-policy file declaring persistent', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data', 'host_path' => '/var/lib/docker/app', 'backup_policy_declaration' => 'persistent'],
        ['slug' => 'custom', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via .backup-policy file: persistent');
});

it('resolves EXPLICIT DERIVED from a .backup-policy file declaring cache', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/cache', 'host_path' => '/var/lib/docker/app', 'backup_policy_declaration' => 'cache'],
        ['slug' => 'custom', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via .backup-policy file: cache');
});

// An unrecognized declaration is stored but treated as no signal (§2.1): the
// path falls through steps 2–4 (no correction, no curated rule, no heuristic
// match) and lands on the terminal UNKNOWN fallback rather than being guessed
// at.

it('does not guess on an unrecognized .backup-policy declaration', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data', 'host_path' => '/var/lib/docker/app', 'backup_policy_declaration' => 'ephemeral'],
        ['slug' => 'custom', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::UNKNOWN)
        ->and($classification->data_nature)->toBe(DataNature::UNRESOLVED);
});

// Step 2 — EXPLICIT via this user's UserClassificationCorrection (path_signature)

it('resolves EXPLICIT from a matching UserClassificationCorrection', function (): void {
    $item = storageItemFor(
        // A Server owner (user_id = 10) is required: the correction lookup is
        // scoped to the current user — the Server's owner, via Server.user_id.
        ['mount_path' => '/cache/transcodes'],
        ['slug' => 'jellyfin', 'metadata' => []],
        ['user_id' => 10],
    );

    $classification = $this->engine->resolve(
        $item,
        correctionsFor([new UserClassificationCorrection([
            'user_id' => 10,
            'path_signature' => 'jellyfin:/cache/transcodes',
            'data_nature' => DataNature::DERIVED,
            'original_tier' => Tier::UNKNOWN,
        ])]),
    );

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via personal correction: derived, originally unknown');
});

// Step 3 — CONFIDENT via the curated rule table (config/classification_rules.php)

it('resolves CONFIDENT from a known app and known curated path', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/cache/transcodes'],
        ['slug' => 'jellyfin', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::CONFIDENT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBeGreaterThanOrEqual(95);
});

it('resolves CONFIDENT PERSISTENT from a known DB config path', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/var/lib/postgresql/data'],
        ['slug' => 'postgres', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::CONFIDENT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT);
});

// Step 4 — LIKELY via generic heuristic pattern

it('resolves LIKELY for a cache-shaped path with no identified app', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/app/tmp'],
        ['slug' => null, 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::LIKELY)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBeBetween(50, 75)
        ->and($classification->reason)->toBe('LIKELY via heuristic pattern: tmp');
});

it('resolves LIKELY for a tmpfs mount regardless of app identity', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data', 'is_tmpfs' => true],
        ['slug' => 'someapp', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::LIKELY)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->reason)->toBe('LIKELY via tmpfs mount type');
});

// Step 5 — UNKNOWN fallback

// The true-UNKNOWN case (no pattern match, not tmpfs): steps 1–4 all return
// null and the terminal UNKNOWN fallback resolves the item — UNKNOWN tier,
// UNRESOLVED data_nature, fixed zero (non-functional) confidence, and the
// no-signal reason string. An exception here would be a regression.

it('resolves UNKNOWN + UNRESOLVED when no signal fires', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data/foo'],
        ['slug' => null, 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::UNKNOWN)
        ->and($classification->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($classification->confidence)->toBe(0)
        ->and($classification->reason)->toBe('UNKNOWN: no signal matched');
});

// ---------------------------------------------------------------------------
// Step 0 — NOT_BACKABLE host fact (is_not_backable)
// ---------------------------------------------------------------------------

// is_not_backable = true → NOT_BACKABLE × EXPLICIT × 100, regardless of other signals

it('resolves NOT_BACKABLE EXPLICIT when is_not_backable is true', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/var/run/docker.sock', 'host_path' => '/var/run/docker.sock', 'is_not_backable' => true],
        ['slug' => null, 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via host fact: mount root is not a directory (device/socket/pipe/single-file bind mount)');
});

// Precedence: is_not_backable = true beats EXPLICIT docker label (step 1)
// A socket with backup: daily label still resolves NOT_BACKABLE — host fact wins

it('prefers NOT_BACKABLE host fact over EXPLICIT docker label', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/var/run/docker.sock', 'host_path' => '/var/run/docker.sock', 'is_not_backable' => true],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'daily']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::NOT_BACKABLE);
});

// Precedence: is_not_backable = true beats heuristic LIKELY match (step 4)
// A tmpfs that is also not_backable (device bind mount) resolves NOT_BACKABLE

it('prefers NOT_BACKABLE host fact over LIKELY tmpfs heuristic', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/dev/sda1', 'host_path' => '/dev/sda1', 'is_not_backable' => true, 'is_tmpfs' => true],
        ['slug' => 'someapp', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::NOT_BACKABLE);
});

// Bypass: is_not_backable = true beats heuristic cache-shaped path (step 4)
// /cache path that would be DERIVED via heuristic still resolves NOT_BACKABLE

it('prefers NOT_BACKABLE host fact over LIKELY cache-shaped heuristic', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/cache/transcodes', 'host_path' => '/some/device', 'is_not_backable' => true],
        ['slug' => null, 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::NOT_BACKABLE);
});

// is_not_backable = false → existing behavior unchanged (normal PERSISTENT still resolves)

it('resolves PERSISTENT when is_not_backable is false and docker label declares daily', function (): void {
    $item = storageItemFor(
        ['mount_path' => '/data', 'host_path' => '/var/lib/docker/volumes/data/_data', 'is_not_backable' => false],
        ['slug' => 'postgres', 'metadata' => ['labels' => ['backup' => 'daily']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: daily');
});

// ---------------------------------------------------------------------------
// §3.1 — resolution ORDER: a higher-priority signal beats a lower one
// ---------------------------------------------------------------------------

it('prefers EXPLICIT docker label over a heuristic LIKELY match', function (): void {
    // The mount path looks cache-shaped (would trip LIKELY), but the app declares
    // intent via a docker label → MUST resolve EXPLICIT, never LIKELY.
    $item = storageItemFor(
        ['mount_path' => '/cache'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'none']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT);
});

it('prefers EXPLICIT UserClassificationCorrection over a curated CONFIDENT rule', function (): void {
    // "/cache/transcodes" on Jellyfin is a known curated CONFIDENT path, but this
    // user already corrected it → EXPLICIT wins.
    $item = storageItemFor(
        ['mount_path' => '/cache/transcodes'],
        ['slug' => 'jellyfin', 'metadata' => []],
        ['user_id' => 10],
    );

    $classification = $this->engine->resolve(
        $item,
        correctionsFor([new UserClassificationCorrection([
            'user_id' => 10,
            'path_signature' => 'jellyfin:/cache/transcodes',
            'data_nature' => DataNature::PERSISTENT,
            'original_tier' => Tier::UNKNOWN,
        ])]),
    );

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT);
});

it('prefers CONFIDENT curated rule over a heuristic LIKELY match', function (): void {
    // Jellyfin /cache is known to the curated table (CONFIDENT) even though the
    // bare path looks cache-shaped (LIKELY).
    $item = storageItemFor(
        ['mount_path' => '/cache/transcodes'],
        ['slug' => 'jellyfin', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::CONFIDENT);
});

it('prefers the EXPLICIT .backup-policy file over a curated CONFIDENT rule', function (): void {
    // A known app path would curate CONFIDENT, but an explicit .backup-policy
    // file at the root overrides it → EXPLICIT.
    $item = storageItemFor(
        ['mount_path' => '/cache/transcodes', 'host_path' => '/var/lib/docker/app', 'backup_policy_declaration' => 'persistent'],
        ['slug' => 'jellyfin', 'metadata' => []],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT);
});

// ---------------------------------------------------------------------------
// §1 / §3 — a confidence *number* never changes tier behavior (documented intent)
// ---------------------------------------------------------------------------

/*
 * There is no implementation yet, so this is a test-writing constraint rather
 * than an executable assertion: a ConfidenceEngine/rule adjustment may move a
 * value WITHIN the assigned tier (e.g. LIKELY 55% → 70%) but must never
 * promote or demote to another tier (e.g. LIKELY → CONFIDENT), and must never
 * change data_nature. When the engine lands, add cases here proving an
 * 85% LIKELY resource and a 95% LIKELY resource behave identically at the
 * policy level (both ASK via BackupPolicyResolver), and that only a real rule
 * match promotes the tier.
 */

// The matrix above already asserts tiers are driven by signal source, not by
// confidence magnitude. No executable assertion is possible until a
// confidence-adjustment implementation exists — see the block comment above.

// ---------------------------------------------------------------------------
// UNRESOLVED × EXPLICIT — impossible state, asserted at assignment time
// ---------------------------------------------------------------------------

it('never assigns UNRESOLVED data_nature together with EXPLICIT tier', function (): void {
    // BackupPolicyResolver (Phase 0.4) already throws for this pair at policy
    // time. The classification engine itself must never produce such a pair:
    // every path to EXPLICIT tier (§2.1 label/file, §3.1 correction) also sets a
    // concrete data_nature, so this combination is semantically unreachable.
    $item = storageItemFor(
        ['mount_path' => '/cache'],
        ['slug' => 'custom', 'metadata' => ['labels' => ['backup' => 'none']]],
    );

    $classification = $this->engine->resolve($item, emptyCorrections());

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->not->toBe(DataNature::UNRESOLVED);
});
