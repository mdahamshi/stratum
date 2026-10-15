<?php

namespace App\Services\Restore;

use App\Models\Server;
use App\Services\Backup\ResticJsonParser;
use App\Services\Backup\ResticLsParser;
use App\Services\Backup\ResticRepositoryBusyException;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * SnapshotBrowser implementation that runs the local restic binary on the
 * control plane, talking directly to the backup bucket.
 *
 * Eliminates the Docker container cycle and SSH middleman used by
 * TargetHostResticBrowser.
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

        $timeoutSeconds = (int) Config::get('restore.browse_timeout_seconds', 60);
        $maxEntries = (int) Config::get('restore.browse_max_entries', 1000);

        $args = [
            '--no-lock',
            '-r', $repository,
            'ls', $snapshotId, $dir,
            '--json',
        ];

        $result = $this->runWithErrorMapping($args, $env, $timeoutSeconds);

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

        $timeoutSeconds = (int) Config::get('restore.browse_timeout_seconds', 60);

        $args = [
            '--no-lock',
            '-r', $repository,
            'snapshots', $snapshotId,
            '--json',
        ];

        $result = $this->runWithErrorMapping($args, $env, $timeoutSeconds);

        return ResticJsonParser::parseSnapshotPaths($result->stdout);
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
