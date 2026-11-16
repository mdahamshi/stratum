<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);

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
 *
 * This file also carries the shipped-config datasets folded in from the five
 * former Curated*RulesTest files (CuratedDatabaseRulesTest, CuratedPlexRulesTest,
 * CuratedSelfhostRulesTest, CuratedSelfhostAppsRulesTest,
 * CuratedMediaStackRulesTest). Those cases construct the matcher from the REAL
 * shipped table — config('classification_rules') — resolved through the booted
 * Tests\TestCase below, so they pin the actual shipped rule data (the value the
 * deleted Feature ClassificationEngineResolutionOrderTest carried via its
 * immich case) rather than a hand-built slice.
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

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedDbRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'mysql']): StorageItem
{
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));

    return $item;
}

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedMediaStackRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'sonarr']): StorageItem
{
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));

    return $item;
}

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedPlexRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'plex']): StorageItem
{
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));

    return $item;
}

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedSelfhostAppsRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'ghost']): StorageItem
{
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));

    return $item;
}

/**
 * A StorageItem on the given app slug with the given mount_path.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 */
function curatedSelfhostRuleItem(array $itemAttrs, array $appAttrs = ['slug' => 'nextcloud']): StorageItem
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
    // Read the real curated table directly from the shipped config file.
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

// ---------------------------------------------------------------------------
// Shipped-config datasets — the five former Curated*RulesTest files folded
// into parameterized cases:
//
//   CuratedDatabaseRulesTest      (GF-1a: MySQL, MariaDB, MongoDB, Redis)
//   CuratedPlexRulesTest          (GF-1b: Plex)
//   CuratedSelfhostRulesTest      (GF-1c: Nextcloud, Vaultwarden)
//   CuratedSelfhostAppsRulesTest  (GF-1d: Ghost, WordPress, n8n, Gitea)
//   CuratedMediaStackRulesTest    (GF-1e: Sonarr, Radarr, Prowlarr, qBittorrent)
//
// Unlike the hand-built slice at the top of this file, every case below
// constructs the matcher from the REAL shipped table —
// config('classification_rules') — so the folded assertions keep pinning the
// actual shipped rule data (the value the deleted Feature
// ClassificationEngineResolutionOrderTest carried via its immich case).
//
// Each case preserves the original test's exact expectation: tier,
// data_nature, confidence, and the full reason string. The original it()
// description is reused verbatim as the dataset key, so every deleted
// assertion maps 1:1 onto a case name here.
//
// Fixtures stay unsaved (new StorageItem/Application with setRelation) so no
// DB is needed; app slugs are ContainerMountParser::imageSlug() output via
// Application.slug.
// ---------------------------------------------------------------------------

/**
 * The matcher as production wires it: built from the REAL shipped curated
 * table (config('classification_rules')), never a hand-built slice. Called
 * inside test bodies because Pest loads this file before any application
 * container exists — the booted Tests\TestCase (uses() above) provides the
 * config repository at test time.
 */
function shippedCuratedRuleMatcher(): CuratedRuleMatcher
{
    return new CuratedRuleMatcher(config('classification_rules'));
}

// --- GF-1a: database group (MySQL, MariaDB, MongoDB, Redis) ----------------
// Each app slug matches ContainerMountParser::imageSlug() output:
// mysql, mariadb, mongo, redis.

$databaseGroupRuleCases = [
    'resolves CONFIDENT PERSISTENT for MySQL exact datadir' => ['mysql', '/var/lib/mysql', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: mysql:/var/lib/mysql'],
    'resolves CONFIDENT PERSISTENT for MariaDB exact datadir' => ['mariadb', '/var/lib/mysql', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: mariadb:/var/lib/mysql'],
    'resolves CONFIDENT PERSISTENT for MongoDB primary data directory' => ['mongo', '/data/db', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: mongo:/data/db'],
    'resolves CONFIDENT PERSISTENT for MongoDB configdb directory' => ['mongo', '/data/configdb', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: mongo:/data/configdb'],
    'resolves CONFIDENT PERSISTENT for Redis bare persistence directory' => ['redis', '/data', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: redis:/data*'],
    'resolves CONFIDENT PERSISTENT for Redis descendant path under /data' => ['redis', '/data/appendonlydir', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: redis:/data*'],
];

it('resolves the shipped GF-1a database-group rules to their pinned classification', function (
    string $slug,
    string $mountPath,
    Tier $tier,
    DataNature $dataNature,
    int $confidence,
    string $reason,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedDbRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe($tier)
        ->and($classification?->data_nature)->toBe($dataNature)
        ->and($classification?->confidence)->toBe($confidence)
        ->and($classification?->reason)->toBe($reason);
})->with($databaseGroupRuleCases);

// --- GF-1e: *arr stack + qBittorrent (Sonarr, Radarr, Prowlarr, qBittorrent)
// App slug matches ContainerMountParser::imageSlug() output:
// sonarr, radarr, prowlarr, qbittorrent.

$mediaStackGroupRuleCases = [
    'resolves CONFIDENT PERSISTENT for Sonarr exact config path' => ['sonarr', '/config', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: sonarr:/config'],
    'resolves CONFIDENT PERSISTENT for Radarr exact config path' => ['radarr', '/config', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: radarr:/config'],
    'resolves CONFIDENT PERSISTENT for Prowlarr exact config path' => ['prowlarr', '/config', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: prowlarr:/config'],
    'resolves CONFIDENT PERSISTENT for qBittorrent exact config path' => ['qbittorrent', '/config', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: qbittorrent:/config'],
];

it('resolves the shipped GF-1e media-stack rules to their pinned classification', function (
    string $slug,
    string $mountPath,
    Tier $tier,
    DataNature $dataNature,
    int $confidence,
    string $reason,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedMediaStackRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe($tier)
        ->and($classification?->data_nature)->toBe($dataNature)
        ->and($classification?->confidence)->toBe($confidence)
        ->and($classification?->reason)->toBe($reason);
})->with($mediaStackGroupRuleCases);

// --- GF-1b: Plex ------------------------------------------------------------
// App slug matches ContainerMountParser::imageSlug() output:
// linuxserver/plex → `plex` (the dominant deployment; NOT `pms-docker`).
// Do not curate /tv, /movies etc. — user-mapped media paths are not a fixed
// curated signal in this group.

$plexGroupRuleCases = [
    'resolves CONFIDENT PERSISTENT for Plex exact config path' => ['plex', '/config', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: plex:/config'],
    'resolves CONFIDENT DERIVED for Plex bare transcode directory' => ['plex', '/transcode', Tier::CONFIDENT, DataNature::DERIVED, 98, 'CONFIDENT via curated rule: plex:/transcode*'],
    'resolves CONFIDENT DERIVED for Plex transcode descendant path' => ['plex', '/transcode/sessions', Tier::CONFIDENT, DataNature::DERIVED, 98, 'CONFIDENT via curated rule: plex:/transcode*'],
];

it('resolves the shipped GF-1b Plex rules to their pinned classification', function (
    string $slug,
    string $mountPath,
    Tier $tier,
    DataNature $dataNature,
    int $confidence,
    string $reason,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedPlexRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe($tier)
        ->and($classification?->data_nature)->toBe($dataNature)
        ->and($classification?->confidence)->toBe($confidence)
        ->and($classification?->reason)->toBe($reason);
})->with($plexGroupRuleCases);

// --- GF-1d: self-hosted apps (Ghost, WordPress, n8n, Gitea) -----------------
// App slug matches ContainerMountParser::imageSlug() output:
// ghost, wordpress, n8n, gitea.

$selfhostAppsGroupRuleCases = [
    'resolves CONFIDENT PERSISTENT for Ghost exact content path' => ['ghost', '/var/lib/ghost/content', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: ghost:/var/lib/ghost/content'],
    'resolves CONFIDENT PERSISTENT for WordPress web root bare path' => ['wordpress', '/var/www/html', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: wordpress:/var/www/html*'],
    'resolves CONFIDENT PERSISTENT for WordPress web root descendant path' => ['wordpress', '/var/www/html/wp-content/uploads', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: wordpress:/var/www/html*'],
    'resolves CONFIDENT PERSISTENT for n8n bare config path' => ['n8n', '/home/node/.n8n', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: n8n:/home/node/.n8n*'],
    'resolves CONFIDENT PERSISTENT for n8n config descendant path' => ['n8n', '/home/node/.n8n/database.sqlite', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: n8n:/home/node/.n8n*'],
    'resolves CONFIDENT PERSISTENT for Gitea bare data path' => ['gitea', '/data', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: gitea:/data*'],
    'resolves CONFIDENT PERSISTENT for Gitea data descendant path' => ['gitea', '/data/git/repositories/user/repo.git', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: gitea:/data*'],
];

it('resolves the shipped GF-1d self-hosted-app rules to their pinned classification', function (
    string $slug,
    string $mountPath,
    Tier $tier,
    DataNature $dataNature,
    int $confidence,
    string $reason,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe($tier)
        ->and($classification?->data_nature)->toBe($dataNature)
        ->and($classification?->confidence)->toBe($confidence)
        ->and($classification?->reason)->toBe($reason);
})->with($selfhostAppsGroupRuleCases);

// --- GF-1c: self-hosted (Nextcloud, Vaultwarden) ----------------------------
// App slug matches ContainerMountParser::imageSlug() output:
// nextcloud, vaultwarden.

$selfhostGroupRuleCases = [
    'resolves CONFIDENT PERSISTENT for Nextcloud exact data path' => ['nextcloud', '/data', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: nextcloud:/data'],
    'resolves CONFIDENT PERSISTENT for Nextcloud default in-container data directory' => ['nextcloud', '/var/www/html/data', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: nextcloud:/var/www/html/data*'],
    'resolves CONFIDENT PERSISTENT for Nextcloud data descendant path' => ['nextcloud', '/var/www/html/data/files/user', Tier::CONFIDENT, DataNature::PERSISTENT, 95, 'CONFIDENT via curated rule: nextcloud:/var/www/html/data*'],
    'resolves CONFIDENT PERSISTENT for Vaultwarden exact data path' => ['vaultwarden', '/data', Tier::CONFIDENT, DataNature::PERSISTENT, 99, 'CONFIDENT via curated rule: vaultwarden:/data'],
];

it('resolves the shipped GF-1c self-hosted rules to their pinned classification', function (
    string $slug,
    string $mountPath,
    Tier $tier,
    DataNature $dataNature,
    int $confidence,
    string $reason,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedSelfhostRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe($tier)
        ->and($classification?->data_nature)->toBe($dataNature)
        ->and($classification?->confidence)->toBe($confidence)
        ->and($classification?->reason)->toBe($reason);
})->with($selfhostGroupRuleCases);

// --- GF-1f: Immich /data root with thumbs exclude ---------------------------
// App slug matches ContainerMountParser::imageSlug() output: immich.

it('resolves the shipped Immich /data rule to PERSISTENT with the thumbs exclude', function (): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedRuleItem(['mount_path' => '/data'], ['slug' => 'immich']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: immich:/data')
        ->and($classification?->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);
});

it('resolves the shipped Immich /data rule to PERSISTENT with the thumbs exclude (immich-server slug)', function (): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedRuleItem(['mount_path' => '/data'], ['slug' => 'immich-server']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: immich-server:/data')
        ->and($classification?->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails — costly to rebuild on a large library']]);
});

it('resolves the shipped Immich thumbs path to REGENERATABLE (immich-server slug)', function (): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedRuleItem(['mount_path' => '/data/thumbs/2024/01.jpg'], ['slug' => 'immich-server']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::REGENERATABLE)
        ->and($classification?->confidence)->toBe(92);
});

// Fall-throughs carried over from the five deleted files: an app key in the
// curated table never inherits a classification on its own — when the known
// app's mount_path matches none of its rule entries, resolution must return
// null (the engine continues to the next §3.1 step), on the real shipped
// config, not a hand-built slice.

$shippedFallThroughCases = [
    'falls through to null when the database app is known but the path matches no rule' => ['mysql', '/unmapped/path'],
    'falls through to null when the database app is known but the path matches no rule (mariadb)' => ['mariadb', '/unmapped/path'],
    'falls through to null when the database app is known but the path matches no rule (mongo)' => ['mongo', '/unmapped/path'],
    'falls through to null when the database app is known but the path matches no rule (redis)' => ['redis', '/unmapped/path'],
    'falls through to null when the Sonarr app is known but the path matches no rule' => ['sonarr', '/unmapped/path'],
    'falls through to null when the Radarr app is known but the path matches no rule' => ['radarr', '/unmapped/path'],
    'falls through to null when the Prowlarr app is known but the path matches no rule' => ['prowlarr', '/unmapped/path'],
    'falls through to null when the qBittorrent app is known but the path matches no rule' => ['qbittorrent', '/unmapped/path'],
    'falls through to null when the Plex app is known but the path matches no rule' => ['plex', '/tv/library'],
    'falls through to null when the Plex app is known but the path matches no rule (movies)' => ['plex', '/movies'],
    'falls through to null when the Ghost app is known but the path matches no rule' => ['ghost', '/unmapped/path'],
    'falls through to null when the WordPress app is known but the path matches no rule' => ['wordpress', '/unmapped/path'],
    'falls through to null when the n8n app is known but the path matches no rule' => ['n8n', '/unmapped/path'],
    'falls through to null when the Gitea app is known but the path matches no rule' => ['gitea', '/unmapped/path'],
    'falls through to null when the Nextcloud app is known but the path matches no rule' => ['nextcloud', '/unmapped/path'],
    'falls through to null when the Vaultwarden app is known but the path matches no rule' => ['vaultwarden', '/unmapped/path'],
];

it('falls through to null when a shipped-curated app is known but the path matches no rule', function (
    string $slug,
    string $mountPath,
): void {
    $classification = shippedCuratedRuleMatcher()->resolve(
        curatedRuleItem(['mount_path' => $mountPath], ['slug' => $slug]),
    );

    expect($classification)->toBeNull();
})->with($shippedFallThroughCases);

it('carries a matched rule exclude_subpaths on the Classification excludes', function (): void {
    $matcher = new CuratedRuleMatcher([
        'demo' => [
            ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'exclude_subpaths' => [['path' => 'thumbs', 'reason' => 'Generated thumbnails']]],
        ],
    ]);

    $classification = $matcher->resolve(curatedRuleItem(['mount_path' => '/data'], ['slug' => 'demo']));

    expect($classification?->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails']]);
});

it('throws RuntimeException naming the app slug when exclude_subpaths contains a .. path', function (): void {
    $matcher = new CuratedRuleMatcher([
        'demo' => [
            ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'exclude_subpaths' => [['path' => '../etc']]],
        ],
    ]);

    $matcher->resolve(curatedRuleItem(['mount_path' => '/data'], ['slug' => 'demo']));
})->throws(RuntimeException::class, 'demo');

it('throws RuntimeException naming the app slug when exclude_subpaths contains a non-string reason', function (): void {
    $matcher = new CuratedRuleMatcher([
        'demo' => [
            ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'exclude_subpaths' => [['path' => 'thumbs', 'reason' => ['not', 'a', 'string']]]],
        ],
    ]);

    $matcher->resolve(curatedRuleItem(['mount_path' => '/data'], ['slug' => 'demo']));
})->throws(RuntimeException::class, 'demo');

it('carries a valid string exclude_subpaths reason on the Classification excludes', function (): void {
    $matcher = new CuratedRuleMatcher([
        'demo' => [
            ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'exclude_subpaths' => [['path' => 'thumbs', 'reason' => 'Generated thumbnails']]],
        ],
    ]);

    $classification = $matcher->resolve(curatedRuleItem(['mount_path' => '/data'], ['slug' => 'demo']));

    expect($classification?->excludes)->toBe([['path' => 'thumbs', 'reason' => 'Generated thumbnails']]);
});

describe('lazy-loads the application relation', function () {
    uses(RefreshDatabase::class);

    it('returns an identical match whether the application relation is eager-loaded or not', function () {
        $server = Server::factory()->create();
        $application = Application::factory()->create(['slug' => 'jellyfin', 'server_id' => $server->id]);
        $item = StorageItem::factory()->forApplication($application, 'data', '/config')->create(['server_id' => $server->id]);

        $rules = [
            'jellyfin' => [
                ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99],
            ],
        ];
        $matcher = new CuratedRuleMatcher($rules);

        $eagerItem = StorageItem::with('application')->find($item->id);
        $lazyItem = StorageItem::find($item->id);

        $eagerResult = $matcher->resolve($eagerItem);
        $lazyResult = $matcher->resolve($lazyItem);

        expect($eagerResult)->not->toBeNull()
            ->and($lazyResult)->not->toBeNull()
            ->and($lazyResult?->tier)->toBe($eagerResult?->tier)
            ->and($lazyResult?->data_nature)->toBe($eagerResult?->data_nature)
            ->and($lazyResult?->confidence)->toBe($eagerResult?->confidence)
            ->and($lazyResult?->reason)->toBe($eagerResult?->reason);
    });
});
