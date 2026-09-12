<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/**
 * Self-hosted apps curated rules (GF-1d): Ghost, WordPress, n8n, Gitea.
 *
 * App slug matches ContainerMountParser::imageSlug() output:
 * ghost, wordpress, n8n, gitea.
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests.
 */
$rules = [
    'ghost' => [
        ['match' => '/var/lib/ghost/content', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Ghost content volume — themes, posts, images, and sqlite database'],
    ],
    'wordpress' => [
        ['match' => '/var/www/html*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 95, 'reason' => 'WordPress web root — user uploads, themes, and core in mounted volume'],
    ],
    'n8n' => [
        ['match' => '/home/node/.n8n*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 95, 'reason' => 'n8n config, sqlite database, and encrypted credentials'],
    ],
    'gitea' => [
        ['match' => '/data*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 95, 'reason' => 'Gitea data volume — git repositories, config, and database'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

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

// Ghost /var/lib/ghost/content exact match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Ghost exact content path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/var/lib/ghost/content'], ['slug' => 'ghost']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: ghost:/var/lib/ghost/content');
});

// WordPress /var/www/html pattern match → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for WordPress web root bare path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/var/www/html'], ['slug' => 'wordpress']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: wordpress:/var/www/html*');
});

// WordPress /var/www/html descendant path → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for WordPress web root descendant path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/var/www/html/wp-content/uploads'], ['slug' => 'wordpress']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: wordpress:/var/www/html*');
});

// n8n /home/node/.n8n pattern match → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for n8n bare config path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/home/node/.n8n'], ['slug' => 'n8n']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: n8n:/home/node/.n8n*');
});

// n8n /home/node/.n8n descendant path → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for n8n config descendant path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/home/node/.n8n/database.sqlite'], ['slug' => 'n8n']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: n8n:/home/node/.n8n*');
});

// Gitea /data pattern match → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for Gitea bare data path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/data'], ['slug' => 'gitea']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: gitea:/data*');
});

// Gitea /data descendant path → CONFIDENT PERSISTENT at 95

it('resolves CONFIDENT PERSISTENT for Gitea data descendant path', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/data/git/repositories/user/repo.git'], ['slug' => 'gitea']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(95)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: gitea:/data*');
});

// Falls through when app is known but path matches no rule (app key never inherits a classification)

it('falls through to null when the Ghost app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'ghost']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the WordPress app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'wordpress']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the n8n app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'n8n']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the Gitea app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedSelfhostAppsRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'gitea']),
    );

    expect($classification)->toBeNull();
});
