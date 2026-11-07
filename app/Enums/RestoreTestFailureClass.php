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
        };
    }

    public function isRetryable(): bool
    {
        return match ($this) {
            self::Connect, self::ImagePrepare, self::ContainerCreate => true,
            default => false,
        };
    }
}
