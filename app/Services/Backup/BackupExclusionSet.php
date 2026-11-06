<?php

namespace App\Services\Backup;

use App\Models\Application;
use App\Models\ComposeStack;

/**
 * A resolved set of backup exclusions for a server, allowing fast
 * O(1) checks whether a given application is excluded.
 *
 * Two exclusion types are supported:
 *   1. Stack exclusion: matches by (compose_project, compose_working_dir)
 *      — applies to every Application in that project, including future ones.
 *   2. Application exclusion: matches by Application.backup_excluded_at
 *      — applies only to that specific standalone application.
 */
final class BackupExclusionSet
{
    /**
     * @param  array<string, ComposeStack>  $stackExclusions  Keyed by "project:working_dir"
     * @param  array<int, int>  $appExclusionIds  Application IDs that have backup_excluded_at set
     */
    public function __construct(
        /** @var array<string, ComposeStack> */
        protected array $stackExclusions,
        protected array $appExclusionIds,
    ) {}

    /**
     * Returns true when the application is excluded from backups.
     *
     * An application is excluded when:
     *   - It belongs to a compose project that has a stack exclusion row with excluded_at set, OR
     *   - It has no compose_project and its backup_excluded_at is set.
     */
    public function excludes(Application $app): bool
    {
        // Stack exclusion: match by (compose_project, compose_working_dir)
        // Normalize null compose_working_dir to empty string for matching
        if ($app->compose_project !== null) {
            $workingDir = $app->compose_working_dir ?? '';
            $key = $app->compose_project.':'.$workingDir;

            $stack = $this->stackExclusions[$key] ?? null;

            return $stack !== null && $stack->excluded_at !== null;
        }

        // Application exclusion: only when no compose_project and backup_excluded_at is set
        return in_array($app->getKey(), $this->appExclusionIds, true);
    }

    /**
     * Returns the matching stack exclusion row if the application is excluded
     * via a stack exclusion, or null otherwise.
     */
    public function matchingStackExclusion(Application $app): ?ComposeStack
    {
        // Normalize null compose_working_dir to empty string for matching
        if ($app->compose_project !== null) {
            $workingDir = $app->compose_working_dir ?? '';
            $key = $app->compose_project.':'.$workingDir;

            $stack = $this->stackExclusions[$key] ?? null;

            return $stack !== null && $stack->excluded_at !== null ? $stack : null;
        }

        return null;
    }

    /**
     * Returns true when the application is excluded via an application-level
     * exclusion (backup_excluded_at set), not a stack exclusion.
     */
    public function isApplicationExclusion(Application $app): bool
    {
        return in_array($app->getKey(), $this->appExclusionIds, true);
    }
}
