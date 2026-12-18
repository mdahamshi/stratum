<?php

namespace App\Livewire\Concerns;

use App\Enums\RestoreStatus;
use App\Models\Application;
use App\Models\ComposeStack;
use App\Models\Restore;
use App\Services\Restore\ComposeBundleBuilder;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Support\RestoreRelaunchCommandBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-ignore trait.unused
 */
trait ProvidesRestoreArtifacts
{
    /**
     * @var array{paths: list<string>, apps: Collection<int, Application>}|null
     */
    private ?array $relaunchDataContext = null;

    private ?int $relaunchDataContextRestoreId = null;

    public function composeArtifactsFor(Restore $restore): array
    {
        return app(ComposeBundleBuilder::class)->coveredComposeEntries($restore);
    }

    /**
     * Persisted compose bundle warnings for the restore, decoded from the
     * compose_warnings column (or [] when absent).
     *
     * @return list<array{project: string, warnings: list<string>}>
     */
    public function composeWarningsFor(Restore $restore): array
    {
        $raw = $restore->compose_warnings;

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values($decoded) : [];
        }

        return is_array($raw) ? array_values($raw) : [];
    }

    /**
     * Stack labels keyed by raw compose project for the restore's backup server.
     *
     * @return array<string, string>
     */
    public function composeProjectLabelsFor(Restore $restore): array
    {
        $backup = $restore->backup;

        if ($backup === null) {
            return [];
        }

        $server = $backup->server;

        if ($server === null) {
            return [];
        }

        $server->loadMissing('applications');

        $applications = $server->applications;

        if (! $applications instanceof Collection || $applications->isEmpty()) {
            return [];
        }

        return ApplicationNaming::projectLabels($server->getKey(), ApplicationNaming::factsFor($applications));
    }

    public function restoredHostPathsFor(Restore $restore): array
    {
        if (! $restore->restore_persistent) {
            return [];
        }

        if (! is_null($restore->include_paths)) {
            if (is_array($restore->include_paths)) {
                return array_values(array_filter($restore->include_paths, fn ($path): bool => is_string($path) && $path !== ''));
            }

            return [];
        }

        $backup = $restore->backup;

        if ($backup === null) {
            return [];
        }

        // Load plan and items if needed
        $plan = $backup->plan;
        if ($plan === null) {
            return [];
        }

        $result = [];
        $items = $plan->items()->where('included', true)->with('storageItem')->get();
        foreach ($items as $item) {
            if (isset($item->storageItem) && $item->storageItem->host_path !== null) {
                $result[] = $item->storageItem->host_path;
            }
        }

        return $result;
    }

    /**
     * Applications that can be relaunched for the given restore.
     *
     * @return Collection<int, Application>
     */
    public function relaunchApplicationsFor(Restore $restore): Collection
    {
        return $this->relaunchDataContextFor($restore)['apps'];
    }

    /**
     * @return array{paths: list<string>, apps: Collection<int, Application>}
     */
    private function relaunchDataContextFor(Restore $restore): array
    {
        $restoreId = $restore->getKey();

        if ($this->relaunchDataContext !== null && $this->relaunchDataContextRestoreId === $restoreId) {
            return $this->relaunchDataContext;
        }

        if (! $restore->restore_persistent) {
            $this->relaunchDataContext = ['paths' => [], 'apps' => collect()];
            $this->relaunchDataContextRestoreId = $restoreId;

            return $this->relaunchDataContext;
        }

        $restoredPaths = $this->restoredHostPathsFor($restore);
        $serverId = $restore->server_id ?? $this->selectedServer?->id;

        if ($serverId === null) {
            $this->relaunchDataContext = ['paths' => $restoredPaths, 'apps' => collect()];
            $this->relaunchDataContextRestoreId = $restoreId;

            return $this->relaunchDataContext;
        }

        $applications = Application::where('server_id', $serverId)
            ->whereNotNull('image')
            ->whereNotNull('runtime_env')
            ->whereRaw("runtime_env::text != '[]'")
            ->with('storageItems')
            ->get();

        $coveredApplications = $applications
            ->filter(fn (Application $app): bool => $this->applicationIsCoveredForRelaunch($app, $restoredPaths))
            ->values();

        $this->relaunchDataContext = [
            'paths' => $restoredPaths,
            'apps' => $coveredApplications,
        ];
        $this->relaunchDataContextRestoreId = $restoreId;

        return $this->relaunchDataContext;
    }

    /**
     * Stack relaunch entries for restored stacks that have at least one covered application.
     *
     * @return list<array{project: string, working_dir: string, label: string, command: string, files: list<string>, has_env: bool}>
     */
    public function stackRelaunchEntriesFor(Restore $restore): array
    {
        if (! $restore->restore_persistent || $restore->target_path === null || $restore->target_path === '') {
            return [];
        }

        $coveredApplications = $this->relaunchDataContextFor($restore)['apps'];

        if ($coveredApplications->isEmpty()) {
            return [];
        }

        $labels = $this->composeProjectLabelsFor($restore);
        $builder = app(RestoreRelaunchCommandBuilder::class);
        $entries = [];

        foreach (app(ComposeBundleBuilder::class)->coveredComposeEntries($restore) as $entry) {
            $project = (string) $entry['project'];
            $workingDir = (string) $entry['working_dir'];
            $files = array_values(array_filter($entry['files'] ?? [], fn (mixed $file): bool => is_string($file)));
            $hasEnv = (bool) $entry['has_env'];

            $hasCoveredApplication = $coveredApplications->contains(function (Application $app) use ($project, $workingDir): bool {
                return ComposeStack::keyFor((string) ($app->compose_project ?? ''), $app->compose_working_dir)
                    === ComposeStack::keyFor($project, $workingDir);
            });

            if (! $hasCoveredApplication) {
                continue;
            }

            $entries[] = [
                'project' => $project,
                'working_dir' => $workingDir,
                'label' => $labels[$project] ?? 'unknown-compose-project',
                'command' => $builder->buildStackCommand($project, $files, $hasEnv),
                'files' => $files,
                'has_env' => $hasEnv,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<string>  $restoredPaths
     */
    private function applicationIsCoveredForRelaunch(Application $app, array $restoredPaths): bool
    {
        if ($app->image === null) {
            return false;
        }

        $runtimeEnv = $app->runtime_env;
        if (! is_array($runtimeEnv) || $runtimeEnv === []) {
            return false;
        }

        foreach ($app->storageItems as $storageItem) {
            if ($storageItem->host_path !== null && RestoreRelaunchCommandBuilder::pathIsRestored($storageItem->host_path, $restoredPaths)) {
                return true;
            }
        }

        return false;
    }

    public function downloadCompose(int $restoreId, string $project, string $filename): StreamedResponse
    {
        $restore = $this->authorizeDownload($restoreId);
        $coveredProjects = array_column(app(ComposeBundleBuilder::class)->coveredComposeEntries($restore), 'project');
        abort_unless(in_array($project, $coveredProjects, true), 403);
        $entries = app(ComposeBundleBuilder::class)->build($restore);
        foreach ($entries as $entry) {
            if (($entry['project'] ?? '') !== $project) {
                continue;
            }
            foreach (($entry['files'] ?? []) as $file) {
                if (($file['name'] ?? '') === $filename) {
                    $yaml = (string) $file['yaml'];

                    return response()->streamDownload(
                        function () use ($yaml): void {
                            echo $yaml;
                        },
                        $project.'-'.$filename,
                        ['Content-Type' => 'text/yaml'],
                    );
                }
            }
        }
        abort(404);
    }

    public function downloadEnv(int $restoreId, string $project): StreamedResponse
    {
        $restore = $this->authorizeDownload($restoreId);
        $coveredProjects = array_column(app(ComposeBundleBuilder::class)->coveredComposeEntries($restore), 'project');
        abort_unless(in_array($project, $coveredProjects, true), 403);
        $entries = app(ComposeBundleBuilder::class)->build($restore);
        foreach ($entries as $entry) {
            if (($entry['project'] ?? '') !== $project) {
                continue;
            }
            if (($entry['env'] ?? null) !== null) {
                $env = (string) $entry['env'];

                return response()->streamDownload(
                    function () use ($env): void {
                        echo $env;
                    },
                    $project.'.env',
                    ['Content-Type' => 'text/plain'],
                );
            }
        }
        abort(404);
    }

    public function authorizeDownload(int $restoreId): Restore
    {
        $restore = Restore::findOrFail($restoreId);
        abort_unless($restore->backup?->repository?->destination?->user_id === Auth::id(), 403);
        abort_unless($restore->status === RestoreStatus::COMPLETED, 403);

        return $restore;
    }
}
