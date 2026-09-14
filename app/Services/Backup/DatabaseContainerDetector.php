<?php

namespace App\Services\Backup;

use App\Services\StorageDiscovery\ContainerMountParser;

/**
 * Detects database containers by parsing docker ps and docker inspect output.
 *
 * Pure parsing — no I/O, no executor calls. Fixture-tested against real docker output.
 */
class DatabaseContainerDetector
{
    /**
     * @return list<array{
     *     container_name: string,
     *     slug: string,
     *     engine: 'postgres'|'mysql'|'mariadb',
     *     image_base: string,
     *     env: array<string, string>,
     *     network_mode: string|null,
     * }>
     */
    public static function detect(string $psOutput, string $inspectOutput): array
    {
        /** @var list<string> $containerIds */
        $containerIds = array_filter(preg_split('/\r?\n/', trim($psOutput)) ?: []);

        if (empty($containerIds)) {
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

            // Extract actual container env from inspect (not labels)
            $containerEnv = self::extractContainerEnv($inspectOutput, $container['container_name']);

            $databases[] = [
                'container_name' => $container['container_name'],
                'slug' => $container['slug'],
                'engine' => $engine,
                'image_base' => $engine,
                'env' => array_merge($env, $containerEnv),
                'network_mode' => $containerEnv['network_mode'] ?? null,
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
        return self::detectEngine($image) !== null;
    }

    /**
     * Detect database engine from image name.
     *
     * @return 'postgres'|'mysql'|'mariadb'|null
     */
    private static function detectEngine(string $image): ?string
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
     * Extract container environment variables from docker inspect output.
     *
     * Parses the raw inspect JSON for a specific container to get Config.Env.
     *
     * @return array<string, string>
     */
    private static function extractContainerEnv(string $inspectOutput, string $containerName): array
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

            return $env;
        }

        return [];
    }

    /**
     * Derive database connection credentials from container env.
     *
     * Returns null if credentials cannot be derived (e.g. no env vars, custom network).
     *
     * @param  array{container_name: string, slug: string, engine: 'postgres'|'mysql'|'mariadb', image_base: string, env: array<string, string>, network_mode: string|null}  $detectedDb
     * @return array{user: string, database: string, password: string, host: string}|null
     */
    public static function deriveCredentials(array $detectedDb): ?array
    {
        /** @var array<string, string> $env */
        $env = $detectedDb['env'];
        $engine = $detectedDb['engine'];
        $containerName = $detectedDb['container_name'];

        // Check if container is on a non-default network (we can't reach it by name)
        $networkMode = $env['network_mode'] ?? 'bridge';
        if ($networkMode !== 'bridge' && $networkMode !== 'host' && $networkMode !== 'default') {
            return null;
        }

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
