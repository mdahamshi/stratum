<?php

namespace App\Services\Backup;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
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
    public function build(BackupDestination $destination, BackupRepository $repository): array
    {
        $driver = BackupDriver::tryFrom($destination->driver);

        if ($driver === null) {
            throw new \InvalidArgumentException("Unknown backup driver: {$destination->driver}");
        }

        $definition = DriverRegistry::for($driver);

        $repositoryUrl = $definition->repositoryUrl($destination, $repository->path);

        $baseEnv = $definition->environment($destination);
        $env = [
            'RESTIC_REPOSITORY' => $repositoryUrl,
        ];
        if ($repository->repository_password !== null && $repository->repository_password !== '') {
            $env['RESTIC_PASSWORD'] = $repository->repository_password;
        }
        foreach ($baseEnv as $key => $value) {
            if (! array_key_exists($key, $env)) {
                $env[$key] = $value;
            }
        }

        return [
            'repository' => $repositoryUrl,
            'env' => $env,
            'backend' => $definition->backend(),
        ];
    }
}
