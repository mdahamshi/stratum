<?php

namespace App\Services\Shared;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Root-written tree ownership transfer and removal for restic backup/restore.
 *
 * Any tree a root container writes (restic restores/backups) has SSH-user-writable
 * boundary directories and snapshot-owned data. This service prepares boundaries
 * with `mkdir -p` + non-recursive `chown` through a root container; never chowns
 * recursively, never runs restic as the SSH user, and removes root-written trees
 * through a root container. The service owns the protocol for backup, restore,
 * and verification trees.
 */
final class RootTree
{
    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Prepare a root-written tree boundary for the given path.
     *
     * Returns true on success; false on refused empty/root/relative/dot-segment paths,
     * invalid uid/gid, non-zero exit, or throwable. Best-effort, never throws.
     * Logs `root tree prepare failed` on non-zero exit or throwable.
     */
    public function prepare(Server $server, string $path): bool
    {
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return false;
        }

        if (! str_starts_with($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        try {
            $uid = trim($this->executor->execute($server, 'id -u')->stdout);
            $gid = trim($this->executor->execute($server, 'id -g')->stdout);

            if (! preg_match('/^\d+$/', $uid) || ! preg_match('/^\d+$/', $gid)) {
                return false;
            }

            $parent = dirname($path);
            $quotedParent = ShellQuote::quote($parent);
            $quotedPath = ShellQuote::quote($path);
            $imageQuoted = ShellQuote::quote((string) Config::get('backup.restic_image'));

            $inner = "mkdir -p {$quotedPath} && chown {$uid}:{$gid} {$quotedPath}";
            $command = "docker run --rm -v {$quotedParent}:{$quotedParent} --entrypoint sh {$imageQuoted} -c ".ShellQuote::quote($inner);

            $result = $this->executor->execute($server, $command);

            if (! $result->successful()) {
                Log::warning('root tree prepare failed', ['path' => $path]);

                return false;
            }

            return true;
        } catch (\Throwable) {
            Log::warning('root tree prepare failed', ['path' => $path]);

            return false;
        }
    }

    /**
     * Remove a root-written tree.
     *
     * Returns whether the root-container removal succeeded; refuses empty/root
     * paths with false.
     */
    public function remove(Server $server, string $path): bool
    {
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return false;
        }

        try {
            $parent = dirname($path);
            $quotedParent = ShellQuote::quote($parent);
            $quotedPath = ShellQuote::quote($path);
            $imageQuoted = ShellQuote::quote((string) Config::get('backup.restic_image'));

            $command = "docker run --rm -v {$quotedParent}:{$quotedParent} --entrypoint rm {$imageQuoted} -rf {$quotedPath}";

            return $this->executor->execute($server, $command)->successful();
        } catch (\Throwable) {
            return false;
        }
    }
}
