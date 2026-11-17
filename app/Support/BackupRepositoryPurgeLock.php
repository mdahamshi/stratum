<?php

namespace App\Support;

/**
 * Single named home for the cross-job lock that serializes purge and cleanup
 * on one backup repository.
 *
 * Both PurgeBackupRepositoryJob and CleanupBackupRepositoryJob acquire this
 * lock around their destructive `forget --prune` / purge work; the key is
 * the only runtime serializer between them. Drift between the two call sites
 * would silently desynchronize the lock and allow concurrent destructive
 * operations, so both jobs (and the purge job's ShouldBeUnique uniqueId)
 * consume this builder.
 */
final class BackupRepositoryPurgeLock
{
    /**
     * Lock TTL in seconds. Stays just below the 7200s job timeout so a stuck
     * job's lock expires before the supervisor gives up on it.
     */
    public const TTL = 6900;

    /**
     * Build the lock key for a given repository.
     */
    public static function key(int $repositoryId): string
    {
        return 'purge-repository-'.$repositoryId;
    }
}
