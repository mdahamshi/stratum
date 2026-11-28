<?php

namespace App\Support;

/**
 * Identifies containers Stratum itself created for verification, restore tests,
 * restic sidecars, and database dumps.
 *
 * Those containers must never be discovered as applications, captured as backup
 * image references, or treated as database dump subjects: they are transient
 * machinery, not host workloads. Ownership is proven either by the explicit
 * `com.stratum.managed` label (preferred, because it survives any name change)
 * or by the run-scoped name/project prefixes Stratum has always used.
 */
final class StratumOwnedContainer
{
    /** The label key marking a container as Stratum-managed. */
    public const MANAGED_LABEL = 'com.stratum.managed';

    /** The label key carrying the run id of a Stratum run. */
    public const RUN_LABEL = 'com.stratum.run';

    /** Container names Stratum assigns to its own short-lived containers. */
    private const NAME_PREFIXES = [
        'stratum-verify-',
        'stratum-restore-test-',
        'stratum-restic-',
        'stratum-dump-',
        'stratum-deploy-',
        'stratum-import-',
    ];

    /** Compose project prefix used by the verification stack. */
    private const COMPOSE_PROJECT_PREFIX = 'stratum-verify-';

    /**
     * Split a list of parsed containers into host workloads and Stratum-owned
     * machinery, preserving input order in both partitions.
     *
     * @template T of array<string, mixed>
     *
     * @param  array<int, T>  $containers
     * @return array{workloads: list<T>, owned: list<T>}
     */
    public static function partition(array $containers): array
    {
        $isOwned = static function (array $container): bool {
            $labels = is_array($container['labels'] ?? null) ? $container['labels'] : [];
            $composeProject = $labels['com.docker.compose.project'] ?? null;
            $containerName = is_string($container['container_name'] ?? null) ? $container['container_name'] : '';

            return self::isOwned($labels, $containerName, is_string($composeProject) ? $composeProject : null);
        };

        return [
            'workloads' => array_values(array_filter($containers, static fn (array $container): bool => ! $isOwned($container))),
            'owned' => array_values(array_filter($containers, $isOwned)),
        ];
    }

    /**
     * @param  array<string, mixed>  $labels  Container labels keyed by label name.
     */
    public static function isOwned(array $labels, string $containerName, ?string $composeProject): bool
    {
        $managed = $labels[self::MANAGED_LABEL] ?? null;

        if ($managed !== null && $managed !== '') {
            return true;
        }

        foreach (self::NAME_PREFIXES as $prefix) {
            if (str_starts_with($containerName, $prefix)) {
                return true;
            }
        }

        return $composeProject !== null
            && $composeProject !== ''
            && str_starts_with($composeProject, self::COMPOSE_PROJECT_PREFIX);
    }
}
