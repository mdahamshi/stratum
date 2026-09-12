<?php

namespace App\Services\Classification;

use App\Models\UserClassificationCorrection;
use Illuminate\Support\Str;

/**
 * Generate a curated-rule PHP array snippet from a UserClassificationCorrection.
 *
 * The curated rule table lives in config/classification_rules.php and is
 * version-controlled, in-repo, manually reviewed (classification-model.md §6).
 * This service NEVER writes to that file at runtime — the emitted snippet is
 * code TEXT for an operator to review, copy, and paste into their own commit.
 * The manual review gate is the whole point (AGENTS.md rule 8: no external
 * repo / auto-merge pipeline, never auto-write config).
 */
class CuratedRuleSnippetGenerator
{
    /**
     * Generate a PHP snippet for the curated rule table from a correction.
     *
     * Returns null when the correction cannot be promoted (no resolvable
     * application slug via the source classification chain).
     *
     * @return string|null PHP array entry snippet with trailing newline, or null
     */
    public function generate(UserClassificationCorrection $correction): ?string
    {
        $applicationSlug = $this->resolveApplicationSlug($correction);

        if ($applicationSlug === null) {
            return null;
        }

        $pathSignature = $correction->path_signature;
        $mountPath = Str::after($pathSignature, ':');

        if ($mountPath === '') {
            $mountPath = $pathSignature;
        }

        $escapedPath = $this->escapeForPhpSingleQuotedString($mountPath);
        $dataNature = $correction->data_nature;
        $originalTierLabel = $correction->original_tier->label();
        $reason = "Promoted from user resolution ({$originalTierLabel}) for {$mountPath}";

        $snippet = <<<PHP
    '{$applicationSlug}' => [
        [
            'match' => '{$escapedPath}',
            'data_nature' => DataNature::{$dataNature->name},
            'tier' => Tier::CONFIDENT,
            'confidence' => 98,
            'reason' => '{$reason}',
        ],
    ],

PHP;

        return $snippet;
    }

    /**
     * Resolve the application slug from the correction's chain.
     *
     * Chain: correction -> sourceClassificationResolution -> storageItem -> application -> slug
     * Returns null if any hop is missing or not loaded.
     */
    private function resolveApplicationSlug(UserClassificationCorrection $correction): ?string
    {
        // Check if sourceClassificationResolution relation is loaded
        if (! $correction->relationLoaded('sourceClassificationResolution')) {
            return null;
        }

        $sourceResolution = $correction->sourceClassificationResolution;

        if ($sourceResolution === null) {
            return null;
        }

        // Check if storageItem relation is loaded
        if (! $sourceResolution->relationLoaded('storageItem')) {
            return null;
        }

        $storageItem = $sourceResolution->storageItem;

        if ($storageItem === null) {
            return null;
        }

        // Check if application relation is loaded
        if (! $storageItem->relationLoaded('application')) {
            return null;
        }

        $application = $storageItem->application;

        if ($application === null) {
            return null;
        }

        return strtolower($application->slug);
    }

    /**
     * Escape a string for use in a PHP single-quoted string literal.
     *
     * Only ' and \ need escaping in single-quoted PHP strings.
     * Order matters: replace backslashes first, then quotes, to avoid
     * double-escaping the backslash inserted for the quote.
     */
    private function escapeForPhpSingleQuotedString(string $value): string
    {
        return str_replace(
            ['\\', "'"],
            ['\\\\', "\\'"],
            $value
        );
    }
}
