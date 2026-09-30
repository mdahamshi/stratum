<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use Illuminate\Support\Facades\Config;

/**
 * Reaps scratch restore-test trees that have outlived their retention window.
 *
 * A verified restore test deletes its scratch tree when it passes, and keeps it
 * for `restore.scratch_failed_retention_days` when it fails so the failure stays
 * inspectable (a partially restored tree is the evidence). This is the other
 * half of that policy: the tree a failed run left behind — or the one a killed
 * process left behind — is removed once it ages out, so retention cannot become
 * an unbounded disk leak.
 *
 * The sweep is scoped to one server's scratch root, so it is cheap enough to run
 * alongside a verification for the same host. `find` does the age arithmetic on
 * the host; the path list is validated here before anything is removed.
 */
class ScratchRetentionSweeper
{
    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Remove the direct children of the scratch root that are older than the
     * retention window.
     *
     * @param  int|null  $retentionDays  Overrides `restore.scratch_failed_retention_days`.
     *                                   0 (or a non-positive window) disables the sweep.
     * @return list<string> The tree paths removed, in the order `find` reported them.
     */
    public function sweep(Server $server, string $root, ?int $retentionDays = null): array
    {
        $days = $retentionDays ?? (int) Config::get('restore.scratch_failed_retention_days', 7);

        // A misconfigured root must never become a mass deletion: after
        // trailing-slash trim, an empty root (including `/` itself) is refused —
        // the only legitimate roots look like `<base>/scratch-test/<server>`.
        $normalized = rtrim($root, '/');

        if ($normalized === '') {
            return [];
        }

        if ($days <= 0) {
            return [];
        }

        $expired = $this->executor->execute(
            $server,
            'find '.self::shellQuote($normalized)." -mindepth 1 -maxdepth 1 -type d -mtime +{$days} 2>/dev/null || true"
        );

        $removed = [];

        foreach ($this->parsePaths($expired->stdout) as $path) {
            // `find` output is a path list, not a trusted one: only a direct
            // child of this server's scratch root may be removed, so a stray
            // or hostile line can never walk out of the scratch tree.
            if (dirname($path) !== $normalized) {
                continue;
            }

            $this->executor->execute($server, 'rm -rf '.self::shellQuote($path).' 2>/dev/null || true');
            $removed[] = $path;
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
