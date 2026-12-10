<?php

namespace App\Services\Verification;

use App\Enums\DataNature;
use App\Enums\RestoreTestSubjectKind;
use App\Models\Application;
use App\Models\ComposeStack;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Support\StratumOwnedContainer;
use Illuminate\Support\Collection;

/**
 * Selects the subject application(s) for a verified restore test.
 *
 * Returns every application that owns at least one storage item with a
 * non-null docker_volume_name whose latest classification has
 * data_nature PERSISTENT, deduplicated by application, ordered by the
 * application's largest such item's size_bytes descending (unmeasured
 * items count as 0).
 *
 * When no application matches, falls back to a one-item collection of the
 * server's first application with a non-null image.
 */
class RestoreTestSubjectSelector
{
    /**
     * @return Collection<int, Application>
     */
    public function select(Server $server): Collection
    {
        $storageItems = StorageItem::where('server_id', $server->getKey())
            ->whereNotNull('docker_volume_name')
            ->whereHas('application')
            ->with(['application', 'classifications' => function ($query) {
                $query->latest('created_at');
            }])
            ->get();

        /** @var array<int, Application> $matched */
        $matched = [];
        /** @var array<int, int> $largestSize */
        $largestSize = [];

        foreach ($storageItems as $item) {
            $latestClassification = $item->classifications->sortByDesc('id')->first();

            if ($latestClassification === null) {
                continue;
            }

            if ($latestClassification->data_nature !== DataNature::PERSISTENT) {
                continue;
            }

            $application = $item->application;

            if ($application === null) {
                continue;
            }

            if ($this->isStratumOwned($application)) {
                continue;
            }

            $applicationId = $application->getKey();
            $size = $item->size_bytes ?? 0;

            if (! array_key_exists($applicationId, $largestSize)) {
                $matched[$applicationId] = $application;
                $largestSize[$applicationId] = $size;
            } elseif ($size > $largestSize[$applicationId]) {
                $largestSize[$applicationId] = $size;
            }
        }

        if ($matched === []) {
            $fallback = $server->applications()
                ->whereNotNull('image')
                ->get()
                ->first(fn (Application $application): bool => ! $this->isStratumOwned($application));

            return $fallback !== null ? collect([$fallback]) : collect();
        }

        $entries = [];

        foreach ($matched as $applicationId => $application) {
            $entries[] = [
                'application' => $application,
                'size' => $largestSize[$applicationId],
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            return $b['size'] <=> $a['size'];
        });

        return collect(array_map(static fn (array $entry): Application => $entry['application'], $entries));
    }

    /**
     * @return Collection<int, RestoreTestSubject>
     */
    public function selectUnits(Server $server): Collection
    {
        $server->loadMissing('applications');

        $fullApplicationLabels = ApplicationNaming::projectLabels(
            $server->getKey(),
            ApplicationNaming::factsFor($server->applications),
        );

        $storageItems = StorageItem::where('server_id', $server->getKey())
            ->whereNotNull('docker_volume_name')
            ->whereHas('application')
            ->with(['application', 'classifications' => function ($query) {
                $query->latest('created_at');
            }])
            ->get();

        /** @var array<int, Application> $matched */
        $matched = [];
        /** @var array<int, int> $largestSize */
        $largestSize = [];

        foreach ($storageItems as $item) {
            $latestClassification = $item->classifications->sortByDesc('id')->first();

            if ($latestClassification === null) {
                continue;
            }

            if ($latestClassification->data_nature !== DataNature::PERSISTENT) {
                continue;
            }

            $application = $item->application;

            if ($application === null) {
                continue;
            }

            if ($application->backup_excluded_at !== null) {
                continue;
            }

            if ($this->isStratumOwned($application)) {
                continue;
            }

            $applicationId = $application->getKey();
            $size = $item->size_bytes ?? 0;

            if (! array_key_exists($applicationId, $largestSize)) {
                $matched[$applicationId] = $application;
                $largestSize[$applicationId] = $size;
            } elseif ($size > $largestSize[$applicationId]) {
                $largestSize[$applicationId] = $size;
            }
        }

        if ($matched === []) {
            return $this->fallbackUnit($server);
        }

        $composeStacks = ComposeStack::where('server_id', $server->getKey())
            ->get()
            ->keyBy(fn (ComposeStack $stack): string => ComposeStack::keyFor($stack->compose_project, $stack->compose_working_dir));

        /** @var array<string, array{key: string, isStack: bool, composeProject: ?string, applications: array<int, Application>, size: int, hasImage: bool, stack: ?ComposeStack}> $groups */
        $groups = [];

        foreach ($matched as $applicationId => $application) {
            if ($application->compose_project !== null) {
                $key = ComposeStack::keyFor($application->compose_project, $application->compose_working_dir);
                $isStack = true;
            } else {
                $key = 'app-'.$applicationId;
                $isStack = false;
            }

            if (! array_key_exists($key, $groups)) {
                $groups[$key] = [
                    'key' => $key,
                    'isStack' => $isStack,
                    'composeProject' => $application->compose_project,
                    'applications' => [],
                    'size' => 0,
                    'hasImage' => false,
                    'stack' => $isStack ? ($composeStacks->get($key) instanceof ComposeStack ? $composeStacks->get($key) : null) : null,
                ];
            }

            $groups[$key]['applications'][] = $application;

            if ($largestSize[$applicationId] > $groups[$key]['size']) {
                $groups[$key]['size'] = $largestSize[$applicationId];
            }

            if ($application->image !== null) {
                $groups[$key]['hasImage'] = true;
            }
        }

        $subjects = [];

        foreach ($groups as $group) {
            if ($group['isStack']) {
                $stack = $group['stack'];

                if ($stack !== null && $stack->excluded_at !== null) {
                    continue;
                }

                if (! $group['hasImage']) {
                    continue;
                }

                // Expand the Stack group to every non-archived server application
                // sharing the same (compose_project, compose_working_dir). The
                // matched PERSISTENT applications still drive size/ranking; only
                // the subject's application set grows here.
                $expandedApplications = $server->applications
                    ->filter(function (Application $application) use ($group): bool {
                        if ($application->archived_at !== null) {
                            return false;
                        }

                        if ($this->isStratumOwned($application)) {
                            return false;
                        }

                        if ($application->compose_project !== $group['composeProject']) {
                            return false;
                        }

                        return ComposeStack::keyFor(
                            (string) $application->compose_project,
                            $application->compose_working_dir,
                        ) === $group['key'];
                    })
                    ->values();

                if ($expandedApplications->isEmpty()) {
                    $expandedApplications = collect($group['applications']);
                }

                // Get the computed stack label from ApplicationNaming (same as server Applications page),
                // computed from the server's full application set (not just the matched subset).
                $computedLabel = $fullApplicationLabels[$group['composeProject']] ?? '';

                $displayName = ($stack !== null && $stack->name_override !== null && $stack->name_override !== '')
                    ? $stack->name_override
                    : ($computedLabel ?: ($group['composeProject'] ?? ''));

                $subjects[] = new RestoreTestSubject(
                    kind: RestoreTestSubjectKind::Stack,
                    key: $group['key'],
                    displayName: $displayName,
                    applications: collect($expandedApplications->all()),
                    size: $group['size'],
                );
            } else {
                $application = $group['applications'][0];

                $subjects[] = new RestoreTestSubject(
                    kind: RestoreTestSubjectKind::Application,
                    key: $group['key'],
                    displayName: $application->displayName(),
                    applications: collect($group['applications']),
                    size: $group['size'],
                );
            }
        }

        if ($subjects === []) {
            return $this->fallbackUnit($server);
        }

        usort($subjects, static function (RestoreTestSubject $a, RestoreTestSubject $b): int {
            return $b->size <=> $a->size;
        });

        return collect($subjects);
    }

    /**
     * @return Collection<int, RestoreTestSubject>
     */
    private function fallbackUnit(Server $server): Collection
    {
        $excludedStackKeys = ComposeStack::where('server_id', $server->getKey())
            ->whereNotNull('excluded_at')
            ->get()
            ->map(fn (ComposeStack $stack): string => ComposeStack::keyFor($stack->compose_project, $stack->compose_working_dir))
            ->all();

        $fallback = $server->applications()
            ->whereNotNull('image')
            ->whereNull('backup_excluded_at')
            ->orderBy('id')
            ->get()
            ->first(function (Application $application) use ($excludedStackKeys): bool {
                if ($this->isStratumOwned($application)) {
                    return false;
                }

                if ($application->compose_project === null) {
                    return true;
                }

                $key = ComposeStack::keyFor($application->compose_project, $application->compose_working_dir);

                return ! in_array($key, $excludedStackKeys, true);
            });

        if ($fallback === null) {
            return collect();
        }

        return collect([new RestoreTestSubject(
            kind: RestoreTestSubjectKind::Application,
            key: 'app-'.$fallback->getKey(),
            displayName: $fallback->displayName(),
            applications: collect([$fallback]),
            size: 0,
        )]);
    }

    /**
     * Whether the application row represents Stratum's own transient machinery.
     *
     * Pre-fix discovery could record verification/restore-test containers as
     * Applications; those rows must never become restore-test subjects.
     */
    private function isStratumOwned(Application $application): bool
    {
        $labels = is_array($application->metadata['labels'] ?? null) ? $application->metadata['labels'] : [];

        return StratumOwnedContainer::isOwned($labels, (string) $application->container_name, $application->compose_project);
    }
}
