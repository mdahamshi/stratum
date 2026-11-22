<?php

namespace App\Services\Shared;

/**
 * Derive the set of basenames present in compose_dir.
 *
 * Staged basenames for env_file resolution: file destination basenames
 * plus '.env' when the project carries an env file.
 *
 * Deploy staging and verification staging must agree on what compose_dir
 * contains, so this single helper is the one statement of that invariant:
 * the basename() of every staged file entry's 'destination' key, plus '.env'
 * when the staged env entry is non-null, deduplicated with
 * array_values(array_unique(...)).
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
}
