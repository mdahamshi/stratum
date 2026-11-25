<?php

namespace App\Services\Shared;

/**
 * Derive the set of basenames present in compose_dir.
 *
 * Staged basenames for env_file resolution: file destination basenames
 * plus '.env' when the project carries an env file.
 *
 * Deploy staging, verification staging, and the restore bundle must agree
 * on what compose_dir contains, so this single helper is the one statement
 * of that invariant. Two input shapes are served:
 *
 * - Deploy/verification staging: a list of {destination} file entries plus a
 *   nullable env entry, via derive().
 * - Restore bundle: raw snapshot path strings, with '.env' detected by
 *   basename, via deriveFromPaths().
 *
 * Both reduce to the basename() of every staged file plus '.env' when an env
 * file is present, deduplicated with array_values(array_unique(...)).
 */
final class StagedBasenames
{
    /**
     * @param  list<array{destination: string, ...}>  $files
     * @param  array{source: string, destination: string}|null  $env
     * @return list<string>
     */
    public static function derive(array $files, ?array $env): array
    {
        $stagedBasenames = array_map(
            static fn (array $file): string => basename((string) $file['destination']),
            $files
        );

        if ($env !== null) {
            $stagedBasenames[] = '.env';
        }

        return array_values(array_unique($stagedBasenames));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function deriveFromPaths(array $paths): array
    {
        $stagedBasenames = array_map(
            static fn (string $path): string => basename($path),
            $paths
        );

        foreach ($paths as $path) {
            if (basename((string) $path) === '.env') {
                $stagedBasenames[] = '.env';

                break;
            }
        }

        return array_values(array_unique($stagedBasenames));
    }
}
