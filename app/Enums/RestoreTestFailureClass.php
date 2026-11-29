<?php

namespace App\Enums;

enum RestoreTestFailureClass: string
{
    case Connect = 'connect';
    case Restore = 'restore';
    case ImagePrepare = 'image_prepare';
    case ContainerCreate = 'container_create';
    case ContainerStart = 'container_start';
    case Readiness = 'readiness';
    case Verification = 'verification';
    case ComposeStage = 'compose_stage';
    case ComposeUp = 'compose_up';
    case DbBoot = 'db_boot';
    case StackReadiness = 'stack_readiness';
    case OfflineBoot = 'offline_boot';
    case ServiceExited = 'service_exited';

    public function label(): string
    {
        return match ($this) {
            self::Connect => 'Infrastructure error',
            self::Restore => 'Restore failure',
            self::ImagePrepare => 'Image preparation error',
            self::ContainerCreate => 'Docker execution error',
            self::ContainerStart => 'Container startup failure',
            self::Readiness => 'Readiness failure',
            self::Verification => 'Restore verification failure',
            self::ComposeStage => 'Compose staging error',
            self::ComposeUp => 'Stack startup failure',
            self::DbBoot => 'Database startup failure',
            self::StackReadiness => 'Stack readiness failure',
            self::OfflineBoot => 'Boot-time network dependency',
            self::ServiceExited => 'Service exited',
        };
    }

    public function hint(): string
    {
        return match ($this) {
            self::Connect => 'Check the SSH connection, credentials, and network reachability to the target host, then retry.',
            self::Restore => 'Inspect the restic restore logs and repository integrity, then retry the restore.',
            self::ImagePrepare => 'Verify the container image name and registry credentials, then retry.',
            self::ContainerCreate => 'Inspect Docker daemon health and available resources, then retry.',
            self::ContainerStart => 'Review the container logs and startup command, then fix and retry.',
            self::Readiness => 'Check the image HEALTHCHECK command and the application startup timing, then retry.',
            self::Verification => 'Review the verification steps and retry the restore test.',
            self::ComposeStage => 'Inspect the captured compose files and the scratch staging path, then retry.',
            self::ComposeUp => 'Inspect the stack launch logs and Docker daemon health, then retry.',
            self::DbBoot => 'Inspect the database service logs and the restored data volume, then retry.',
            self::StackReadiness => 'Review the unhealthy service logs and its healthcheck, then retry.',
            self::OfflineBoot => 'A service installs packages from the network at boot; the isolated restore network blocks this. Bake the packages into the image or drop the boot-time install, then retry.',
            self::ServiceExited => 'Review the exited service logs and its startup command, then fix and retry.',
        };
    }

    public function isRetryable(): bool
    {
        return match ($this) {
            self::Connect, self::ImagePrepare, self::ContainerCreate, self::ComposeStage, self::ComposeUp => true,
            default => false,
        };
    }
}
