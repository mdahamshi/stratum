<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\Classification;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\CuratedRuleSnippetGenerator;

$generator = new CuratedRuleSnippetGenerator;

function makeCorrectionWithFullChain(
    string $appSlug,
    string $mountPath,
    DataNature $dataNature,
    Tier $originalTier,
    ?int $classificationId = 1,
): UserClassificationCorrection {
    $application = new Application(['slug' => $appSlug, 'name' => ucfirst($appSlug)]);
    $item = new StorageItem(['mount_path' => $mountPath]);
    $item->setRelation('application', $application);
    $classification = new Classification(['id' => $classificationId]);
    $classification->setRelation('storageItem', $item);
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => strtolower($appSlug).':'.$mountPath,
        'data_nature' => $dataNature,
        'original_tier' => $originalTier,
        'source_classification_resolution_id' => $classificationId,
    ]);
    $correction->setRelation('sourceClassificationResolution', $classification);

    return $correction;
}

function makeCorrectionWithoutSourceResolution(
    DataNature $dataNature,
    Tier $originalTier,
): UserClassificationCorrection {
    return new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => $dataNature,
        'original_tier' => $originalTier,
        'source_classification_resolution_id' => null,
    ]);
}

function makeCorrectionWithMissingApplication(
    string $mountPath,
    DataNature $dataNature,
    Tier $originalTier,
    ?int $classificationId = 1,
): UserClassificationCorrection {
    $item = new StorageItem(['mount_path' => $mountPath]);
    // No application relation set
    $classification = new Classification(['id' => $classificationId]);
    $classification->setRelation('storageItem', $item);
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => $mountPath,
        'data_nature' => $dataNature,
        'original_tier' => $originalTier,
        'source_classification_resolution_id' => $classificationId,
    ]);
    $correction->setRelation('sourceClassificationResolution', $classification);

    return $correction;
}

function makeCorrectionWithMissingStorageItem(
    DataNature $dataNature,
    Tier $originalTier,
    ?int $classificationId = 1,
): UserClassificationCorrection {
    $classification = new Classification(['id' => $classificationId]);
    // No storageItem relation set
    $classification->setRelation('storageItem', null);
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => $dataNature,
        'original_tier' => $originalTier,
        'source_classification_resolution_id' => $classificationId,
    ]);
    $correction->setRelation('sourceClassificationResolution', $classification);

    return $correction;
}

function makeCorrectionWithMissingSourceResolutionRelation(
    DataNature $dataNature,
    Tier $originalTier,
    ?int $classificationId = 1,
): UserClassificationCorrection {
    // Classification exists but correction doesn't have the relation loaded
    $correction = new UserClassificationCorrection([
        'user_id' => 10,
        'path_signature' => 'jellyfin:/cache/transcodes',
        'data_nature' => $dataNature,
        'original_tier' => $originalTier,
        'source_classification_resolution_id' => $classificationId,
    ]);

    // Note: sourceClassificationResolution relation NOT set
    return $correction;
}

test('correction with resolvable chain generates valid snippet with all required fields', function () use ($generator): void {
    $correction = makeCorrectionWithFullChain('jellyfin', '/cache/transcodes', DataNature::DERIVED, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->not->toBeNull()
        ->and($snippet)->toContain("'jellyfin' => [")
        ->and($snippet)->toContain("'match' => '/cache/transcodes'")
        ->and($snippet)->toContain('DataNature::DERIVED')
        ->and($snippet)->toContain('Tier::CONFIDENT')
        ->and($snippet)->toContain("'confidence' => 98")
        ->and($snippet)->toContain("'reason' => 'Promoted from user resolution (Unknown) for /cache/transcodes'")
        ->and($snippet)->toEndWith("\n");
});

test('correction with null source_classification_resolution_id returns null', function () use ($generator): void {
    $correction = makeCorrectionWithoutSourceResolution(DataNature::DERIVED, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->toBeNull();
});

test('correction with missing sourceClassificationResolution relation returns null', function () use ($generator): void {
    $correction = makeCorrectionWithMissingSourceResolutionRelation(DataNature::DERIVED, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->toBeNull();
});

test('path containing single quote is escaped correctly', function () use ($generator): void {
    $correction = makeCorrectionWithFullChain('customapp', "/app/foo'bar", DataNature::PERSISTENT, Tier::CONFIDENT);

    $snippet = $generator->generate($correction);

    expect($snippet)->not->toBeNull()
        ->and($snippet)->toContain("'match' => '/app/foo\\'bar'");
});

test('path containing backslash is escaped correctly', function () use ($generator): void {
    $correction = makeCorrectionWithFullChain('customapp', '/app/foo\\bar', DataNature::REGENERATABLE, Tier::LIKELY);

    $snippet = $generator->generate($correction);

    expect($snippet)->not->toBeNull()
        ->and($snippet)->toContain("'match' => '/app/foo\\\\bar'");
});

test('path containing both single quote and backslash is escaped correctly', function () use ($generator): void {
    $correction = makeCorrectionWithFullChain('customapp', "/app/foo'\\bar", DataNature::PERSISTENT, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->not->toBeNull()
        ->and($snippet)->toContain("'match' => '/app/foo\\'\\\\bar'");
});

test('bare mount_path signature (no application) returns null', function () use ($generator): void {
    $correction = makeCorrectionWithMissingApplication('/var/lib/postgresql/data', DataNature::PERSISTENT, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->toBeNull();
});

test('correction with missing storageItem relation returns null', function () use ($generator): void {
    $correction = makeCorrectionWithMissingStorageItem(DataNature::DERIVED, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->toBeNull();
});

test('slug is lowercased in output', function () use ($generator): void {
    $correction = makeCorrectionWithFullChain('JellyFin', '/cache', DataNature::DERIVED, Tier::UNKNOWN);

    $snippet = $generator->generate($correction);

    expect($snippet)->not->toBeNull()
        ->and($snippet)->toContain("'jellyfin' => [");
});
