<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/**
 * Self-hosted apps curated rules (GF-1c): Nextcloud, Vaultwarden.
 *
 * App slug matches ContainerMountParser::imageSlug() output:
 * nextcloud, vaultwarden.
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests.
 */
$rules = [
    'nextcloud' => [
        ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Nextcloud user data (files/) — canonical mounted user-data volume'],
        ['match' => '/var/www/html/data*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 95, 'reason' => 'Nextcloud default in-container data directory when not separately mounted'],
    ],
    'vaultwarden' => [
        ['match' => '/data', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'SQLite database + config backup source — no disposable path in standard image'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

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

// Nextcloud /data exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Nextcloud exact data path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/data'], ['slug' => 'nextcloud']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: nextcloud:/data');
});

// Nextcloud /var/www/html/data pattern match → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for Nextcloud default in-container data directory', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/var/www/html/data'], ['slug' => 'nextcloud']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: nextcloud:/var/www/html/data*');
});

// Nextcloud /var/www/html/data descendant path → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for Nextcloud data descendant path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/var/www/html/data/files/user'], ['slug' => 'nextcloud']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: nextcloud:/var/www/html/data*');
});

// Vaultwarden /data exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Vaultwarden exact data path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/data'], ['slug' => 'vaultwarden']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: vaultwarden:/data');
});

// Falls through when app is known but path matches no rule (app key never inherits a classification)

it('falls through to null when the Nextcloud app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'nextcloud']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the Vaultwarden app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'vaultwarden']),
    );

    expect($classification)->toBeNull();
});
