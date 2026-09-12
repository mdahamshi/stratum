<?php

namespace App\Enums;

/**
 * How Docker attached a mount, exactly as `docker inspect` reports it (`Type`).
 *
 * The raw attachment fact, distinct from `StorageItem.is_tmpfs` — the boolean
 * is MountTypeDetector's decision and also fires for a bind mount of a host
 * tmpfs (e.g. `/dev/shm`). The persisted value keys the sizing strategy:
 * bind → `du`, volume → `docker system df -v`, tmpfs → unsized
 * (architecture.md §"Storage sizing: bind mounts vs. named volumes").
 */
enum MountType: string
{
    case BIND = 'bind';
    case VOLUME = 'volume';
    case TMPFS = 'tmpfs';

    public function label(): string
    {
        return match ($this) {
            self::BIND => 'Bind',
            self::VOLUME => 'Volume',
            self::TMPFS => 'Tmpfs',
        };
    }
}
