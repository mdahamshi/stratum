<?php

namespace App\Services\StorageDiscovery;

/**
 * Maps a bind-mount host path back to the Docker named volume it lives in.
 *
 * A compose file can bind-mount a named volume's directory directly
 * (`/var/lib/docker/volumes/<name>:/container/dest`) instead of using the
 * volume by name. Docker reports that mount as `Type: "bind"`, so the sizing
 * branch would normally reach for `du` — but the path is root-owned Docker
 * internals, exactly like a real volume mount. Only the exact volume root and
 * its `_data` directory are root-locked volume roots; anything deeper is a
 * subpath whose size is not the whole volume and stays unresolved.
 *
 * The returned name is the key into the once-per-run `docker system df -v`
 * map (the same key `StorageItem.docker_volume_name` uses for named volumes).
 */
final class DockerVolumePath
{
    private const PREFIX = '/var/lib/docker/volumes/';

    /**
     * Volume name for a path at the volume root or its `_data` directory,
     * null for every other path (including deeper subpaths and paths outside
     * Docker's volume storage).
     */
    public static function volumeName(?string $hostPath): ?string
    {
        if ($hostPath === null) {
            return null;
        }

        $path = str_ends_with($hostPath, '/') ? substr($hostPath, 0, -1) : $hostPath;

        if (! str_starts_with($path, self::PREFIX)) {
            return null;
        }

        $segments = explode('/', substr($path, strlen(self::PREFIX)));
        $name = $segments[0];

        if ($name === '') {
            return null;
        }

        $remaining = array_slice($segments, 1);

        if ($remaining !== [] && $remaining !== ['_data']) {
            return null;
        }

        return $name;
    }

    /**
     * Volume name hint for any path under the Docker volumes prefix, including
     * deeper subpaths. Returns the first segment after the prefix, or null if
     * the path is outside the prefix or the first segment is empty.
     */
    public static function hintVolumeName(?string $hostPath): ?string
    {
        if ($hostPath === null) {
            return null;
        }

        $path = str_ends_with($hostPath, '/') ? substr($hostPath, 0, -1) : $hostPath;

        if (! str_starts_with($path, self::PREFIX)) {
            return null;
        }

        $segments = explode('/', substr($path, strlen(self::PREFIX)));
        $name = $segments[0];

        if ($name === '') {
            return null;
        }

        return $name;
    }
}
