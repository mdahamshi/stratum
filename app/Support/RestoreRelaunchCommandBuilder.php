<?php

namespace App\Support;

use App\Models\Application;
use App\Models\Backup;
use App\Models\StorageItem;
use App\Services\Backup\BackupImageReferences;

/**
 * Builds a docker run command for relaunching a restored application.
 *
 * The command is assembled from:
 * - The restore's target_path (base path on the host)
 * - An Application (with its runtime_env KEY=VALUE list and image)
 * - The application's StorageItem rows (for volume mounts)
 * - The list of host paths that were actually restored (from the backup plan's included items)
 * - Optionally a Backup to resolve the image reference from the manifest
 */
final class RestoreRelaunchCommandBuilder
{
    /**
     * Determine if a given host path is restored based on restored roots
     * using path boundary rules.
     *
     * @param  string  $path  The host path to check
     * @param  array<int, string|null>  $roots  The restored root paths
     */
    public static function pathIsRestored(string $path, array $roots): bool
    {
        return PathCoverage::coveredBy($path, $roots);
    }

    /**
     * Build the docker run command string.
     *
     * @param  string  $targetPath  The restored tree's root path (e.g., /var/tmp/stratum/restores/1/5/12)
     * @param  Application  $application  The application to relaunch
     * @param  iterable<StorageItem>  $storageItems  Storage items belonging to the application
     * @param  iterable<string|null>  $restoredPaths  Host paths that were actually restored (from backup plan's included items)
     * @param  Backup|null  $backup  Optional backup to resolve image reference from manifest
     * @return string The complete docker run command
     */
    public function build(string $targetPath, Application $application, iterable $storageItems, iterable $restoredPaths = [], ?Backup $backup = null): string
    {
        $containerName = $application->slug.'-restored';

        // Build -e flags from runtime_env
        $envFlags = '';
        /** @var list<string>|null $runtimeEnv */
        $runtimeEnv = $application->runtime_env;

        if (! empty($runtimeEnv)) {
            foreach ($runtimeEnv as $envVar) {
                $envFlags .= ' -e '.ShellQuote::quote($envVar);
            }
        }

        // Normalize restored paths to array for boundary checking
        $restoredPathsList = [];
        foreach ($restoredPaths as $restoredPath) {
            if (is_string($restoredPath) && $restoredPath !== '') {
                $restoredPathsList[] = $restoredPath;
            }
        }

        // Build -v flags for storage items whose host_path is restored
        $mountFlags = '';

        foreach ($storageItems as $item) {
            if ($item->host_path !== null && self::pathIsRestored($item->host_path, $restoredPathsList)) {
                $source = $targetPath.$item->host_path;
                $target = $item->mount_path;
                $mountFlags .= ' -v '.ShellQuote::quote($source).':'.ShellQuote::quote($target);
            }
        }

        // Resolve image: from backup manifest if provided, otherwise from application
        $image = $application->image;
        if ($backup !== null) {
            $manifestImage = BackupImageReferences::fromBackup($backup)->referenceFor($application);
            if ($manifestImage !== '') {
                $image = $manifestImage;
            }
        }

        return "docker run -d --name {$containerName}"
            .$envFlags
            .$mountFlags
            .' '.ShellQuote::quote($image);
    }

    /**
     * Build a docker compose command for relaunching a restored stack.
     *
     * @param  list<string>  $files
     */
    public function buildStackCommand(string $project, array $files, bool $hasEnv): string
    {
        $command = 'docker compose -p '.$project.'-restored';

        foreach ($files as $file) {
            $command .= ' -f '.ShellQuote::quote($file);
        }

        if ($hasEnv) {
            $command .= ' --env-file '.ShellQuote::quote('.env');
        }

        return $command.' up -d';
    }
}
