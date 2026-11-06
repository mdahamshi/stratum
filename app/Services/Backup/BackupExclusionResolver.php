<?php

namespace App\Services\Backup;

use App\Models\Application;
use App\Models\BackupExclusion;
use App\Models\Server;

/**
 * Resolves the backup exclusion set for a server.
 *
 * Loads all BackupExclusion rows for the server once per plan build,
 * and builds a fast lookup structure.
 */
final class BackupExclusionResolver
{
    /**
     * Build the exclusion set for the given server.
     */
    public function forServer(Server $server): BackupExclusionSet
    {
        // Load all stack exclusions for this server
        $stackExclusions = BackupExclusion::where('server_id', $server->getKey())
            ->get()
            ->keyBy(fn (BackupExclusion $e): string => $e->compose_project.':'.$e->compose_working_dir)
            ->all();

        // Load application IDs that have backup_excluded_at set (and no compose_project)
        $appExclusionIds = Application::where('server_id', $server->getKey())
            ->whereNotNull('backup_excluded_at')
            ->whereNull('compose_project')
            ->pluck('id')
            ->all();

        return new BackupExclusionSet($stackExclusions, $appExclusionIds);
    }
}
