<?php

namespace App\Services\Restore;

use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticLsParser;
use App\Services\Backup\ResticRepositoryBusyException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * SnapshotBrowser implementation that runs the local restic binary on the
 * control plane, talking directly to the backup bucket.
 *
 * Eliminates the Docker container cycle and SSH middleman used by
 * TargetHostResticBrowser.
 *
 * Uses an explicit RESTIC_CACHE_DIR (from restore.browse_cache_dir config)
 * because web/container contexts have no ambient HOME for restic to locate
 * its cache directory.
 */
final class ControlPlaneResticBrowser implements SnapshotBrowser
{
    private const LOCK_CONTENTION_FRAGMENTS = [
        'unable to create lock',
        'repository is already locked',
        'lock on backend already exists',
        'Is there another process',
    ];

    public function __construct(
        private readonly ResticProcessRunner $runner,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function listDirectory(Server $server, string $snapshotId, string $dir, array $env): array
    {
        $repository = $env['RESTIC_REPOSITORY'] ?? '';
        if ($repository === '') {
            throw new RuntimeException('RESTIC_REPOSITORY not set in environment');
        }

        $this->ensureCacheDirectory();

        $timeoutSeconds = (int) Config::get('restore.browse_timeout_seconds', 60);
        $maxEntries = (int) Config::get('restore.browse_max_entries', 1000);

        $args = [
            '--no-lock',
            '-r', $repository,
            'ls', $snapshotId, $dir,
            '--json',
        ];

        $envWithCache = $this->withCacheDir($env);

        $result = $this->runWithErrorMapping($args, $envWithCache, $timeoutSeconds);

        return ResticLsParser::parseListing($result->stdout, $dir, $maxEntries);
    }

    /**
     * {@inheritDoc}
     */
    public function snapshotRoots(Server $server, string $snapshotId, array $env): array
    {
        $repository = $env['RESTIC_REPOSITORY'] ?? '';
        if ($repository === '') {
            throw new RuntimeException('RESTIC_REPOSITORY not set in environment');
        }

        $this->ensureCacheDirectory();

        $timeoutSeconds = (int) Config::get('restore.browse_timeout_seconds', 60);

        $args = [
            '--no-lock',
            '-r', $repository,
            'snapshots', $snapshotId,
            '--json',
        ];

        $envWithCache = $this->withCacheDir($env);

        $result = $this->runWithErrorMapping($args, $envWithCache, $timeoutSeconds);

        return ResticJsonParser::parseSnapshotPaths($result->stdout);
    }

    /**
     * Ensure the restic cache directory exists and is writable.
     *
     * @throws RuntimeException If the directory cannot be created or is not writable.
     */
    private function ensureCacheDirectory(): void
    {
        $cacheDir = Config::get('restore.browse_cache_dir', '/var/tmp/stratum/restic-cache');

        if (! File::exists($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        if (! File::isDirectory($cacheDir) || ! is_writable($cacheDir)) {
            throw new RuntimeException("Control-plane restic cache directory could not be prepared at {$cacheDir}");
        }
    }

    /**
     * Return a new env array with RESTIC_CACHE_DIR added.
     *
     * @param  array<string, string>  $env
     * @return array<string, string>
     */
    private function withCacheDir(array $env): array
    {
        $cacheDir = Config::get('restore.browse_cache_dir', '/var/tmp/stratum/restic-cache');

        return $env + ['RESTIC_CACHE_DIR' => $cacheDir];
    }

    /**
     * Execute a restic command and map known error conditions to exceptions.
     *
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    private function runWithErrorMapping(array $args, array $env, int $timeoutSeconds): ResticProcessResult
    {
        $result = $this->runner->run($args, $env, $timeoutSeconds);

        if ($result->timedOut) {
            throw new RuntimeException("restic ls timed out after {$timeoutSeconds}s");
        }

        if (! $result->isSuccessful()) {
            $errorTail = ResticJsonParser::tailErrorOutput($result->stderr);

            // Map repository lock contention to typed exception
            foreach (self::LOCK_CONTENTION_FRAGMENTS as $fragment) {
                if (str_contains($errorTail, $fragment)) {
                    throw new ResticRepositoryBusyException;
                }
            }

            // Generic failure with redacted error tail
            throw new RuntimeException("restic ls failed with exit code {$result->exitCode}: {$errorTail}");
        }

        return $result;
    }
}
