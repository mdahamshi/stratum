<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;
use App\Models\BackupRepository;
use App\Services\Backup\Drivers\Concerns\BuildsDriverEnvironment;

final class B2DriverDefinition implements BackupDriverDefinition
{
    use BuildsDriverEnvironment;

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

    public function repositoryUrl(BackupRepository $repository): string
    {
        $bucket = $repository->bucket;
        $path = $repository->path;

        return "b2:{$bucket}:".($path !== '' ? $path : '');
    }

    public function environment(BackupRepository $repository): array
    {
        $destination = $repository->destination;

        return $this->buildEnvironment([
            'B2_ACCOUNT_ID' => $destination->access_key,
            'B2_ACCOUNT_KEY' => $destination->secret_key,
        ]);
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
