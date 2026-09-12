<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\StorageItem;
use App\Services\Classification\NotBackablePathMatcher;

/*
 * Resolution step 0 of §3.1 — NOT_BACKABLE host fact.
 *
 * Locks the contract for NotBackablePathMatcher: a StorageItem with
 * is_not_backable = true settles the classification at EXPLICIT tier with
 * data_nature = NOT_BACKABLE and confidence = 100. The matcher reads the
 * persisted host fact only (populated by StorageDiscoveryService's batched
 * stat probe); it never shells out, SSHes, or re-derives it. On false it
 * returns null to fall through to ExplicitMetadataMatcher (step 1).
 *
 * Fixtures are unsaved (new StorageItem with attributes) so no DB is needed.
 */

$matcher = new NotBackablePathMatcher;

/**
 * A StorageItem with the given attributes.
 *
 * @param  array<string, mixed>  $attrs
 */
function notBackableItem(array $attrs): StorageItem
{
    return new StorageItem($attrs);
}

// Socket (docker.sock) — is_not_backable = true → NOT_BACKABLE × EXPLICIT × 100

it('resolves NOT_BACKABLE EXPLICIT for a socket mount root (docker.sock)', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/var/run/docker.sock',
        'host_path' => '/var/run/docker.sock',
        'is_not_backable' => true,
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification?->confidence)->toBe(100)
        ->and($classification?->reason)->toBe('EXPLICIT via host fact: mount root is not a directory (device/socket/pipe/single-file bind mount)');
});

// Single-file bind mount (/etc/localtime) — is_not_backable = true

it('resolves NOT_BACKABLE EXPLICIT for a single-file bind mount (/etc/localtime)', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/etc/localtime',
        'host_path' => '/etc/localtime',
        'is_not_backable' => true,
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification?->confidence)->toBe(100)
        ->and($classification?->reason)->toBe('EXPLICIT via host fact: mount root is not a directory (device/socket/pipe/single-file bind mount)');
});

// FIFO — is_not_backable = true

it('resolves NOT_BACKABLE EXPLICIT for a FIFO mount root', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/some/fifo',
        'host_path' => '/some/fifo',
        'is_not_backable' => true,
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification?->confidence)->toBe(100);
});

// Char device — is_not_backable = true

it('resolves NOT_BACKABLE EXPLICIT for a char device mount root', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/dev/ttyUSB0',
        'host_path' => '/dev/ttyUSB0',
        'is_not_backable' => true,
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification?->confidence)->toBe(100);
});

// Block device — is_not_backable = true

it('resolves NOT_BACKABLE EXPLICIT for a block device mount root', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/dev/sda1',
        'host_path' => '/dev/sda1',
        'is_not_backable' => true,
    ]));

    expect($classification)->not->toBeNull()
        ->and($classification?->tier)->toBe(Tier::EXPLICIT)
        ->and($classification?->data_nature)->toBe(DataNature::NOT_BACKABLE)
        ->and($classification?->confidence)->toBe(100);
});

// Plain directory — is_not_backable = false → falls through (null)

it('falls through to null for a regular directory (is_not_backable = false)', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/data',
        'host_path' => '/var/lib/docker/volumes/data/_data',
        'is_not_backable' => false,
    ]));

    expect($classification)->toBeNull();
});

// is_not_backable explicitly false (not just unset) — same as above

it('falls through to null when is_not_backable is explicitly false', function () use ($matcher): void {
    $classification = $matcher->resolve(notBackableItem([
        'mount_path' => '/data',
        'host_path' => '/var/lib/docker/volumes/data/_data',
        'is_not_backable' => false,
    ]));

    expect($classification)->toBeNull();
});
