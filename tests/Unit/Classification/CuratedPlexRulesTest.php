<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/**
 * Plex curated rules (GF-1b): Plex media server.
 *
 * App slug matches ContainerMountParser::imageSlug() output:
 * linuxserver/plex → `plex` (the dominant deployment; NOT `pms-docker`).
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests.
 */
$rules = [
    'plex' => [
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Plex config and library metadata'],
        ['match' => '/transcode*', 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT, 'confidence' => 98, 'reason' => 'Plex transcode/cache staging'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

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

// /config exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Plex exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/config'], ['slug' => 'plex']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: plex:/config');
});

// /transcode bare match (wildcard covers bare directory) → CONFIDENT DERIVED at 98

it('resolves CONFIDENT DERIVED for Plex bare transcode directory', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/transcode'], ['slug' => 'plex']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->confidence)->toBe(98)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: plex:/transcode*');
});

// /transcode descendant path (e.g. /transcode/sessions) → CONFIDENT DERIVED at 98

it('resolves CONFIDENT DERIVED for Plex transcode descendant path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/transcode/sessions'], ['slug' => 'plex']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::DERIVED)
        ->and($classification?->confidence)->toBe(98)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: plex:/transcode*');
});

// Falls through when app is known but path matches no rule (app key never inherits a classification)
// Do not curate /tv, /movies etc. — user-mapped media paths are not a fixed curated signal in this group.

it('falls through to null when the Plex app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/tv/library'], ['slug' => 'plex']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the Plex app is known but the path matches no rule (movies)', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedPlexRuleItem(['mount_path' => '/movies'], ['slug' => 'plex']),
    );

    expect($classification)->toBeNull();
});
