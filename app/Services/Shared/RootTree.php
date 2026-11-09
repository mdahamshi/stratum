<?php

namespace App\Services\Shared;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;

/**
 * Deep module for host trees written by root (container) processes.
 *
 * Stratum needs directories owned by the SSH user but created by a root
 * container (restic runs as root inside its image). This module is the single
 * place that performs that ownership transfer, and the single way such a tree
 * is removed, so the quoted root-container commands stay consistent.
 */
final class RootTree
{
    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Best-effort: create the path (and parents) and chown it (non-recursively)
     * to the SSH user, via a root container. Refuses empty or filesystem-root paths.
     */
    public function prepare(Server $server, string $path): void
    {
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            return;
        }

        try {
            $uid = trim($this->executor->execute($server, 'id -u')->stdout);
            $gid = trim($this->executor->execute($server, 'id -g')->stdout);

            $parent = dirname($path);
            $quotedParent = ShellQuote::quote($parent);
            $quotedPath = ShellQuote::quote($path);
            $imageQuoted = ShellQuote::quote((string) Config::get('backup.restic_image'));

            $inner = "mkdir -p {$quotedPath} && chown {$uid}:{$gid} {$quotedPath}";
            $command = "docker run --rm -v {$quotedParent}:{$quotedParent} --entrypoint sh {$imageQuoted} -c ".ShellQuote::quote($inner);

            $this->executor->execute($server, $command);
        } catch (\Throwable) {
            // Best-effort.
        }
    }

    /**
     * Remove a tree via a root container. Returns whether the command succeeded.
     * Refuses empty or filesystem-root paths (returns false).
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
