<?php

namespace App\Services\StorageDiscovery;

use App\Models\Application;
use App\Services\Backup\DatabaseContainerDetector;
use Illuminate\Support\Collection;

/**
 * Application and stack naming precedence.
 *
 * Compose containers are grouped by `com.docker.compose.project` plus
 * `com.docker.compose.project.working_dir` (the grouping key uses a NUL
 * separator: `project\0working_dir`).
 *
 * Auxiliary services are excluded from the stack-base candidate set:
 * redis, valkey, keydb, memcached, guacd, kubectl, meilisearch,
 * postgres, postgresql, mysql, mariadb, nginx, caddy, traefik,
 * rabbitmq, elasticsearch, minio, and any image matched by
 * DatabaseContainerDetector::imageBaseMatchesDatabase().
 *
 * For each compose group, the stack base is chosen from app facts (non-aux)
 * using the following precedence:
 *   1. A readable compose service — non-empty, not a generic role
 *      (app, web, server, worker, backend, frontend, api, scheduler,
 *      queue, cron, daemon, sidecar), and not machine-generated.
 *   2. The sanitized `org.opencontainers.image.title` (lowercased,
 *      non-alphanumerics → hyphen, trimmed, max 40 chars, not a generic role).
 *   3. The image slug; if the slug ends with `-<service>`, that suffix is
 *      stripped to yield the candidate.
 *
 * If multiple candidates exist, their longest common hyphen-separated prefix
 * becomes the stack base. If no common prefix, the highest-precedence
 * source wins (service > title > slug), tie-broken by lowest container_name.
 * If the group has no app facts, the fallback is the slug of the fact with
 * the lowest container_name.
 *
 * The stack label is `<base>-<word>`. Each app label appends the compose
 * service segment when it differs from the base (after stripping a
 * `<base>-` prefix from the service name). If the segment is empty or
 * case-insensitively equals the base, the app label equals the stack label.
 *
 * Standalone containers (no compose project) use `org.opencontainers.image.title`
 * if available and sanitized, otherwise the slug as the base. The label is
 * `<base>-<word>`.
 *
 * The stable word is drawn from `config('application_naming.words')` via
 * `crc32('serverId:key') % count` where the key is the compose project for
 * a group and the container name for a standalone container, so the word is
 * stable across discovery runs.
 */
class ApplicationNaming
{
    /**
     * Map each Application to the naming facts consumed by resolve().
     *
     * @param  Collection<int, Application>  $applications
     * @return list<array{
     *     container_name: string,
     *     slug: string,
     *     image: string,
     *     image_title: string|null,
     *     compose_project: string|null,
     *     compose_working_dir: string|null,
     *     compose_service: string|null
     * }>
     */
    public static function factsFor(Collection $applications): array
    {
        $facts = [];

        foreach ($applications as $application) {
            $labels = is_array($application->metadata ?? null)
                ? ($application->metadata['labels'] ?? [])
                : [];

            if (! is_array($labels)) {
                $labels = [];
            }

            $composeService = $labels['com.docker.compose.service'] ?? null;
            $imageTitle = $labels['org.opencontainers.image.title'] ?? null;

            $facts[] = [
                'container_name' => (string) $application->container_name,
                'slug' => (string) $application->slug,
                'image' => (string) $application->image,
                'image_title' => $imageTitle !== null ? (string) $imageTitle : null,
                'compose_project' => $application->compose_project !== null
                    ? (string) $application->compose_project
                    : null,
                'compose_working_dir' => $application->compose_working_dir !== null
                    ? (string) $application->compose_working_dir
                    : null,
                'compose_service' => $composeService !== null ? (string) $composeService : null,
            ];
        }

        return $facts;
    }

    /**
     * Resolve deterministic application and stack labels.
     *
     * @param  array<int|string, array<string, mixed>>  $facts
     * @return array{
     *     labels: array<string, string>,
     *     stacks: array<string, string>,
     *     defaults: array<string, string>
     * }
     */
    public static function resolve(int $serverId, array $facts): array
    {
        $labels = [];
        $stacks = [];
        $defaults = [];

        // Normalize to a list of facts (supports both list and assoc input).
        $factList = array_values($facts);

        // Group compose facts by project + NUL + working_dir.
        $groups = [];
        $standalone = [];

        foreach ($factList as $fact) {
            $composeProject = $fact['compose_project'] ?? null;

            if ($composeProject === null || $composeProject === '') {
                $standalone[] = $fact;

                continue;
            }

            $workingDir = $fact['compose_working_dir'] ?? '';
            $groupKey = $composeProject."\0".$workingDir;

            $groups[$groupKey]['project'] = $composeProject;
            $groups[$groupKey]['working_dir'] = $workingDir;
            $groups[$groupKey]['facts'][] = $fact;
        }

        $words = array_values(array_map('strval', (array) config('application_naming.words', [])));

        // Resolve each compose group into a stack label.
        foreach ($groups as $groupKey => $group) {
            $composeProject = (string) $group['project'];
            $groupFacts = $group['facts'];

            $auxiliaryServices = [
                'redis', 'valkey', 'keydb', 'memcached', 'guacd', 'kubectl',
                'meilisearch', 'postgres', 'postgresql', 'mysql', 'mariadb',
                'nginx', 'caddy', 'traefik', 'rabbitmq', 'elasticsearch', 'minio',
            ];

            // App facts are those not treated as auxiliary.
            $appFacts = [];

            foreach ($groupFacts as $fact) {
                $service = (string) ($fact['compose_service'] ?? '');
                $slug = (string) ($fact['slug'] ?? '');
                $identity = $service !== '' ? $service : $slug;

                $isAuxiliary = in_array(strtolower($identity), $auxiliaryServices, true)
                    || DatabaseContainerDetector::imageBaseMatchesDatabase((string) ($fact['image'] ?? ''));

                if (! $isAuxiliary) {
                    $appFacts[] = $fact;
                }
            }

            if ($appFacts !== []) {
                $candidates = [];

                foreach ($appFacts as $fact) {
                    $service = (string) ($fact['compose_service'] ?? '');
                    $slug = (string) ($fact['slug'] ?? '');
                    $imageTitle = self::sanitizeTitle($fact['image_title'] ?? null);

                    $serviceIsReadable = $service !== ''
                        && ! in_array(strtolower($service), self::genericRoles(), true)
                        && ! self::looksMachineGenerated($service);

                    if ($serviceIsReadable) {
                        $candidate = $service;
                        $source = 'service';
                    } elseif ($imageTitle !== null) {
                        $candidate = $imageTitle;
                        $source = 'title';
                    } else {
                        $candidate = $slug;
                        $source = 'slug';

                        if ($service !== '' && str_ends_with($slug, '-'.$service)) {
                            $remainder = substr($slug, 0, -(strlen($service) + 1));

                            if ($remainder !== '') {
                                $candidate = $remainder;
                            }
                        }

                        if ($candidate === '' && $service !== '') {
                            $candidate = $service;
                        }
                    }

                    $candidates[] = ['fact' => $fact, 'candidate' => $candidate, 'source' => $source];
                }

                $candidateStrings = array_map(static fn (array $candidate): string => (string) $candidate['candidate'], $candidates);
                $prefix = self::longestCommonHyphenPrefix($candidateStrings);

                if ($prefix === '') {
                    // Source priority: service > title > slug (lowest container_name).
                    $serviceCandidates = array_filter($candidates, static fn (array $c): bool => $c['source'] === 'service');
                    if ($serviceCandidates !== []) {
                        usort($serviceCandidates, static fn (array $a, array $b): int => strcmp(
                            (string) ($a['fact']['container_name'] ?? ''),
                            (string) ($b['fact']['container_name'] ?? ''),
                        ));
                        $stackBase = $serviceCandidates[0]['candidate'];
                    } else {
                        $titleCandidates = array_filter($candidates, static fn (array $c): bool => $c['source'] === 'title');
                        if ($titleCandidates !== []) {
                            usort($titleCandidates, static fn (array $a, array $b): int => strcmp(
                                (string) ($a['fact']['container_name'] ?? ''),
                                (string) ($b['fact']['container_name'] ?? ''),
                            ));
                            $stackBase = $titleCandidates[0]['candidate'];
                        } else {
                            // Lowest container_name among app facts.
                            usort($candidates, static fn (array $a, array $b): int => strcmp(
                                (string) ($a['fact']['container_name'] ?? ''),
                                (string) ($b['fact']['container_name'] ?? ''),
                            ));

                            $stackBase = $candidates[0]['candidate'];
                        }
                    }
                } else {
                    $stackBase = $prefix;
                }
            } else {
                // No app facts: keep the current fallback (slug of fact with lowest container_name).
                $sorted = $groupFacts;
                usort($sorted, static fn (array $a, array $b): int => strcmp(
                    (string) ($a['container_name'] ?? ''),
                    (string) ($b['container_name'] ?? ''),
                ));

                $stackBase = (string) ($sorted[0]['slug'] ?? '');
            }

            $word = self::wordFor($serverId, $composeProject, $words);
            $stackLabel = $stackBase.'-'.$word;

            $stacks[$groupKey] = $stackLabel;

            // App labels for each fact in the group.
            foreach ($groupFacts as $fact) {
                $containerName = (string) ($fact['container_name'] ?? '');
                $slug = (string) ($fact['slug'] ?? '');
                $composeService = (string) ($fact['compose_service'] ?? '');

                $segment = $composeService;

                if ($segment !== '' && str_starts_with($segment, $stackBase.'-')) {
                    $segment = substr($segment, strlen($stackBase) + 1);
                }

                if ($segment === '' || strcasecmp($segment, $stackBase) === 0) {
                    $labels[$containerName] = $stackLabel;
                    $defaults[$containerName] = $stackBase;
                } else {
                    $labels[$containerName] = $stackLabel.'-'.$segment;
                    $defaults[$containerName] = $stackBase.'-'.$segment;
                }
            }
        }

        // Standalone facts.
        foreach ($standalone as $fact) {
            $containerName = (string) ($fact['container_name'] ?? '');
            $slug = (string) ($fact['slug'] ?? '');
            $imageTitle = self::sanitizeTitle($fact['image_title'] ?? null);

            $word = self::wordFor($serverId, $containerName, $words);
            $labels[$containerName] = ($imageTitle ?? $slug).'-'.$word;
            $defaults[$containerName] = $imageTitle ?? $slug;
        }

        return [
            'labels' => $labels,
            'stacks' => $stacks,
            'defaults' => $defaults,
        ];
    }

    /**
     * Stack labels keyed by raw compose project (the part before the NUL separator).
     *
     * @param  array<int|string, array<string, mixed>>  $facts
     * @return array<string, string>
     */
    public static function projectLabels(int $serverId, array $facts): array
    {
        $stacks = self::resolve($serverId, $facts)['stacks'];

        $labels = [];

        foreach ($stacks as $key => $label) {
            $rawProject = strstr((string) $key, "\0", true);

            if ($rawProject === false) {
                $rawProject = (string) $key;
            }

            $labels[$rawProject] = (string) $label;
        }

        return $labels;
    }

    /**
     * Get the defaults map (editable base names without the word suffix) for the given facts.
     *
     * @param  array<int|string, array<string, mixed>>  $facts
     * @return array<string, string>
     */
    public static function defaultsFor(int $serverId, array $facts): array
    {
        return self::resolve($serverId, $facts)['defaults'];
    }

    /**
     * @return list<string>
     */
    private static function genericRoles(): array
    {
        return [
            'app', 'web', 'server', 'worker', 'backend', 'frontend', 'api',
            'scheduler', 'queue', 'cron', 'daemon', 'sidecar',
        ];
    }

    private static function sanitizeTitle(mixed $title): ?string
    {
        if (! is_string($title)) {
            return null;
        }

        $slug = strtolower($title);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        $slug = substr($slug, 0, 40);
        $slug = rtrim($slug, '-');

        if ($slug === '' || in_array($slug, self::genericRoles(), true)) {
            return null;
        }

        return $slug;
    }

    private static function looksMachineGenerated(string $value): bool
    {
        return preg_match('/(?<![a-z0-9])[a-z0-9]{12,}(?![a-z0-9])/', strtolower($value)) === 1
            && preg_match('/[0-9]/', $value) === 1;
    }

    /**
     * @param  list<string>  $words
     */
    private static function wordFor(int $serverId, string $key, array $words): string
    {
        $count = count($words);

        if ($count === 0) {
            return '';
        }

        $hash = crc32($serverId.':'.$key);

        // crc32 returns unsigned on 64-bit but may be signed; normalize.
        $hash = $hash & 0xFFFFFFFF;

        return (string) $words[$hash % $count];
    }

    /**
     * @param  list<string>  $candidates
     */
    private static function longestCommonHyphenPrefix(array $candidates): string
    {
        if ($candidates === []) {
            return '';
        }

        $tokenLists = array_map(
            static fn (string $candidate): array => explode('-', $candidate),
            $candidates,
        );

        $minCount = min(array_map('count', $tokenLists));
        $common = [];

        for ($i = 0; $i < $minCount; $i++) {
            $token = $tokenLists[0][$i];

            foreach ($tokenLists as $tokens) {
                if (! isset($tokens[$i]) || $tokens[$i] !== $token) {
                    return implode('-', $common);
                }
            }

            $common[] = $token;
        }

        return implode('-', $common);
    }
}
