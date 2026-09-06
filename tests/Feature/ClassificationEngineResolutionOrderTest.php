<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\HeuristicPatternMatcher;
use App\Services\ClassificationEngine;
use Illuminate\Support\Collection;

/*
 * Full resolution-order integration test — the last Phase 2 item
 * (docs/build-order.md §2). This suite is deliberately DIFFERENT from
 * ClassificationEngineTest (tests/Unit): that matrix hand-constructs the
 * engine with matcher instances and a slice of the curated rules, proving each
 * step's logic in isolation. This Feature suite instead resolves the engine out
 * of the real application container and proves the actual production dependency
 * chain end-to-end:
 *
 *   - app(ClassificationEngine::class) — all five matchers wired through the
 *     container. CuratedRuleMatcher can only resolve because AppServiceProvider
 *     binds it to config('classification_rules'), the real shipped config file;
 *     its constructor takes a required array, so the container can't default it.
 *   - Real DB rows (Server / Application / StorageItem /
 *     UserClassificationCorrection), persisted and re-read via Eloquent, not
 *     ->make() + ->setRelation() unsaved fixtures.
 *   - Real UserClassificationCorrection queries: the collection passed to
 *     resolve() is the full real table, including a second user's conflicting
 *     correction with the same path_signature — the engine's own
 *     Server.user_id scoping (step 2) must exclude it on real data.
 *
 * §3.1 resolution order under test (classification-model.md):
 *
 *   1. EXPLICIT  — app-declared metadata (docker label / .backup-policy file)
 *   2. EXPLICIT  — this user's own UserClassificationCorrection (path_signature)
 *   3. CONFIDENT — curated rule table (config/classification_rules.php)
 *   4. LIKELY    — generic heuristic pattern (cache/tmp/tmpfs)
 *   5. UNKNOWN   — no signal, always ask
 *
 * The StorageItems are re-read from the DB with their relations eager-loaded
 * (server + application), the shape a production classification run would use —
 * the engine reads Server.user_id through the loaded `server` relation and the
 * app slug through the loaded `application` relation.
 */

/** Build the full classification of an item re-read from the real DB. */
function resolveStoreItem(ClassificationEngine $engine, StorageItem $item, Collection $corrections): Classification
{
    $fresh = StorageItem::with(['server', 'application'])->findOrFail($item->getKey());

    return $engine->resolve($fresh, $corrections);
}

/** @return array{tier: Tier, data_nature: DataNature, confidence: int|null, reason: string|null} */
function classificationSignature(Classification $classification): array
{
    return [
        'tier' => $classification->tier,
        'data_nature' => $classification->data_nature,
        'confidence' => $classification->confidence,
        'reason' => $classification->reason,
    ];
}

beforeEach(function (): void {
    $this->user = User::factory()->create();

    // Real Server, owned by the user — all StorageItems below hang off it.
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);

    // (1) EXPLICIT via docker backup label — a custom app with a real
    // `backup: none` label. /cache would trip the LIKELY heuristic, but the
    // label fires at step 1, proving EXPLICIT-metadata beats heuristic on real
    // data too.
    $this->labelledApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'custom-app',
        'name' => 'Custom App',
        'metadata' => ['labels' => ['backup' => 'none']],
    ]);
    $this->explicitItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->labelledApp->id,
        'name' => 'cache_volume',
        'mount_path' => '/cache',
    ]);

    // (2) EXPLICIT via UserClassificationCorrection — a custom app with no
    // label, a path with no heuristic signal, and a real correction row for the
    // owning user's path_signature.
    $this->correctionApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'mediawiki',
        'name' => 'MediaWiki',
        'metadata' => [],
    ]);
    $this->correctionItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->correctionApp->id,
        'name' => 'wiki_data',
        'mount_path' => '/var/www/data',
    ]);
    UserClassificationCorrection::factory()->create([
        'user_id' => $this->user->id,
        'path_signature' => 'mediawiki:/var/www/data',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    // A second user's correction with the SAME path_signature but a DIFFERENT
    // data_nature. It lives in the real table (and so in the collection passed
    // to resolve()), but step 2 must exclude it — corrections are scoped to the
    // Server's owner, never cross-user.
    $otherUser = User::factory()->create();
    UserClassificationCorrection::factory()->create([
        'user_id' => $otherUser->id,
        'path_signature' => 'mediawiki:/var/www/data',
        'data_nature' => DataNature::REGENERATABLE,
        'original_tier' => Tier::UNKNOWN,
        'source_classification_resolution_id' => null,
    ]);

    // (3) CONFIDENT standalone — Immich rule entries exist ONLY in the real
    // config/classification_rules.php, never in the unit test's hand-built
    // slice, so a hit proves the AppServiceProvider binding fed the matcher the
    // shipped config.
    $this->immichApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'immich',
        'name' => 'Immich',
        'metadata' => [],
    ]);
    $this->curatedItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->immichApp->id,
        'name' => 'library',
        'mount_path' => '/data/library',
    ]);

    // (3 vs 4) Priority-on-real-data — Jellyfin /cache/transcodes matches a real
    // curated rule (/cache*) AND (if reached) the `cache` heuristic segment, and
    // must resolve CONFIDENT, never LIKELY.
    $this->jellyfinApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'jellyfin',
        'name' => 'Jellyfin',
        'metadata' => [],
    ]);
    $this->priorityItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->jellyfinApp->id,
        'name' => 'transcodes',
        'mount_path' => '/cache/transcodes',
    ]);

    // (4) LIKELY via tmpfs — no label, no correction, no curated rule, no
    // heuristic segment: the is_tmpfs fact alone fires step 4.
    $this->tmpfsApp = Application::factory()->create([
        'server_id' => $this->server->id,
        'slug' => 'custom-services',
        'name' => 'Custom Services',
        'metadata' => [],
    ]);
    $this->tmpfsItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->tmpfsApp->id,
        'name' => 'shared_mem',
        'mount_path' => '/data',
        'host_path' => null,
        'is_tmpfs' => true,
    ]);

    // (5) UNKNOWN — no app, no pattern signal, not tmpfs, no correction.
    $this->unknownItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => null,
        'name' => 'misc_data',
        'mount_path' => '/data/foo',
        'host_path' => '/var/lib/docker/misc',
    ]);

    // The engine is resolved from the REAL container: CuratedRuleMatcher's
    // required array constructor is only satisfiable by the AppServiceProvider
    // binding to config('classification_rules'). The corrections Collection is a
    // real query of the whole table (both users' rows).
    $this->engine = app(ClassificationEngine::class);
    $this->userCorrections = UserClassificationCorrection::all();
});

it('resolves EXPLICIT DERIVED from a real docker backup label on a real Application', function (): void {
    $classification = resolveStoreItem($this->engine, $this->explicitItem, $this->userCorrections);

    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via docker label: none');
});

it('resolves EXPLICIT PERSISTENT from a real UserClassificationCorrection row, ignoring a second user\'s identical signature', function (): void {
    $classification = resolveStoreItem($this->engine, $this->correctionItem, $this->userCorrections);

    // 'persistent' (the owning user's correction) proves the match came from the
    // owning user's row — the other user's REGENERATABLE correction for the same
    // path_signature sat in the same real collection and was excluded.
    expect($classification->tier)->toBe(Tier::EXPLICIT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(100)
        ->and($classification->reason)->toBe('EXPLICIT via personal correction: persistent, originally unknown');
});

it('resolves CONFIDENT from a real config/classification_rules.php entry absent from the unit-test slice', function (): void {
    $classification = resolveStoreItem($this->engine, $this->curatedItem, $this->userCorrections);

    // immich is only curated in the shipped config file, not in
    // ClassificationEngineTest's hand-built rules slice — a hit here is
    // behavioral proof the container-bound CuratedRuleMatcher read the real
    // config via config('classification_rules').
    expect($classification->tier)->toBe(Tier::CONFIDENT)
        ->and($classification->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification->confidence)->toBe(99)
        ->and($classification->reason)->toBe('CONFIDENT via curated rule: immich:/data/library*');
});

it('resolves CONFIDENT, not LIKELY, when a real item matches both the curated rule and the heuristic pattern', function (): void {
    $item = StorageItem::with(['server', 'application'])->findOrFail($this->priorityItem->getKey());

    // Premise, proven on the real item through a real matcher: if step 4 were
    // reached, the `cache` segment would fire LIKELY.
    $heuristic = app(HeuristicPatternMatcher::class)->resolve($item);
    expect($heuristic->tier)->toBe(Tier::LIKELY)
        ->and($heuristic->data_nature)->toBe(DataNature::DERIVED);

    // Yet the fully-wired engine's §3.1 order (step 3 before step 4) must win.
    $classification = $this->engine->resolve($item, $this->userCorrections);

    expect($classification->tier)->toBe(Tier::CONFIDENT)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(98)
        ->and($classification->reason)->toBe('CONFIDENT via curated rule: jellyfin:/cache*');
});

it('resolves LIKELY DERIVED from a real tmpfs mount with no other signal', function (): void {
    $classification = resolveStoreItem($this->engine, $this->tmpfsItem, $this->userCorrections);

    expect($classification->tier)->toBe(Tier::LIKELY)
        ->and($classification->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification->confidence)->toBe(65)
        ->and($classification->reason)->toBe('LIKELY via tmpfs mount type');
});

it('resolves UNKNOWN + UNRESOLVED when no real signal fires', function (): void {
    $classification = resolveStoreItem($this->engine, $this->unknownItem, $this->userCorrections);

    expect($classification->tier)->toBe(Tier::UNKNOWN)
        ->and($classification->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($classification->confidence)->toBe(0)
        ->and($classification->reason)->toBe('UNKNOWN: no signal matched');
});

it('is deterministic — resolving the same real StorageItem twice yields the identical classification', function (): void {
    $items = [
        $this->explicitItem,
        $this->correctionItem,
        $this->curatedItem,
        $this->priorityItem,
        $this->tmpfsItem,
        $this->unknownItem,
    ];

    foreach ($items as $item) {
        $first = resolveStoreItem($this->engine, $item, $this->userCorrections);
        $second = resolveStoreItem($this->engine, $item, $this->userCorrections);

        expect(classificationSignature($second))->toBe(classificationSignature($first));
    }
});
