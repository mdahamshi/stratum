<?php

namespace App\Services\Backup;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;
use App\Services\Backup\Drivers\DriverRegistry;

/**
 * Builds the restic repository URL and environment variables for a given destination.
 *
 * This is a pure, side-effect-free value object — no I/O, no executor calls.
 * Credentials are only assembled into environment variable arrays; they are never
 * written to disk, logged, or included in command strings.
 */
class ResticRepository
{
    /**
     * @return array{
     *     repository: string,
     *     env: array<string, string>,
     *     backend: string,
     * }
     */
    public function build(BackupDestination $destination): array
    {
        $driver = BackupDriver::tryFrom($destination->driver);

        if ($driver === null) {
            throw new \InvalidArgumentException("Unknown backup driver: {$destination->driver}");
        }

        $definition = DriverRegistry::for($driver);

        return [
            'repository' => $definition->repositoryUrl($destination),
            'env' => $definition->environment($destination),
            'backend' => $definition->backend(),
        ];
    }
}
