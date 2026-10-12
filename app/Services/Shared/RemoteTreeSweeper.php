<?php

namespace App\Services\Shared;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Support\ShellQuote;

/**
 * Shared remote tree sweeper parameterized by root resolver, retention window,
 * and keep-predicate. Encapsulates the dangerous `rm -rf` guard (AGENTS.md rule 9):
 * only direct children of the resolved root are ever deleted.
 *
 * Two callers reuse this:
 * - RestoreTreeSweeper: root = restore.base_dir/{server}, keeps in-flight restore targets
 * - ScratchRetentionSweeper: root = scratch-test/{server}, keeps nothing (failed tests age out)
 *
 * @property callable(Server): string $rootResolver Resolves the sweep root for a server. Return '' or '/' to disable sweeping.
 * @property callable(): int $retentionDaysResolver Returns the retention window in days. Non-positive disables the sweep.
 * @property callable(Server): list<string> $keepPredicate Returns paths that must NOT be removed (e.g., in-flight restore targets).
 */
final class RemoteTreeSweeper
{
    /**
     * @param  callable(Server): string  $rootResolver
     * @param  callable(): int  $retentionDaysResolver
     * @param  callable(Server): list<string>  $keepPredicate
     */
    public function __construct(
        protected ServerExecutor $executor,
        protected $rootResolver,
        protected $retentionDaysResolver,
        protected $keepPredicate,
    ) {}

    /**
     * Remove expired direct children of the root that are not kept.
     *
     * @param  string|null  $rootOverride  Override the resolved root (for ScratchRetentionSweeper).
     * @param  int|null  $retentionDaysOverride  Override the retention window (for ScratchRetentionSweeper).
     * @return list<string> The tree paths removed, in the order `find` reported them.
     */
    public function sweep(Server $server, ?string $rootOverride = null, ?int $retentionDaysOverride = null): array
    {
        $root = $rootOverride ?? ($this->rootResolver)($server);

        $normalizedRoot = rtrim($root, '/');

        // A misconfigured root must never become a mass deletion: after
        // trailing-slash trim, an empty root (including `/` itself) is refused.
        if ($normalizedRoot === '' || $normalizedRoot === '/') {
            return [];
        }

        $retentionDays = $retentionDaysOverride ?? ($this->retentionDaysResolver)();

        if ($retentionDays <= 0) {
            return [];
        }

        $keptPaths = ($this->keepPredicate)($server);

        // Find candidate directories older than the retention window
        $candidates = $this->executor->execute(
            $server,
            'find '.ShellQuote::quote($normalizedRoot)." -mindepth 1 -maxdepth 1 -type d -mtime +{$retentionDays} 2>/dev/null || true"
        );

        $removed = [];

        foreach ($this->parsePaths($candidates->stdout) as $path) {
            // `find` output is a path list, not a trusted one: only a direct
            // child of this root may be removed, so a stray or hostile line
            // can never walk out of the known tree. This is the AGENTS.md rule 9
            // guard — restores are never in-place; the sweeper only ever touches
            // trees under the configured root.
            if (dirname($path) !== $normalizedRoot) {
                continue;
            }

            // Skip if this path is kept (e.g., owned by an in-flight restore)
            if (in_array($path, $keptPaths, true)) {
                continue;
            }

            $this->executor->execute($server, 'rm -rf '.ShellQuote::quote($path).' 2>/dev/null || true');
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
}
