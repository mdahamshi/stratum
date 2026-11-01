<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;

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

    public function repositoryUrl(BackupDestination $destination, ?string $path = null): string
    {
        $endpoint = $destination->endpoint;
        $bucket = $destination->bucket;
        $path = $path ?? $destination->repository ?? '';

        if ($endpoint === null || $endpoint === '') {
            return "s3:{$bucket}".($path !== '' ? "/{$path}" : '');
        }

        return "s3:{$endpoint}/{$bucket}".($path !== '' ? "/{$path}" : '');
    }

    public function environment(BackupDestination $destination): array
    {
        $env = [
            'RESTIC_REPOSITORY' => $this->repositoryUrl($destination),
        ];

        if ($destination->repository_password !== null && $destination->repository_password !== '') {
            $env['RESTIC_PASSWORD'] = $destination->repository_password;
        }

        if ($destination->access_key !== null && $destination->access_key !== '') {
            $env['AWS_ACCESS_KEY_ID'] = $destination->access_key;
        }

        if ($destination->secret_key !== null && $destination->secret_key !== '') {
            $env['AWS_SECRET_ACCESS_KEY'] = $destination->secret_key;
        }

        $region = $destination->region;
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
