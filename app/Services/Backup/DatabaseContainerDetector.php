<?php

namespace App\Services\Backup;

use App\Services\StorageDiscovery\ContainerMountParser;

/**
 * Detects database containers by parsing `docker inspect --format '{{json .}}'` output.
 *
 * Pure parsing — no I/O, no executor calls. Fixture-tested against real docker output.
 *
 * The container ID is read from each inspect record's own `Id` field, never from a
 * positional match against a separate `docker ps` listing: the two commands are not
 * guaranteed to describe the same set in the same order (a container that exits between
 * the two calls makes docker skip that record), and a wrong ID here means the dump
 * sidecar joins the wrong network namespace.
 */
class DatabaseContainerDetector
{
    /**
     * Detect databases from docker inspect output.
     *
     * @return list<array{
     *     container_name: string,
     *     container_id: string,
     *     slug: string,
     *     engine: 'postgres'|'mysql'|'mariadb',
     *     image_base: string,
     *     env: array<string, string>,
     *     network_mode: string|null,
     *     service: string,
     *     compose_project: string,
     * }>
     */
    public static function detect(string $inspectOutput): array
    {
        if (trim($inspectOutput) === '') {
            return [];
        }

        /** @var list<array{
         *     container_name: string,
         *     image: string,
         *     slug: string,
         *     labels: array<string, string>,
         *     mounts: list<array{type: string, name: string, source: string, destination: string}>
         * }> $containers
         */
        $containers = ContainerMountParser::parse($inspectOutput);
        $databases = [];

        foreach ($containers as $container) {
            $engine = self::detectEngine($container['image']);

            if ($engine === null) {
                continue;
            }

            /** @var array<string, string> $env */
            $env = self::normalizeEnv($container['labels']);

            // Extract actual container env + id from inspect (not labels)
            $meta = self::extractContainerMeta($inspectOutput, $container['container_name']);

            // Read compose labels from the already-parsed label map
            $service = $container['labels']['com.docker.compose.service'] ?? '';
            $composeProject = $container['labels']['com.docker.compose.project'] ?? '';

            $databases[] = [
                'container_name' => $container['container_name'],
                'container_id' => $meta['id'],
                'slug' => $container['slug'],
                'engine' => $engine,
                'image_base' => $engine,
                'env' => array_merge($env, $meta['env']),
                'network_mode' => $meta['env']['network_mode'] ?? null,
                'service' => $service,
                'compose_project' => $composeProject,
            ];
        }

        return $databases;
    }

    /**
     * Check if an image slug matches a known database base (postgres/mysql/mariadb).
     * This is the single source of truth for database base detection.
     */
    public static function imageBaseMatchesDatabase(string $image): bool
    {
        return self::engineFor($image) !== null;
    }

    /**
     * Detect database engine from image name.
     *
     * This is the single public engine detector; private detectEngine() delegates to it.
     *
     * @return 'postgres'|'mysql'|'mariadb'|null
     */
    public static function engineFor(string $image): ?string
    {
        $slug = ContainerMountParser::imageSlug($image);

        return match (true) {
            str_starts_with($slug, 'postgres') => 'postgres',
            str_starts_with($slug, 'mysql') => 'mysql',
            str_starts_with($slug, 'mariadb') => 'mariadb',
            default => null,
        };
    }

    /**
     * @deprecated Use engineFor() instead. Kept for internal compatibility.
     *
     * @return 'postgres'|'mysql'|'mariadb'|null
     */
    private static function detectEngine(string $image): ?string
    {
        return self::engineFor($image);
    }

    /**
     * Normalize Docker labels to env-like array.
     *
     * @param  array<string, string>  $labels
     * @return array<string, string>
     */
    private static function normalizeEnv(array $labels): array
    {
        $env = [];

        foreach ($labels as $key => $value) {
            $env[strtolower($key)] = (string) $value;
        }

        return $env;
    }

    /**
     * Extract the container env and ID from docker inspect output for one container.
     *
     * @return array{env: array<string, string>, id: string}
     */
    private static function extractContainerMeta(string $inspectOutput, string $containerName): array
    {
        foreach (preg_split('/\r?\n/', trim($inspectOutput)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $data = json_decode($line, true);

            if (! is_array($data)) {
                continue;
            }

            $name = ltrim((string) ($data['Name'] ?? ''), '/');

            if ($name !== $containerName) {
                continue;
            }

            $config = $data['Config'] ?? [];
            $hostConfig = $data['HostConfig'] ?? [];
            /** @var array<string, string> $env */
            $env = [];

            foreach ($config['Env'] ?? [] as $entry) {
                if (str_contains($entry, '=')) {
                    [$key, $value] = explode('=', $entry, 2);
                    $env[$key] = $value;
                }
            }

            $env['network_mode'] = $hostConfig['NetworkMode'] ?? 'bridge';

            return [
                'env' => $env,
                'id' => (string) ($data['Id'] ?? ''),
            ];
        }

        return ['env' => [], 'id' => ''];
    }

    /**
     * Derive database connection credentials from container env.
     *
     * Returns null if credentials cannot be derived (e.g. no env vars).
     *
     * @param  array{container_name: string, container_id: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $detectedDb
     * @return array{user: string, database: string, password: string, host: string}|null
     */
    public static function deriveCredentials(array $detectedDb): ?array
    {
        /** @var array<string, string> $env */
        $env = $detectedDb['env'];
        $engine = $detectedDb['engine'];
        $containerName = $detectedDb['container_name'];

        return match ($engine) {
            'postgres' => self::derivePostgresCredentials($env, $containerName),
            'mysql', 'mariadb' => self::deriveMysqlCredentials($env, $containerName),
        };
    }

    /**
     * Derive PostgreSQL credentials from env.
     *
     * Expected env: POSTGRES_USER, POSTGRES_DB, POSTGRES_PASSWORD
     * Fallbacks: user=postgres, database=container_name
     *
     * @param  array<string, string>  $env
     * @return array{user: string, database: string, password: string, host: string}|null
     */
    private static function derivePostgresCredentials(array $env, string $containerName): ?array
    {
        $user = $env['POSTGRES_USER'] ?? 'postgres';
        $database = $env['POSTGRES_DB'] ?? $containerName;
        $password = $env['POSTGRES_PASSWORD'] ?? '';

        if ($password === '') {
            return null;
        }

        return [
            'user' => $user,
            'database' => $database,
            'password' => $password,
            'host' => $containerName,
        ];
    }

    /**
     * Derive MySQL/MariaDB credentials from env.
     *
     * Expected env: MYSQL_USER, MYSQL_DATABASE, MYSQL_PASSWORD (or MYSQL_ROOT_PASSWORD)
     * Fallbacks: user=root (if root password available), database=container_name
     *
     * @param  array<string, string>  $env
     * @return array{user: string, database: string, password: string, host: string}|null
     */
    private static function deriveMysqlCredentials(array $env, string $containerName): ?array
    {
        $password = $env['MYSQL_PASSWORD'] ?? $env['MYSQL_ROOT_PASSWORD'] ?? '';
        $user = $env['MYSQL_USER'] ?? ($env['MYSQL_ROOT_PASSWORD'] !== '' ? 'root' : '');

        if ($password === '' || $user === '') {
            return null;
        }

        $database = $env['MYSQL_DATABASE'] ?? $containerName;

        return [
            'user' => $user,
            'database' => $database,
            'password' => $password,
            'host' => $containerName,
        ];
    }
}
