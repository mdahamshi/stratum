<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\StorageItem;
use App\Services\Classification\UnknownFallbackMatcher;

/*
 * Resolution step 5 of §3.1 — UNKNOWN, the terminal fallback
 * (classification-model.md §2.4).
 *
 * Locks the contract for UnknownFallbackMatcher. Unlike steps 1–4 it is the
 * LAST step in the resolution order: there is no step 6 behind it, so its
 * resolve() never returns null — the engine calls it only after the other four
 * matchers have all returned null, and it unconditionally resolves to tier
 * UNKNOWN + data_nature UNRESOLVED.
 *
 * Confidence is fixed at 0 and is deliberately non-functional: §2.4's UNKNOWN
 * confidence meaning is "how close it came to tripping a heuristic", and a
 * path that tripped none has no closeness to measure. It is display-only and
 * never gates behavior (AGENTS.md rule 5) — UNKNOWN always asks regardless.
 * Reason is "UNKNOWN: no signal matched": the established "TIER via SOURCE:
 * raw signal" shape drops the "via SOURCE" fragment because there is no
 * source — nothing fired, which is the whole point of this step.
 *
 * The matcher is read-only. It writes no resolution log and creates no
 * UserClassificationCorrection (classification-model.md §5 is a separate,
 * not-yet-built flow; build-order.md §2).
 *
 * It needs no Application, no Server, no DB, and no SSH — the StorageItem it
 * receives is an arbitrary no-signal item and every input resolves alike.
 */

$matcher = new UnknownFallbackMatcher;

it('resolves UNKNOWN + UNRESOLVED for a path with no signal', function () use ($matcher): void {
    $classification = $matcher->resolve(new StorageItem(['mount_path' => '/data/foo']));

    expect($classification->tier)->toBe(Tier::UNKNOWN)
        ->and($classification->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($classification->reason)->toBe('UNKNOWN: no signal matched');
});

it('never returns null — it is the terminal step', function () use ($matcher): void {
    $classification = $matcher->resolve(new StorageItem(['mount_path' => '/data/foo']));

    expect($classification)->not->toBeNull();
});

it('returns a fixed zero confidence, documented as non-functional', function () use ($matcher): void {
    $classification = $matcher->resolve(new StorageItem(['mount_path' => '/data/foo']));

    expect($classification->confidence)->toBe(0);
});

it('resolves identically for any item that reaches it — it does not re-examine signals', function () use ($matcher): void {
    // The engine guarantees only no-signal items reach this matcher (steps
    // 1–4 catch everything with a signal), but the matcher itself must not
    // second-guess: terminal means terminal, whatever item it is handed.
    $plain = $matcher->resolve(new StorageItem(['mount_path' => '/data/foo']));
    $cacheShaped = $matcher->resolve(new StorageItem(['mount_path' => '/app/cache']));

    expect($plain->tier)->toBe(Tier::UNKNOWN)
        ->and($cacheShaped->tier)->toBe(Tier::UNKNOWN)
        ->and($plain->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($cacheShaped->data_nature)->toBe(DataNature::UNRESOLVED)
        ->and($plain->confidence)->toBe($cacheShaped->confidence)
        ->and($plain->reason)->toBe($cacheShaped->reason);
});
