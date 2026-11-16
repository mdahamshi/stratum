<?php

namespace App\Services\Shared;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Root-written tree ownership transfer, move, and removal for restic backup/restore.
 *
 * Any tree a root container writes (restic restores/backups) has SSH-user-writable
 * boundary directories and snapshot-owned data. This service prepares boundaries
 * with `mkdir -p` + non-recursive `chown` through a root container; never chowns
 * recursively, never runs restic as the SSH user, and moves or removes root-written
 * trees through a root container. The service owns the protocol for backup, restore,
 * and verification trees.
 */
final class RootTree
{
    private const IDENTITY_PROBE_FAILURE = 'identity probe returned no numeric uid/gid';

    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Prepare a root-written tree boundary for the given path.
     *
     * Returns true on success; false on refused empty/root/relative/dot-segment paths,
     * invalid uid/gid, non-zero exit, or throwable. Best-effort, never throws.
     * Logs `root tree prepare failed` on identity-probe failure (with its reason),
     * non-zero exit, or throwable.
     */
    public function prepare(Server $server, string $path): bool
    {
        $path = rtrim($path, '/');

        if (! $this->validateAbsolutePath($path)) {
            return false;
        }

        try {
            $identity = $this->resolveIdentity($server, null, null);

            if ($identity === null) {
                $this->logFailure('root tree prepare failed', [
                    'path' => $path,
                    'server' => $server->id,
                    'reason' => self::IDENTITY_PROBE_FAILURE,
                ]);

                return false;
            }

            $uid = $identity['uid'];
            $gid = $identity['gid'];

            $parent = dirname($path);
            $quotedParent = ShellQuote::quote($parent);
            $quotedPath = ShellQuote::quote($path);

            $inner = "mkdir -p {$quotedPath} && chown {$uid}:{$gid} {$quotedPath}";
            $mounts = "-v {$quotedParent}:{$quotedParent} --entrypoint sh";

            $result = $this->runRootContainer($server, $mounts, '-c '.ShellQuote::quote($inner));

            if (! $result->successful()) {
                $this->logFailure('root tree prepare failed', [
                    'path' => $path,
                    'server' => $server->id,
                    'exit_code' => $result->exitCode,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('root tree prepare failed', [
                'path' => $path,
                'server' => $server->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Prepare a batch of root-written tree paths in one root-container
     * invocation.
     *
     * Deploy-tree protocol: the deploy root boundary is root-owned, so every
     * directory level the stage needs to write into must be prepared through
     * RootTree before the stage's own (SSH-user) commands run. This method
     * takes one `id -u` / `id -g` pair, then a SINGLE root-container
     * invocation that bind-mounts the common ancestor of the given paths and,
     * inside it, runs `mkdir -p` for every path plus a NON-RECURSIVE `chown`
     * of every deduplicated directory level from the mount point down to each
     * path, so the SSH user can write files and directories at every level.
     * Never `chown -R`. Best-effort: returns false and logs
     * `root tree prepare failed` on refused/invalid paths, non-zero exit, or
     * throwable; never throws. A missing numeric identity (a failed-but-alive
     * probe) is treated the same way: it logs the warning with its reason and
     * returns false, so the caller's checked mkdir -p surfaces the failure.
     *
     * When $uid and $gid are provided, the id -u / id -g probes are skipped.
     * DeployBundleBuilder probes once per stage and passes them through to
     * amortize the SSH round-trip cost.
     *
     * @param  array<int, mixed>  $paths
     */
    public function prepareAll(Server $server, array $paths, ?string $uid = null, ?string $gid = null): bool
    {
        $normalized = [];

        foreach ($paths as $path) {
            if (! is_string($path)) {
                return false;
            }

            $p = rtrim($path, '/');

            if (! $this->validateAbsolutePath($p)) {
                return false;
            }

            $normalized[] = $p;
        }

        if ($normalized === []) {
            return true;
        }

        try {
            $identity = $this->resolveIdentity($server, $uid, $gid);

            if ($identity === null) {
                $this->logFailure('root tree prepare failed', [
                    'paths' => $normalized,
                    'server' => $server->id,
                    'reason' => self::IDENTITY_PROBE_FAILURE,
                ]);

                return false;
            }

            $uid = $identity['uid'];
            $gid = $identity['gid'];

            // Deepest common ancestor of all paths (mount point).
            $partsList = array_map(
                fn (string $p): array => array_values(array_filter(explode('/', trim($p, '/')), fn (string $s): bool => $s !== '')),
                $normalized
            );

            $common = [];
            $minLen = min(array_map('count', $partsList));

            for ($i = 0; $i < $minLen; $i++) {
                $segment = $partsList[0][$i];

                foreach ($partsList as $parts) {
                    if ($parts[$i] !== $segment) {
                        continue 2;
                    }
                }

                $common[] = $segment;
            }

            $ancestor = '/'.implode('/', $common);

            if ($ancestor === '/') {
                return false;
            }

            // Deduplicated directory levels from the mount point down to each path.
            $levels = [];
            $seen = [];

            foreach ($normalized as $p) {
                $relative = ltrim(substr($p, strlen($ancestor)), '/');
                $current = $ancestor;

                if (! isset($seen[$current])) {
                    $seen[$current] = true;
                    $levels[] = $current;
                }

                if ($relative !== '') {
                    foreach (explode('/', $relative) as $segment) {
                        $current .= '/'.$segment;

                        if (! isset($seen[$current])) {
                            $seen[$current] = true;
                            $levels[] = $current;
                        }
                    }
                }
            }

            $quotedPaths = implode(' ', array_map([ShellQuote::class, 'quote'], $normalized));
            $quotedLevels = implode(' ', array_map([ShellQuote::class, 'quote'], $levels));
            $quotedAncestor = ShellQuote::quote($ancestor);

            $inner = "mkdir -p {$quotedPaths} && chown {$uid}:{$gid} {$quotedLevels}";
            $mounts = "-v {$quotedAncestor}:{$quotedAncestor} --entrypoint sh";

            $result = $this->runRootContainer($server, $mounts, '-c '.ShellQuote::quote($inner));

            if (! $result->successful()) {
                $this->logFailure('root tree prepare failed', [
                    'paths' => $normalized,
                    'server' => $server->id,
                    'exit_code' => $result->exitCode,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('root tree prepare failed', [
                'paths' => $normalized,
                'server' => $server->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Move a root-written tree entry from $source to $destination.
     *
     * The move runs through a root container (root `mv`), then a NON-RECURSIVE
     * `chown` of the moved top-level entry to the SSH user — the interior stays
     * snapshot-owned, matching every other root-written tree. Returns true on
     * success; false on refused/invalid paths, identity-probe failure (logged with
     * its reason), non-zero exit, or throwable. Best-effort, never throws.
     *
     * When $uid and $gid are provided, the id -u / id -g probes are skipped.
     * DeployBundleBuilder probes once per stage and passes them through to
     * amortize the SSH round-trip cost.
     */
    public function move(Server $server, string $source, string $destination, ?string $uid = null, ?string $gid = null): bool
    {
        $source = rtrim($source, '/');
        $destination = rtrim($destination, '/');

        if (! $this->validateAbsolutePath($source) || ! $this->validateAbsolutePath($destination)) {
            return false;
        }

        try {
            $identity = $this->resolveIdentity($server, $uid, $gid);

            if ($identity === null) {
                $this->logFailure('root tree move failed', [
                    'source' => $source,
                    'destination' => $destination,
                    'server' => $server->id,
                    'reason' => self::IDENTITY_PROBE_FAILURE,
                ]);

                return false;
            }

            $uid = $identity['uid'];
            $gid = $identity['gid'];

            $sourceParent = dirname($source);
            $destinationParent = dirname($destination);

            $quotedSource = ShellQuote::quote($source);
            $quotedDestination = ShellQuote::quote($destination);
            $quotedSourceParent = ShellQuote::quote($sourceParent);
            $quotedDestinationParent = ShellQuote::quote($destinationParent);

            $mounts = "-v {$quotedSourceParent}:{$quotedSourceParent}";
            if ($destinationParent !== $sourceParent) {
                $mounts .= " -v {$quotedDestinationParent}:{$quotedDestinationParent}";
            }
            $mounts .= ' --entrypoint sh';

            $inner = "mv {$quotedSource} {$quotedDestination} && chown {$uid}:{$gid} {$quotedDestination}";

            $result = $this->runRootContainer($server, $mounts, '-c '.ShellQuote::quote($inner));

            if (! $result->successful()) {
                $this->logFailure('root tree move failed', [
                    'source' => $source,
                    'destination' => $destination,
                    'exit_code' => $result->exitCode,
                    'server' => $server->id,
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            $this->logFailure('root tree move failed', [
                'source' => $source,
                'destination' => $destination,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'server' => $server->id,
            ]);

            return false;
        }
    }

    /**
     * Remove a root-written tree.
     *
     * Returns whether the root-container removal succeeded; refuses empty/root
     * paths with false. Best-effort, never throws. Logs `root tree remove failed`
     * on throwable.
     */
    public function remove(Server $server, string $path): bool
    {
        $path = rtrim($path, '/');

        if (! $this->validateAbsolutePath($path)) {
            return false;
        }

        try {
            $parent = dirname($path);
            $quotedParent = ShellQuote::quote($parent);
            $quotedPath = ShellQuote::quote($path);

            $mounts = "-v {$quotedParent}:{$quotedParent} --entrypoint rm";

            return $this->runRootContainer($server, $mounts, "-rf {$quotedPath}")->successful();
        } catch (\Throwable $e) {
            $this->logFailure('root tree remove failed', [
                'path' => $path,
                'source' => $path,
                'server' => $server->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Resolve the SSH user's uid/gid for root-container ownership transfer.
     *
     * When $uid or $gid is null, probes both via `id -u` / `id -g` (trimmed).
     * Validates both are non-empty digit strings. Returns null on invalid input
     * or (when probing) a non-numeric probe result. Never throws from validation;
     * probe exceptions propagate to the caller.
     *
     * @return array{uid: string, gid: string}|null
     */
    public function resolveIdentity(Server $server, ?string $uid, ?string $gid): ?array
    {
        if ($uid === null || $gid === null) {
            $uid = trim($this->executor->execute($server, 'id -u')->stdout);
            $gid = trim($this->executor->execute($server, 'id -g')->stdout);
        }

        if (! preg_match('/^\\d+$/', $uid) || ! preg_match('/^\\d+$/', $gid)) {
            return null;
        }

        return ['uid' => $uid, 'gid' => $gid];
    }

    /**
     * Single home for failure logging of root-tree operations.
     *
     * Every `Log::warning` arm in prepare/prepareAll/move routes through here.
     * Callers pass their discriminating key explicitly: identity-probe failures
     * pass `'reason' => self::IDENTITY_PROBE_FAILURE`, non-zero-exit arms pass
     * `exit_code`, and catch arms pass `exception` and `message`. This method is a plain
     * passthrough and performs no inference.
     *
     * @param  array<string, mixed>  $context
     */
    private function logFailure(string $event, array $context): void
    {
        Log::warning($event, $context);
    }

    /**
     * Single home for the root-container docker invocation shape.
     *
     * Assembles `docker run --rm {mounts} {image} {inner}` using the configured
     * restic image, then executes it through the ServerExecutor. The four public
     * methods build their own `mounts` (including the `--entrypoint ...` clause)
     * and `inner` tail and delegate here, so the image quote and assembly live
     * in exactly one place.
     */
    private function runRootContainer(Server $server, string $mounts, string $inner): CommandResult
    {
        $imageQuoted = ShellQuote::quote((string) Config::get('backup.restic_image'));

        $command = "docker run --rm {$mounts} {$imageQuoted} {$inner}";

        return $this->executor->execute($server, $command);
    }

    /**
     * Validate that a path is an absolute, non-root, non-empty path without
     * `.` or `..` segments. Trailing slashes are trimmed before validation.
     */
    private function validateAbsolutePath(string $path): bool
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

        return true;
    }
}
