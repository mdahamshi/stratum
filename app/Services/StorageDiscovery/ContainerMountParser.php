<?php

namespace App\Services\StorageDiscovery;

/**
 * Parses `docker inspect --format '{{json .}}'` output into normalized container
 * records used by StorageDiscoveryService.
 *
 * Docker prints one minified JSON document per line (one per container). Only
 * the discovery-relevant subset is kept: the container name, image, image id,
 * image labels, the mount list, and the runtime environment. Storage discovery
 * records facts; it makes no judgment about which mount matters or what any of
 * them contain.
 *
 * The container inspect carries the resolved image id (top-level `Image`) but
 * not that image's registry digests. `image_digest` is therefore always null
 * here; ImageDigestResolver fills it in with one batched `docker image inspect`.
 *
 * A normalized mount captures how Docker actually represents the attachment:
 *   - volume mount   -> Type "volume", Name (named volume), Source (host
 *                       /var/lib/docker/volumes/... dir), Destination (in-container path)
 *   - bind mount     -> Type "bind", Source (host path), Destination (in-container path)
 *   - tmpfs mount    -> Type "tmpfs", Destination only; there is no host-side path
 */
class ContainerMountParser
{
    /**
     * @return list<array{
     *   container_name: string,
     *   image: string,
     *   image_id: string|null,
     *   image_digest: string|null,
     *   slug: string,
     *   labels: array<string, string>,
     *   mounts: list<array{type: string, name: string, source: string, destination: string}>,
     *   env: list<string>
     * }>
     */
    public static function parse(string $rawInspectOutput): array
    {
        $containers = [];

        foreach (preg_split('/\r?\n/', trim($rawInspectOutput)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $data = json_decode($line, true);

            if (! is_array($data)) {
                continue;
            }

            $config = is_array($data['Config'] ?? null) ? $data['Config'] : [];
            $image = (string) ($config['Image'] ?? '');
            $imageId = is_string($data['Image'] ?? null) && $data['Image'] !== '' ? $data['Image'] : null;
            $labels = self::normalizeLabels($config['Labels'] ?? []);
            $containerName = ltrim((string) ($data['Name'] ?? ''), '/');
            $env = self::normalizeEnv($config['Env'] ?? []);

            $mounts = [];

            foreach ($data['Mounts'] ?? [] as $mount) {
                if (! is_array($mount)) {
                    continue;
                }

                $mounts[] = [
                    'type' => strtolower((string) ($mount['Type'] ?? '')),
                    'name' => (string) ($mount['Name'] ?? ''),
                    'source' => (string) ($mount['Source'] ?? ''),
                    'destination' => (string) ($mount['Destination'] ?? ''),
                ];
            }

            $containers[] = [
                'container_name' => $containerName,
                'image' => $image,
                'image_id' => $imageId,
                'image_digest' => null,
                'slug' => self::imageSlug($image),
                'labels' => $labels,
                'mounts' => $mounts,
                'env' => $env,
            ];
        }

        return $containers;
    }

    /**
     * Derive an application slug from a container image reference.
     *
     * Drops the registry path and tag or digest, leaving the repository
     * basename: `postgres:16-alpine` -> `postgres`, `lscr.io/linuxserver/jellyfin:latest` ->
     * `jellyfin`, `ghcr.io/immich-app/immich-server:release` -> `immich-server`,
     * `redis@sha256:...` -> `redis`.
     */
    public static function imageSlug(string $image): string
    {
        $repository = preg_split('/[:@]/', $image, 2)[0] ?? '';
        $segments = explode('/', $repository);

        return (string) end($segments);
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeLabels(mixed $labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        $normalized = [];

        foreach ($labels as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = (string) $value;
            }
        }

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function normalizeEnv(mixed $env): array
    {
        if (! is_array($env)) {
            return [];
        }

        return array_values(array_filter($env, 'is_string'));
    }
}
