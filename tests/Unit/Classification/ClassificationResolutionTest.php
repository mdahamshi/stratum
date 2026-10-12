<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Classification\ClassificationResolution;
use App\Services\PathSignatureBuilder;
use Illuminate\Support\Collection;

/*
 * Unit tests for ClassificationResolution — the single source of truth for
 * resolving an item's effective classification (nature + tier) accounting for
 * user corrections. Mirrors classification-model.md §3.1 step 2 behavior.
 *
 * Fixtures are unsaved (factory -> make() / new) with relations set via
 * setRelation(), so no DB / SSH is needed.
 */

function makeItem(
    array $itemAttrs = [],
    array $appAttrs = ['slug' => 'test-app'],
    array $serverAttrs = ['user_id' => 10],
): StorageItem {
    $item = new StorageItem($itemAttrs);
    $item->setRelation('application', new Application($appAttrs));
    $item->setRelation('server', new Server($serverAttrs));

    return $item;
}

function makeClassification(array $attrs = []): Classification
{
    $c = new Classification($attrs);
    if (isset($attrs['id'])) {
        $c->setAttribute('id', $attrs['id']);
    }

    return $c;
}

function makeClassifications(StorageItem $item, array $classifications): void
{
    $item->setRelation('classifications', new Collection($classifications));
}

beforeEach(function (): void {
    $this->item = makeItem(['mount_path' => '/data/test']);
});

test('effectiveNatureFor returns latest classification data_nature when no correction exists', function (): void {
    makeClassifications($this->item, [
        makeClassification(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]),
    ]);

    $resolution = new ClassificationResolution(collect());
    $result = $resolution->effectiveNatureFor($this->item);

    expect($result)->toBe(DataNature::PERSISTENT);
});

test('effectiveNatureFor returns correction data_nature when correction exists', function (): void {
    makeClassifications($this->item, [
        makeClassification(['data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT]),
    ]);

    $signature = PathSignatureBuilder::forItem($this->item);
    $corrections = collect([$signature => DataNature::PERSISTENT]);

    $resolution = new ClassificationResolution($corrections);
    $result = $resolution->effectiveNatureFor($this->item);

    expect($result)->toBe(DataNature::PERSISTENT);
});

test('effectiveTierFor returns latest classification tier when no correction exists', function (): void {
    makeClassifications($this->item, [
        makeClassification(['data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]),
    ]);

    $resolution = new ClassificationResolution(collect());
    $result = $resolution->effectiveTierFor($this->item);

    expect($result)->toBe(Tier::CONFIDENT);
});

test('effectiveTierFor returns EXPLICIT when correction exists', function (): void {
    makeClassifications($this->item, [
        makeClassification(['data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT]),
    ]);

    $signature = PathSignatureBuilder::forItem($this->item);
    $corrections = collect([$signature => DataNature::PERSISTENT]);

    $resolution = new ClassificationResolution($corrections);
    $result = $resolution->effectiveTierFor($this->item);

    expect($result)->toBe(Tier::EXPLICIT);
});

test('latestFor returns latest classification by id when relation loaded', function (): void {
    $first = makeClassification(['id' => 1, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::CONFIDENT]);
    $second = makeClassification(['id' => 2, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]);

    makeClassifications($this->item, [$first, $second]);

    $resolution = new ClassificationResolution(collect());
    $result = $resolution->latestFor($this->item);

    expect($result)->not->toBeNull()
        ->and($result->id)->toBe(2)
        ->and($result->data_nature)->toBe(DataNature::PERSISTENT);
});

test('effectiveNatureFor returns UNRESOLVED when no classification loaded and no correction', function (): void {
    makeClassifications($this->item, []);

    $resolution = new ClassificationResolution(collect());
    $result = $resolution->effectiveNatureFor($this->item);

    expect($result)->toBe(DataNature::UNRESOLVED);
});

test('effectiveTierFor returns UNKNOWN when no classification loaded and no correction', function (): void {
    makeClassifications($this->item, []);

    $resolution = new ClassificationResolution(collect());
    $result = $resolution->effectiveTierFor($this->item);

    expect($result)->toBe(Tier::UNKNOWN);
});

test('correction overrides nature and promotes tier to EXPLICIT matching page behavior byte-for-byte', function (): void {
    makeClassifications($this->item, [
        makeClassification(['data_nature' => DataNature::UNRESOLVED, 'tier' => Tier::UNKNOWN]),
    ]);

    $signature = PathSignatureBuilder::forItem($this->item);
    $corrections = collect([$signature => DataNature::REGENERATABLE]);

    $resolution = new ClassificationResolution($corrections);

    expect($resolution->effectiveNatureFor($this->item))->toBe(DataNature::REGENERATABLE)
        ->and($resolution->effectiveTierFor($this->item))->toBe(Tier::EXPLICIT);
});

test('multiple classifications - latest by id wins when no correction', function (): void {
    makeClassifications($this->item, [
        makeClassification(['id' => 1, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]),
        makeClassification(['id' => 2, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::LIKELY]),
    ]);

    $resolution = new ClassificationResolution(collect());

    expect($resolution->effectiveNatureFor($this->item))->toBe(DataNature::DERIVED)
        ->and($resolution->effectiveTierFor($this->item))->toBe(Tier::LIKELY);
});

test('correction takes precedence over latest classification', function (): void {
    makeClassifications($this->item, [
        makeClassification(['id' => 1, 'data_nature' => DataNature::PERSISTENT, 'tier' => Tier::CONFIDENT]),
        makeClassification(['id' => 2, 'data_nature' => DataNature::DERIVED, 'tier' => Tier::LIKELY]),
    ]);

    $signature = PathSignatureBuilder::forItem($this->item);
    $corrections = collect([$signature => DataNature::REGENERATABLE]);

    $resolution = new ClassificationResolution($corrections);

    expect($resolution->effectiveNatureFor($this->item))->toBe(DataNature::REGENERATABLE)
        ->and($resolution->effectiveTierFor($this->item))->toBe(Tier::EXPLICIT);
});

test('empty classifications collection returns UNRESOLVED/UNKNOWN', function (): void {
    makeClassifications($this->item, []);

    $resolution = new ClassificationResolution(collect());

    expect($resolution->effectiveNatureFor($this->item))->toBe(DataNature::UNRESOLVED)
        ->and($resolution->effectiveTierFor($this->item))->toBe(Tier::UNKNOWN)
        ->and($resolution->latestFor($this->item))->toBeNull();
});
