<?php

namespace App\Services\Backup\Drivers;

use App\Enums\BackupDriver;
use App\Models\BackupDestination;

interface BackupDriverDefinition
{
    public function driver(): BackupDriver;

    public function backend(): string;

    public function requiresEndpoint(): bool;

    public function isS3Backend(): bool;

    public function defaultRegion(): ?string;

    public function repositoryUrl(BackupDestination $destination, ?string $path = null): string;

    /**
     * @return array<string, string>
     */
    public function environment(BackupDestination $destination): array;

    public function label(): string;

    public function badgeColor(): string;
}
