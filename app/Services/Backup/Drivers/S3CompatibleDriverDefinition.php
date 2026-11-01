<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;
use App\Models\BackupRepository;

final class S3CompatibleDriverDefinition implements BackupDriverDefinition
{
    public function __construct(
        private readonly BackupDriver $driver,
        private readonly bool $requiresEndpoint,
        private readonly ?string $defaultRegion,
        private readonly string $label,
        private readonly string $badgeColor,
    ) {}

    public function driver(): BackupDriver
    {
        return $this->driver;
    }

    public function backend(): string
    {
        return 's3';
    }

    public function requiresEndpoint(): bool
    {
        return $this->requiresEndpoint;
    }

    public function isS3Backend(): bool
    {
        return true;
    }

    public function defaultRegion(): ?string
    {
        return $this->defaultRegion;
    }

    public function repositoryUrl(BackupRepository $repository): string
    {
        $endpoint = $repository->endpoint;
        $bucket = $repository->bucket;
        $path = $repository->path;

        if ($endpoint === null || $endpoint === '') {
            return "s3:{$bucket}".($path !== '' ? "/{$path}" : '');
        }

        return "s3:{$endpoint}/{$bucket}".($path !== '' ? "/{$path}" : '');
    }

    public function environment(BackupRepository $repository): array
    {
        $destination = $repository->destination;

        $env = [];

        if ($destination->access_key !== null && $destination->access_key !== '') {
            $env['AWS_ACCESS_KEY_ID'] = $destination->access_key;
        }

        if ($destination->secret_key !== null && $destination->secret_key !== '') {
            $env['AWS_SECRET_ACCESS_KEY'] = $destination->secret_key;
        }

        // Use the pinned region from the repository, not the destination
        $region = $repository->region;
        if ($region === null || $region === '') {
            $region = $this->defaultRegion();
        }

        if ($region !== null && $region !== '') {
            $env['AWS_DEFAULT_REGION'] = $region;
        }

        return $env;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function badgeColor(): string
    {
        return $this->badgeColor;
    }
}
