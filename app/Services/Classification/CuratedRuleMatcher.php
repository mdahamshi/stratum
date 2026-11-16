<?php

namespace App\Services\Classification;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ContainerMountParser;
use RuntimeException;

/**
 * Resolution step 3 of §3.1: CONFIDENT via the curated rule table
 * (config/classification_rules.php).
 *
 * Matches a StorageItem's detected application slug (from
 * ContainerMountParser::imageSlug(), stored on Application.slug at discovery)
 * against the curated table, then tests the item's mount_path against that
 * app's rule matchers. A match returns a Classification at CONFIDENT tier with
 * the rule's data_nature — never inferred by this matcher, and never derived
 * from path-shape heuristics (classification-model.md §2.2).
 *
 * data_nature comes directly from the matched rule's config entry. If a rule
 * entry is malformed (missing/invalid data_nature), that's a config error and
 * is surfaced loudly rather than silently defaulted (classification-model.md
 * §2.2 "never infer it").
 *
 * This matcher never touches UserClassificationCorrection (step 2) or the
 * docker label / .backup-policy file (step 1) — those are resolved before this
 * step runs. It is read-only: it never writes to the curated table.
 *
 * @see ContainerMountParser::imageSlug()
 */
class CuratedRuleMatcher
{
    /**
     * The curated ~25-app rule table, keyed by application slug
     * (config/classification_rules.php). Injected so the matcher stays a pure
     * lookup on its input (DB-less testable unit) and production binds it to
     * the version-controlled config.
     *
     * @param  array<string, list<array<string, mixed>>>  $rules
     */
    public function __construct(
        protected array $rules,
    ) {}

    /**
     * Validation bounds for a CONFIDENT confidence value. Confidence is a
     * display-only detail within the tier; these bounds only catch config
     * authoring errors (e.g. a value that would be reserved for EXPLICIT=100).
     */
    private const CONFIDENT_CONFIDENCE_MIN = 85;

    private const CONFIDENT_CONFIDENCE_MAX = 99;

    /**
     * Attempt to resolve a StorageItem via the curated rule table.
     *
     * Returns a fully-formed (unsaved) Classification when a rule fires, or
     * null when no rule matches — the engine continues to the next §3.1 step.
     */
    public function resolve(StorageItem $item): ?Classification
    {
        $slug = $this->applicationSlug($item);

        if ($slug === null) {
            return null;
        }

        $rules = $this->rules[$slug] ?? null;

        if (! is_array($rules)) {
            return null;
        }

        foreach ($rules as $rule) {
            if (! $this->matches($rule, $item->mount_path)) {
                continue;
            }

            return $this->classificationFromRule($slug, $rule);
        }

        return null;
    }

    /**
     * The application slug detected at discovery (ContainerMountParser::
     * imageSlug()), stored on Application.slug. Reused here rather than
     * recomputed, so app identification has a single source of truth.
     */
    private function applicationSlug(StorageItem $item): ?string
    {
        // Lazily load the relation when the caller did not eager-load it: a
        // missed eager-load is a performance smell, not a correctness
        // emergency, so we repair it here instead of silently matching nothing
        // (or throwing and turning it into a classification outage).
        if (! $item->relationLoaded('application')) {
            $item->loadMissing('application');
        }

        $application = $item->getRelation('application');

        if ($application === null) {
            return null;
        }

        $slug = $application->slug;

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * Test a rule's `match` expression against a mount_path.
     *
     * A literal (wildcard-free) match fires on exact equality. A match
     * containing `*` is treated as a glob ("any characters") and fires when
     * the mount_path matches it — e.g. `/cache*` matches `/cache/transcodes`,
     * `/data/thumbs*` matches `/data/thumbs/2000`.
     *
     * @param  array<string, mixed>  $rule
     */
    private function matches(array $rule, string $mountPath): bool
    {
        $match = $rule['match'] ?? null;

        if (! is_string($match) || $match === '') {
            throw new RuntimeException(
                'Curated rule config error: rule missing a non-empty string `match`'
            );
        }

        if (str_contains($match, '*')) {
            return preg_match('/^'.self::globToRegex($match).'$/', $mountPath) === 1;
        }

        return $mountPath === $match;
    }

    /**
     * Convert a glob path (only `*` as wildcard) into a PCRE pattern.
     *
     * Everything except `*` is escaped; `*` becomes `.*` (any characters,
     * including `/`), so `/data/thumbs*` matches both `/data/thumbs` and any
     * descendant mount like `/data/thumbs/2024/01.jpg`.
     */
    private static function globToRegex(string $glob): string
    {
        $quoted = preg_quote($glob, '/');

        return str_replace('\*', '.*', $quoted);
    }

    /**
     * Build a Classification from a matched rule.
     *
     * data_nature is taken directly from the rule's config entry — this
     * matcher never infers or derives it. A missing/invalid data_nature, a
     * non-CONFIDENT tier, or an out-of-range confidence is a config error
     * surfaced loudly, never silently defaulted.
     *
     * @param  array<string, mixed>  $rule
     */
    private function classificationFromRule(string $slug, array $rule): Classification
    {
        $dataNature = $rule['data_nature'] ?? null;

        if (! $dataNature instanceof DataNature) {
            throw new RuntimeException(
                "Curated rule config error: '{$slug}' rule (match "
                .var_export($rule['match'] ?? null, true)
                .') has a missing or invalid `data_nature` — this matcher never infers it.'
            );
        }

        $tier = $rule['tier'] ?? null;

        if (! $tier instanceof Tier || $tier !== Tier::CONFIDENT) {
            throw new RuntimeException(
                "Curated rule config error: '{$slug}' rule (match "
                .var_export($rule['match'] ?? null, true)
                .') must declare tier CONFIDENT — it is the curated CONFIDENT table.'
            );
        }

        $confidence = $rule['confidence'] ?? null;

        if (! is_int($confidence)
            || $confidence < self::CONFIDENT_CONFIDENCE_MIN
            || $confidence > self::CONFIDENT_CONFIDENCE_MAX) {
            throw new RuntimeException(
                "Curated rule config error: '{$slug}' rule (match "
                .var_export($rule['match'] ?? null, true)
                .") has an invalid `confidence` ({$confidence}) — must be an integer "
                .'between '.self::CONFIDENT_CONFIDENCE_MIN.' and '
                .self::CONFIDENT_CONFIDENCE_MAX.', the CONFIDENT specificity bands.'
            );
        }

        $match = $rule['match'];

        $excludeSubpaths = $rule['exclude_subpaths'] ?? null;

        $excludes = null;

        if ($excludeSubpaths !== null) {
            if (! is_array($excludeSubpaths)) {
                throw new RuntimeException(
                    "Curated rule config error: '{$slug}' rule (match "
                    .var_export($match, true)
                    .') has an invalid `exclude_subpaths` — must be a list of arrays.'
                );
            }

            $excludes = [];

            foreach ($excludeSubpaths as $entry) {
                if (! is_array($entry)) {
                    throw new RuntimeException(
                        "Curated rule config error: '{$slug}' rule (match "
                        .var_export($match, true)
                        .') has an invalid `exclude_subpaths` entry — must be an array.'
                    );
                }

                $path = $entry['path'] ?? null;

                if (! is_string($path)) {
                    throw new RuntimeException(
                        "Curated rule config error: '{$slug}' rule (match "
                        .var_export($match, true)
                        .') has an `exclude_subpaths` entry with a missing or non-string `path`.'
                    );
                }

                $normalizedPath = ltrim(trim($path), '/');

                if ($normalizedPath === '') {
                    throw new RuntimeException(
                        "Curated rule config error: '{$slug}' rule (match "
                        .var_export($match, true)
                        .') has an `exclude_subpaths` entry with an empty path.'
                    );
                }

                if (in_array('..', explode('/', $normalizedPath), true)) {
                    throw new RuntimeException(
                        "Curated rule config error: '{$slug}' rule (match "
                        .var_export($match, true)
                        .") has an `exclude_subpaths` path '{$normalizedPath}' containing a '..' segment."
                    );
                }

                $normalizedEntry = ['path' => $normalizedPath];

                if (array_key_exists('reason', $entry)) {
                    if (! is_string($entry['reason'])) {
                        throw new RuntimeException(
                            "Curated rule config error: '{$slug}' rule (match "
                            .var_export($match, true)
                            .') has an `exclude_subpaths` entry with a non-string `reason`.'
                        );
                    }

                    $normalizedEntry['reason'] = $entry['reason'];
                }

                $excludes[] = $normalizedEntry;
            }
        }

        return new Classification([
            'data_nature' => $dataNature,
            'tier' => Tier::CONFIDENT,
            'confidence' => $confidence,
            'reason' => "CONFIDENT via curated rule: {$slug}:{$match}",
            'excludes' => $excludes,
        ]);
    }
}
