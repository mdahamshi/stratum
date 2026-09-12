<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\StorageItem;
use App\Services\Classification\CuratedRuleMatcher;

/**
 * Database group curated rules (GF-1a): MySQL, MariaDB, MongoDB, Redis.
 *
 * Each app slug matches ContainerMountParser::imageSlug() output:
 * mysql, mariadb, mongo, redis.
 *
 * Fixtures are unsaved (new StorageItem/Application with setRelation) so no DB
 * is needed — consistent with the other Classification unit tests.
 */
$rules = [
    'mysql' => [
        ['match' => '/var/lib/mysql', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Primary database data directory'],
    ],
    'mariadb' => [
        ['match' => '/var/lib/mysql', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Primary database data directory'],
    ],
    'mongo' => [
        ['match' => '/data/db', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Primary database data directory'],
        ['match' => '/data/configdb', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'Config server / sharding metadata directory'],
    ],
    'redis' => [
        ['match' => '/data*', 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT, 'confidence' => 99, 'reason' => 'AOF/RDB persistence directory'],
    ],
];

$matcher = new CuratedRuleMatcher($rules);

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

// MySQL exact datadir match → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for MySQL exact datadir', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/var/lib/mysql'], ['slug' => 'mysql']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: mysql:/var/lib/mysql');
});

// MariaDB exact datadir match (same convention) → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for MariaDB exact datadir', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/var/lib/mysql'], ['slug' => 'mariadb']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: mariadb:/var/lib/mysql');
});

// MongoDB primary data dir → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for MongoDB primary data directory', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/data/db'], ['slug' => 'mongo']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: mongo:/data/db');
});

// MongoDB config server / sharding metadata dir → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for MongoDB configdb directory', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/data/configdb'], ['slug' => 'mongo']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: mongo:/data/configdb');
});

// Redis wildcard match: bare /data → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Redis bare persistence directory', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/data'], ['slug' => 'redis']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: redis:/data*');
});

// Redis wildcard match: descendant path under /data (e.g. appendonlydir) → CONFIDENT PERSISTENT at 99

it('resolves CONFIDENT PERSISTENT for Redis descendant path under /data', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/data/appendonlydir'], ['slug' => 'redis']),
    );

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::CONFIDENT)
        ->and($classification?->data_nature)->toBe(DataNature::PERSISTENT)
        ->and($classification?->confidence)->toBe(99)
        ->and($classification?->reason)->toBe('CONFIDENT via curated rule: redis:/data*');
});

// Falls through when app is known but path matches no rule (app key never inherits a classification)

it('falls through to null when the database app is known but the path matches no rule', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'mysql']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the database app is known but the path matches no rule (mariadb)', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'mariadb']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the database app is known but the path matches no rule (mongo)', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'mongo']),
    );

    expect($classification)->toBeNull();
});

it('falls through to null when the database app is known but the path matches no rule (redis)', function () use ($matcher): void {
    $classification = $matcher->resolve(
        curatedDbRuleItem(['mount_path' => '/unmapped/path'], ['slug' => 'redis']),
    );

    expect($classification)->toBeNull();
});
