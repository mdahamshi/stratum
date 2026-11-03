<?php

namespace App\Livewire\Concerns;

use App\Enums\RestoreStatus;
use App\Models\Application;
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
    public function composeArtifactsFor(Restore $restore): array
    {
        if (! $this->composeDirRestored($restore)) {
            return [];
        }

        return app(ComposeBundleBuilder::class)->describe($restore->backup);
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

        $resolved = ApplicationNaming::resolve($server->getKey(), ApplicationNaming::factsFor($applications));
        $stacks = $resolved['stacks'] ?? [];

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

    private function composeDirRestored(Restore $restore): bool
    {
        $composeDir = rtrim(app(ComposeBundleBuilder::class)->composeStagingDir($restore->backup), '/');

        if (is_null($restore->include_paths)) {
            return $restore->restore_persistent === true;
        }

        foreach ($restore->include_paths as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            $root = rtrim($path, '/');

            if ($composeDir === $root || str_starts_with($composeDir, $root.'/')) {
                return true;
            }
        }

        return false;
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
        if (! $restore->restore_persistent) {
            return collect();
        }

        $restoredPaths = $this->restoredHostPathsFor($restore);

        $serverId = $restore->server_id ?? $this->selectedServer?->id;

        if ($serverId === null) {
            return collect();
        }

        $applications = Application::where('server_id', $serverId)->whereNotNull('image')->whereNotNull('runtime_env')->whereRaw("runtime_env::text != '[]'")->with('storageItems')->get();

        return $applications
            ->filter(function (Application $app) use ($restoredPaths): bool {
                foreach ($app->storageItems as $storageItem) {
                    if ($storageItem->host_path !== null && RestoreRelaunchCommandBuilder::pathIsRestored($storageItem->host_path, $restoredPaths)) {
                        return true;
                    }
                }

                return false;
            })
            ->values();
    }

    public function downloadCompose(int $restoreId, string $project, string $filename): StreamedResponse
    {
        $restore = $this->authorizeDownload($restoreId);
        abort_unless($this->composeDirRestored($restore), 403);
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
        abort_unless($this->composeDirRestored($restore), 403);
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
