<?php

namespace App\Services\Restore;

use App\Models\Server;
use App\Services\Backup\ResticRepositoryBusyException;

/**
 * Interface for browsing restic snapshot contents.
 *
 * Implementations must provide two operations:
 *  - listDirectory: list direct children of a directory in a snapshot
 *  - snapshotRoots: retrieve the path roots stored in a snapshot
 *
 * Both methods accept the restic environment variables (credentials, repository
 * location) as an array. The environment is sourced from ResticRepository::build()
 * and contains keys such as RESTIC_REPOSITORY, RESTIC_PASSWORD, AWS_ACCESS_KEY_ID,
 * AWS_SECRET_ACCESS_KEY, B2_ACCOUNT_KEY, etc.
 *
 * The return shapes are deliberately array-typed (not DTOs) to match the existing
 * FileBrowser component expectations exactly.
 */
interface SnapshotBrowser
{
    /**
     * List the direct children of a directory in a restic snapshot.
     *
     * @param  Server  $server  The server that owns the backup
     * @param  string  $snapshotId  The restic snapshot ID
     * @param  string  $dir  Absolute directory path to list (e.g. '/data' or '/')
     * @param  array<string, string>  $env  Restic environment variables (credentials, repo)
     * @return array{entries: list<array{path: string, name: string, type: string, size: int|null, mtime: string|null}>, truncated: bool}
     *
     * @throws ResticRepositoryBusyException If the repository is locked
     * @throws \RuntimeException If the operation times out or fails for any other reason
     */
    public function listDirectory(Server $server, string $snapshotId, string $dir, array $env): array;

    /**
     * Retrieve the path roots stored in a restic snapshot.
     *
     * @param  Server  $server  The server that owns the backup
     * @param  string  $snapshotId  The restic snapshot ID
     * @param  array<string, string>  $env  Restic environment variables (credentials, repo)
     * @return list<string> Snapshot path roots (e.g. ['/srv/jellyfin', '/var/tmp/stratum/...'])
     *
     * @throws \RuntimeException If the operation fails or times out
     */
    public function snapshotRoots(Server $server, string $snapshotId, array $env): array;
}
