<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\BackupPolicyDeclarationParser;
use App\Services\StorageDiscovery\ContainerMountParser;

/**
 * Resolution step 1 of §3.1: EXPLICIT metadata signals.
 *
 * Checks two sources, in order:
 *   1a. Docker Compose `backup` label on Application.metadata.labels
 *   1b. `.backup-policy` file content in StorageItem.backup_policy_declaration
 *
 * Both signals are host facts gathered during storage discovery — this matcher
 * reads them like it reads `is_tmpfs`; it never SSHs to re-derive them.
 * See classification-model.md §2.1 for the full mapping tables.
 */
class ExplicitMetadataMatcher
{
    /**
     * Docker label values that map to a concrete data_nature.
     *
     * All cadence values (hourly/daily/weekly) collapse to PERSISTENT.
     * Only 'none' maps to DERIVED. The specific cadence value is preserved
     * in the reason string for potential future per-item scheduling, but is
     * never used functionally by the classifier.
     *
     * @var array<string, DataNature>
     */
    private const LABEL_NATURE_MAP = [
        'none' => DataNature::DERIVED,
        'hourly' => DataNature::PERSISTENT,
        'daily' => DataNature::PERSISTENT,
        'weekly' => DataNature::PERSISTENT,
    ];

    /**
     * Recognized `.backup-policy` file declarations.
     *
     * @var array<string, DataNature>
     */
    private const FILE_DECLARATION_MAP = [
        'persistent' => DataNature::PERSISTENT,
        'cache' => DataNature::DERIVED,
    ];

    /**
     * Attempt to resolve a StorageItem via EXPLICIT metadata signals.
     *
     * Returns a fully-formed (unsaved) Classification when a signal fires,
     * or null when neither source provides a valid declaration — the engine
     * should continue to the next resolution step.
     */
    public function resolve(StorageItem $item): ?Classification
    {
        return $this->resolveFromDockerLabel($item)
            ?? $this->resolveFromBackupPolicyFile($item);
    }

    /**
     * Step 1a: Docker Compose `backup` label.
     *
     * The label lives on Application.metadata.labels.backup, set during
     * StorageDiscoveryService Step 1. The Application relation must be
     * loaded (setRelation in tests, eager-loaded in production).
     *
     * @see ContainerMountParser
     */
    private function resolveFromDockerLabel(StorageItem $item): ?Classification
    {
        $application = $item->application;

        if ($application === null) {
            return null;
        }

        $metadata = $application->metadata ?? [];
        $labelValue = $metadata['labels']['backup'] ?? null;

        if (! is_string($labelValue) || ! array_key_exists($labelValue, self::LABEL_NATURE_MAP)) {
            return null;
        }

        return new Classification([
            'data_nature' => self::LABEL_NATURE_MAP[$labelValue],
            'tier' => Tier::EXPLICIT,
            'confidence' => 100,
            'reason' => "EXPLICIT via docker label: {$labelValue}",
        ]);
    }

    /**
     * Step 1b: `.backup-policy` file at the volume root.
     *
     * The file content is read by StorageDiscoveryService Step 4 into
     * StorageItem.backup_policy_declaration (nullable string — presence is
     * IS NOT NULL, no separate boolean). Only the two recognized values
     * (`persistent` / `cache`) fire the EXPLICIT signal; unrecognized content
     * is stored but treated as no signal so the path falls through to later
     * resolution steps (classification-model.md §2.1).
     *
     * @see BackupPolicyDeclarationParser
     */
    private function resolveFromBackupPolicyFile(StorageItem $item): ?Classification
    {
        $declaration = $item->backup_policy_declaration;

        if (! is_string($declaration)) {
            return null;
        }

        $normalized = strtolower(trim($declaration));

        if (! array_key_exists($normalized, self::FILE_DECLARATION_MAP)) {
            return null;
        }

        return new Classification([
            'data_nature' => self::FILE_DECLARATION_MAP[$normalized],
            'tier' => Tier::EXPLICIT,
            'confidence' => 100,
            'reason' => "EXPLICIT via .backup-policy file: {$declaration}",
        ]);
    }
}
