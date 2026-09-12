<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/**
 * *arr stack + qBittorrent curated rules (GF-1e): Sonarr, Radarr, Prowlarr, qBittorrent.
 *
 * App slug matches ContainerMountParser::imageSlug() output:
 * sonarr, radarr, prowlarr, qbittorrent.
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests.
 */
$rules = [
    'sonarr' => [
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Sonarr app config + sqlite DB'],
    ],
    'radarr' => [
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Radarr app config + sqlite DB'],
    ],
    'prowlarr' => [
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Prowlarr indexer config + DB'],
    ],
    'qbittorrent' => [
        ['match' => '/config', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'qBittorrent settings + resume data (BT_backup, torrent state) — not cheaply rebuilt'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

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

// Sonarr /config exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Sonarr exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/config'], ['slug' => 'sonarr']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: sonarr:/config');
});

// Radarr /config exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Radarr exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/config'], ['slug' => 'radarr']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: radarr:/config');
});

// Prowlarr /config exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Prowlarr exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/config'], ['slug' => 'prowlarr']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: prowlarr:/config');
});

// qBittorrent /config exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for qBittorrent exact config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/config'], ['slug' => 'qbittorrent']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: qbittorrent:/config');
});

// Falls through when app is known but path matches no rule (app key never inherits a classification)

it('falls through to null when the Sonarr app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'sonarr']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the Radarr app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'radarr']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the Prowlarr app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'prowlarr']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the qBittorrent app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedMediaStackRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'qbittorrent']),
    );

    expect($classification)->toBeNull();
});
