<?php

namespace App\Services\Backup;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;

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

        $backend = $driver->resticBackend();
        $repository = $this->buildRepositoryUrl($destination, $driver, $backend);
        $env = $this->buildEnvVars($destination, $driver, $backend);

        return [
            'repository' => $repository,
            'env' => $env,
            'backend' => $backend,
        ];
    }

    /**
     * Build the restic repository URL per backend.
     *
     * restic backends:
     *   - s3-compatible (S3, R2, Wasabi, MinIO, Hetzner): s3:<endpoint>/<bucket>[/<path>]
     *   - B2: b2:<bucket>:<path>
     */
    private function buildRepositoryUrl(BackupDestination $destination, BackupDriver $driver, string $backend): string
    {
        return match ($backend) {
            's3' => $this->buildS3RepositoryUrl($destination),
            'b2' => $this->buildB2RepositoryUrl($destination),
            default => throw new \RuntimeException("Unsupported backend: {$backend}"),
        };
    }

    /**
     * Build S3-compatible repository URL.
     *
     * Format: s3:<endpoint>/<bucket>[/<path>]
     * For AWS S3, endpoint can be omitted (uses default).
     * For R2/Wasabi/MinIO/Hetzner, endpoint is required.
     */
    private function buildS3RepositoryUrl(BackupDestination $destination): string
    {
        $endpoint = $destination->endpoint;
        $bucket = $destination->bucket;
        $path = $destination->repository ?? '';

        if ($endpoint === null || $endpoint === '') {
            // AWS S3 default endpoint
            return "s3:{$bucket}".($path !== '' ? "/{$path}" : '');
        }

        // Preserve an explicit lowercase http:// or https:// scheme (restic accepts
        // s3:http://host/...); a schemeless endpoint keeps the legacy s3:host/... form.
        $cleanEndpoint = $endpoint;

        return "s3:{$cleanEndpoint}/{$bucket}".($path !== '' ? "/{$path}" : '');
    }

    /**
     * Build B2 repository URL.
     *
     * Format: b2:<bucket>:<path>
     */
    private function buildB2RepositoryUrl(BackupDestination $destination): string
    {
        $bucket = $destination->bucket;
        $path = $destination->repository ?? '';

        return "b2:{$bucket}:".($path !== '' ? $path : '');
    }

    /**
     * Build environment variables for restic execution.
     *
     * Always includes RESTIC_REPOSITORY and RESTIC_PASSWORD.
     * Per-backend credentials are added based on the driver.
     * Values are never logged or written to files — only passed via -e to the container.
     *
     * @return array<string, string>
     */
    private function buildEnvVars(BackupDestination $destination, BackupDriver $driver, string $backend): array
    {
        /** @var array<string, string> $env */
        $env = [
            'RESTIC_REPOSITORY' => $this->buildRepositoryUrl($destination, $driver, $backend),
        ];

        if ($destination->repository_password !== null && $destination->repository_password !== '') {
            $env['RESTIC_PASSWORD'] = $destination->repository_password;
        }

        // Per-backend credentials
        match ($driver) {
            BackupDriver::S3, BackupDriver::R2, BackupDriver::WASABI, BackupDriver::MINIO, BackupDriver::HETZNER => $this->addS3Credentials($env, $destination),
            BackupDriver::B2 => $this->addB2Credentials($env, $destination),
        };

        return $env;
    }

    /**
     * Add S3-compatible credentials (AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY).
     *
     * @param  array<string, string>  $env
     */
    private function addS3Credentials(array &$env, BackupDestination $destination): void
    {
        if ($destination->access_key !== null && $destination->access_key !== '') {
            $env['AWS_ACCESS_KEY_ID'] = $destination->access_key;
        }
        if ($destination->secret_key !== null && $destination->secret_key !== '') {
            $env['AWS_SECRET_ACCESS_KEY'] = $destination->secret_key;
        }
        // For non-AWS S3 (R2, Wasabi, MinIO, Hetzner), the endpoint is in RESTIC_REPOSITORY
    }

    /**
     * Add B2 credentials (B2_ACCOUNT_ID, B2_ACCOUNT_KEY).
     *
     * @param  array<string, string>  $env
     */
    private function addB2Credentials(array &$env, BackupDestination $destination): void
    {
        if ($destination->access_key !== null && $destination->access_key !== '') {
            $env['B2_ACCOUNT_ID'] = $destination->access_key;
        }
        if ($destination->secret_key !== null && $destination->secret_key !== '') {
            $env['B2_ACCOUNT_KEY'] = $destination->secret_key;
        }
    }
}
