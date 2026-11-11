<?php

namespace App\Services\Shared;

/**
 * Resolves compose input paths for staging and deployment.
 *
 * Centralizes the manifest-to-restored mapping and the staging input shape
 * used by DeploymentPlanner, StackProjectPlanBuilder, StackVerificationProjectBuilder,
 * and StackVerificationProjectInputs.
 */
final class ComposeInputResolver
{
    /**
     * Compute the absolute restored path for a manifest-relative path.
     *
     * @param  string  $restoredRoot  The root directory where the backup was restored (e.g., /var/tmp/stratum/restores/123)
     * @param  string  $manifestPath  The path as recorded in the backup manifest (may have leading slash)
     * @return string Absolute restored path: $restoredRoot + '/' + $manifestPath (leading slash stripped)
     */
    public function restoredPath(string $restoredRoot, string $manifestPath): string
    {
        $restoredRoot = rtrim($restoredRoot, '/');

        return $restoredRoot.'/'.ltrim($manifestPath, '/');
    }

    /**
     * Build the files array for staging: each source maps to $composeDir/basename(source).
     *
     * Skips any source whose basename is `.env` — the env file is handled separately.
     *
     * @param  string  $composeDir  The target compose directory (e.g., /deploy/path/compose)
     * @param  array<string>  $sources  List of absolute restored paths to compose files
     * @return list<array{source: string, destination: string}>
     */
    public function files(string $composeDir, array $sources): array
    {
        $composeDir = rtrim($composeDir, '/');
        $files = [];

        foreach ($sources as $source) {
            $base = basename($source);
            if ($base === '.env') {
                continue;
            }
            $files[] = [
                'source' => $source,
                'destination' => $composeDir.'/'.$base,
            ];
        }

        return $files;
    }

    /**
     * Build the env array for staging: maps the .env source to $composeDir/.env.
     *
     * @param  string  $composeDir  The target compose directory (e.g., /deploy/path/compose)
     * @param  string  $source  Absolute restored path to the .env file
     * @return array{source: string, destination: string}
     */
    public function env(string $composeDir, string $source): array
    {
        $composeDir = rtrim($composeDir, '/');

        return [
            'source' => $source,
            'destination' => $composeDir.'/.env',
        ];
    }

    /**
     * Split a (possibly multi-document) compose YAML string into its documents.
     *
     * @return list<string>
     */
    public static function documents(string $yaml): array
    {
        $documents = preg_split('/\n---\n/', $yaml);

        return is_array($documents) ? $documents : [];
    }
}
