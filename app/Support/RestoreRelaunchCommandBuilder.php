<?php

namespace App\Support;

use App\Models\Application;
use App\Models\StorageItem;

/**
 * Builds a docker run command for relaunching a restored application.
 *
 * The command is assembled from:
 * - The restore's target_path (base path on the host)
 * - An Application (with its runtime_env KEY=VALUE list and image)
 * - The application's StorageItem rows (for volume mounts)
 * - The list of host paths that were actually restored (from the backup plan's included items)
 */
final class RestoreRelaunchCommandBuilder
{
    /**
     * Build the docker run command string.
     *
     * @param  string  $targetPath  The restored tree's root path (e.g., /var/tmp/stratum/restores/1/5/12)
     * @param  Application  $application  The application to relaunch
     * @param  iterable<StorageItem>  $storageItems  Storage items belonging to the application
     * @param  iterable<string>  $restoredPaths  Host paths that were actually restored (from backup plan's included items)
     * @return string The complete docker run command
     */
    public function build(string $targetPath, Application $application, iterable $storageItems, iterable $restoredPaths = []): string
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

        // Build a set of restored paths for O(1) lookup
        $restoredPathsSet = [];
        foreach ($restoredPaths as $path) {
            $restoredPathsSet[$path] = true;
        }

        // Build -v flags for storage items whose host_path is in the restored paths
        $mountFlags = '';

        foreach ($storageItems as $item) {
            if ($item->host_path !== null && isset($restoredPathsSet[$item->host_path])) {
                $source = $targetPath.$item->host_path;
                $target = $item->mount_path;
                $mountFlags .= ' -v '.ShellQuote::quote($source).':'.ShellQuote::quote($target);
            }
        }

        return "docker run -d --name {$containerName}"
            .$envFlags
            .$mountFlags
            .' '.ShellQuote::quote($application->image);
    }
}
