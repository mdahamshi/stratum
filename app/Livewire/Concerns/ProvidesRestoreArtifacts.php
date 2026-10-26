<?php

namespace App\Livewire\Concerns;

use App\Enums\RestoreStatus;
use App\Models\Restore;
use App\Services\Restore\ComposeBundleBuilder;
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
        abort_unless($restore->backup?->destination?->user_id === Auth::id(), 403);
        abort_unless($restore->status === RestoreStatus::COMPLETED, 403);

        return $restore;
    }
}
