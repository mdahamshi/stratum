<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\UserClassificationCorrectionLookupMatcher;
use Illuminate\Support\Collection;

/*
 * Resolution step 2 of §3.1 — EXPLICIT via this user's personal correction.
 *
 * Locks the contract for UserClassificationCorrectionLookupMatcher: the
 * current user's own correction matching the item's path_signature settles
 * the classification at EXPLICIT tier with 100% confidence. Scoped to the
 * owning user only — never cross-user. path_signature is normalized as
 * `slug:relative_path` so the same correction applies across hosts.
 *
 * Fixtures are unsaved (factory -> make() / new) with relations set via
 * setRelation(), so no DB / SSH is needed — consistent with the other
 * Classification unit tests.
 */

$matcher = new UserClassificationCorrectionLookupMatcher;

/**
 * A StorageItem on a Server owned by the given user, with an app slug.
 *
 * @param  array<string, mixed>  $itemAttrs
 * @param  array<string, mixed>  $appAttrs
 * @param  array<string, mixed>  $serverAttrs
 */
function correctionLookupItem(
    array $itemAttrs = [],
    array $appAttrs = ['slug' => 'jellyfin'],
    array $serverAttrs = ['user_id' => 10],
): StorageItem {
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));
    $item->setRelation('server', new Server($serverAttrs));

    return $item;
}

/**
 * @param  list<UserClassificationCorrection>  $corrections
 * @return Collection<int, UserClassificationCorrection>
 */
function matcherCorrections(array $corrections): Collection
{
    return new Collection($corrections);
}

// An exact path_signature match returns EXPLICIT with the correction's data_nature.

it('resolves EXPLICIT with the correction data_nature on an exact path_signature match', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::UNKNOWN,
    ]);

    $classification = $matcher->resolve(
        correctionLookupItem(['mount_path' => '/cache/transcodes']),
        matcherCorrections([$correction]),
        10,
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->confidence)->toBe(100);
});

// A path_signature with no matching correction falls through: null, no throw.

it('returns null and does not resolve when no correction matches the path_signature', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::UNKNOWN,
    ]);

    $classification = $matcher->resolve(
        correctionLookupItem(['mount_path' => '/other/path']),
        matcherCorrections([$correction]),
        10,
    );

    expect($classification)->toBeNull();
});

// A different user's matching correction must NOT be returned.

it('excludes a different user matching correction, never matching across users', function () use ($matcher): void {
    $otherUsersCorrection = new UserClassificationCorrection([
        'user_id' => 99,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
    ]);

    $classification = $matcher->resolve(
        correctionLookupItem(['mount_path' => '/cache/transcodes']),
        matcherCorrections([
            $otherUsersCorrection,
            new UserClassificationCorrection([
                'user_id' => 10,
                'path_signature' => 'jellyfin:/other',
                'data_nature' => DataNature::DERIVED,
                'original_tier' => Tier::UNKNOWN,
            ]),
        ]),
        10,
    );

    expect($classification)->toBeNull();
});

// A correction for a user other than the server owner must not match, even with an
// identical path_signature (mirrors the engine's current-user scoping via server.user_id).

it('does not match when the server owner differs from the correction user', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 11,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::UNKNOWN,
    ]);

    $classification = $matcher->resolve(
        correctionLookupItem(['mount_path' => '/cache/transcodes']),
        matcherCorrections([$correction]),
        10,
    );

    expect($classification)->toBeNull();
});

// Cross-host matching: same app_slug + relative path → same signature → same correction.

it('matches the same correction across different hosts via the normalized path_signature', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/media/cache',
        'data_nature' => DataNature::DERIVED,
        'original_tier' => Tier::UNKNOWN,
    ]);

    // Host A — app slug jellyfin, relative mount /media/cache.
    $hostA = correctionLookupItem(['mount_path' => '/media/cache'], ['slug' => 'jellyfin'], ['user_id' => 10]);
    $hostA->setRelation('server', new Server(['user_id' => 10, 'hostname' => 'host-a']));

    // Host B — a different server (different absolute host path), same slug & relative path.
    $hostB = correctionLookupItem(['mount_path' => '/media/cache'], ['slug' => 'jellyfin'], ['user_id' => 10]);
    $hostB->setRelation('server', new Server(['user_id' => 10, 'hostname' => 'host-b']));

    $a = $matcher->resolve($hostA, matcherCorrections([$correction]), 10);
    $b = $matcher->resolve($hostB, matcherCorrections([$correction]), 10);

    expect($a?->tier)->toBe(Tier::EXPLICIT)
        ->and($b?->tier)->toBe(Tier::EXPLICIT);
});

// A path with no application detected uses the bare mount_path as its signature.

it('uses the bare mount_path as the signature when no app slug is detected', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => '/data/foo',
        'data_nature' => DataNature::PERSISTENT,
        'original_tier' => Tier::UNKNOWN,
    ]);

    // No Application (application_id null) — the signature falls back to the
    // bare mount_path rather than a `slug:path` prefix.
    $item = new StorageItem(['mount_path' => '/data/foo']);
    $item->setRelation('server', new Server(['user_id' => 10]));

    $classification = $matcher->resolve(
        $item,
        matcherCorrections([$correction]),
        10,
    );

    expect($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT);
});

// Reason string: tier + source + raw signal, following the established convention.

it('renders the reason string in the established format, embedding the raw signal', function () use ($matcher): void {
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => DataNature::REGENERATABLE,
        'original_tier' => Tier::UNKNOWN,
    ]);

    $classification = $matcher->resolve(
        correctionLookupItem(['mount_path' => '/cache/transcodes']),
        matcherCorrections([$correction]),
        10,
    );

    expect($classification?->reason)
        ->toBe('EXPLICIT via personal correction: regeneratable, originally unknown');
});
