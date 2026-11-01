<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;

final class B2DriverDefinition implements BackupDriverDefinition
{
    public function __construct(
        private readonly BackupDriver $driver,
        bool $requiresEndpoint,
        ?string $defaultRegion,
        private readonly string $label,
        private readonly string $badgeColor,
    ) {
        // B2's restic behavior is fixed: no endpoint, no default region.
        unset($requiresEndpoint, $defaultRegion);
    }

    public function driver(): BackupDriver
    {
        return $this->driver;
    }

    public function backend(): string
    {
        return 'b2';
    }

    public function requiresEndpoint(): bool
    {
        return false;
    }

    public function isS3Backend(): bool
    {
        return false;
    }

    public function defaultRegion(): ?string
    {
        return null;
    }

    public function repositoryUrl(BackupDestination $destination, ?string $path = null): string
    {
        $bucket = $destination->bucket;
        $path = $path ?? $destination->repository ?? '';

        return "b2:{$bucket}:".($path !== '' ? $path : '');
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
            $env['B2_ACCOUNT_ID'] = $destination->access_key;
        }

        if ($destination->secret_key !== null && $destination->secret_key !== '') {
            $env['B2_ACCOUNT_KEY'] = $destination->secret_key;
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
