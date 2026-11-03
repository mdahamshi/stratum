<?php

namespace App\Services\StorageDiscovery;

use App\Models\Application;
use App\Services\Backup\DatabaseContainerDetector;
use Illuminate\Support\Collection;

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

            $facts[] = [
                'container_name' => (string) $application->container_name,
                'slug' => (string) $application->slug,
                'image' => (string) $application->image,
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
     *     stacks: array<string, string>
     * }
     */
    public static function resolve(int $serverId, array $facts): array
    {
        $labels = [];
        $stacks = [];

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

            $nonDbFacts = array_values(array_filter(
                $groupFacts,
                static fn (array $fact): bool => ! DatabaseContainerDetector::imageBaseMatchesDatabase(
                    (string) ($fact['image'] ?? '')
                ),
            ));

            if ($nonDbFacts !== []) {
                $candidates = [];

                foreach ($nonDbFacts as $fact) {
                    $service = (string) ($fact['compose_service'] ?? '');
                    $slug = (string) ($fact['slug'] ?? '');
                    $candidate = $slug;

                    if ($service !== '' && str_ends_with($slug, '-'.$service)) {
                        $remainder = substr($slug, 0, -(strlen($service) + 1));

                        if ($remainder !== '') {
                            $candidate = $remainder;
                        }
                    }

                    $candidates[] = ['fact' => $fact, 'candidate' => $candidate];
                }

                $candidateStrings = array_map(static fn (array $candidate): string => (string) $candidate['candidate'], $candidates);
                $prefix = self::longestCommonHyphenPrefix($candidateStrings);

                if ($prefix === '') {
                    // Lowest container_name among non-db facts.
                    usort($candidates, static fn (array $a, array $b): int => strcmp(
                        (string) ($a['fact']['container_name'] ?? ''),
                        (string) ($b['fact']['container_name'] ?? ''),
                    ));

                    $stackBase = $candidates[0]['candidate'];
                } else {
                    $stackBase = $prefix;
                }
            } else {
                // No non-database fact: use slug of fact with lowest container_name.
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

                if ($composeService !== '') {
                    $segment = $composeService;
                } else {
                    $segment = $slug;
                }

                if (strcasecmp($segment, $stackBase) !== 0) {
                    $labels[$containerName] = $stackLabel.'-'.$segment;
                } else {
                    $labels[$containerName] = $stackLabel;
                }
            }
        }

        // Standalone facts.
        foreach ($standalone as $fact) {
            $containerName = (string) ($fact['container_name'] ?? '');
            $slug = (string) ($fact['slug'] ?? '');

            $word = self::wordFor($serverId, $containerName, $words);
            $labels[$containerName] = $slug.'-'.$word;
        }

        return [
            'labels' => $labels,
            'stacks' => $stacks,
        ];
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
