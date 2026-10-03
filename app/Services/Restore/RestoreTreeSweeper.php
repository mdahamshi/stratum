<?php

namespace App\Services\Restore;

use App\Contracts\ServerExecutor;
use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Models\Server;
use Illuminate\Support\Facades\Config;

/**
 * Reaps restore target trees that have outlived their retention window and are
 * not referenced by any in-flight (QUEUED/RUNNING, unexpired) restore.
 *
 * Two runners materialise full snapshot copies under `restore.base_dir` per
 * server: a verified restore test (whose scratch tree is reaped by
 * `ScratchRetentionSweeper`) and a restore run (whose target is the user's
 * data). A dead worker leaks the partial tree — `RestoreTreeRetention::tearDown()`
 * only runs on paths the surviving run knows about.
 *
 * This sweeper walks `base_dir/{server}` remotely through `ServerExecutor`
 * (AGENTS.md rule 1 — no direct SSH anywhere else), deleting trees older than
 * `RestoreTreeRetention::retentionDays()` that are NOT owned by an in-flight
 * restore. It reuses `RestoreTreeRetention`'s directory-naming convention.
 *
 * Never deletes a tree an in-flight (QUEUED/RUNNING, unexpired) restore
 * references. Rule 9: restores are never in-place — the sweeper only ever
 * touches trees under `restore.base_dir`.
 *
 * Wired to a recurring trigger alongside existing scheduled jobs (see
 * `CleanupOldBackupsJob` scheduling pattern).
 */
class RestoreTreeSweeper
{
    public function __construct(
        protected ServerExecutor $executor,
        protected RestoreTreeRetention $retention,
    ) {}

    /**
     * Remove expired restore target trees for the given server that are not
     * owned by an in-flight restore.
     *
     * @return list<string> The tree paths removed, in the order `find` reported them.
     */
    public function sweep(Server $server): array
    {
        $baseDir = Config::get('restore.base_dir', '/var/tmp/stratum/restores');
        $serverRoot = rtrim("{$baseDir}/{$server->getKey()}", '/');

        if ($serverRoot === '' || $serverRoot === '/') {
            return [];
        }

        $retentionDays = $this->retention->retentionDays();

        if ($retentionDays <= 0) {
            return [];
        }

        // Get all in-flight restore target paths for this server (both
        // target_server_id and null-target cases via executingOn scope)
        $inFlightPaths = Restore::executingOn($server)
            ->whereIn('status', [RestoreStatus::QUEUED, RestoreStatus::RUNNING])
            ->whereNotNull('target_path')
            ->pluck('target_path')
            ->map(fn (string $path) => rtrim($path, '/'))
            ->all();

        // Find candidate directories older than the retention window
        $candidates = $this->executor->execute(
            $server,
            'find '.self::shellQuote($serverRoot)." -mindepth 1 -maxdepth 1 -type d -mtime +{$retentionDays} 2>/dev/null || true"
        );

        $removed = [];

        foreach ($this->parsePaths($candidates->stdout) as $path) {
            $normalizedPath = rtrim($path, '/');

            // Only direct children of the server root
            if (dirname($normalizedPath) !== $serverRoot) {
                continue;
            }

            // Skip if this path is owned by an in-flight restore
            if (in_array($normalizedPath, $inFlightPaths, true)) {
                continue;
            }

            $this->executor->execute($server, 'rm -rf '.self::shellQuote($normalizedPath).' 2>/dev/null || true');
            $removed[] = $normalizedPath;
        }

        return $removed;
    }

    /**
     * Split `find` stdout into non-empty lines.
     *
     * @return list<string>
     */
    private function parsePaths(string $stdout): array
    {
        $lines = preg_split('/\R/', $stdout);

        if ($lines === false) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }

    /**
     * Single-quote a path for embedding in a remote shell command.
     */
    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
