<?php

namespace App\Services\Verification;

use App\Models\Application;
use App\Models\Backup;
use App\Models\StorageItem;
use Illuminate\Support\Collection;

final class StackVerificationIncludeBuilder
{
    /**
     * @param  Collection<int, Application>  $subjectApplications
     * @param  Collection<int, StorageItem>  $storageItems
     * @param  list<string>  $snapshotPaths
     * @return list<string>
     */
    public function build(
        Backup $backup,
        Collection $subjectApplications,
        Collection $storageItems,
        array $snapshotPaths,
        string $projectName,
        string $workingDir,
        string $targetPath,
    ): array {
        $includes = [];

        // (a) storage-item includes whose host_path equals a snapshot path.
        foreach ($storageItems as $storageItem) {
            if (in_array($storageItem->host_path, $snapshotPaths, true)) {
                $includes[] = $storageItem->host_path;
            }
        }
        $includes = array_values(array_unique($includes));

        // (b) manifest compose-file includes scoped to the subject project and
        // working dir whose manifest path lies under a snapshot root.
        $manifestComposeFiles = $backup->manifest['compose_files'] ?? [];

        $normalizedSubjectWorkingDir = $workingDir;

        foreach ($manifestComposeFiles as $entry) {
            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }

            $entryProject = $entry['project'] ?? null;
            if ($entryProject === null) {
                $entryProject = '';
            }
            if ($entryProject !== $projectName) {
                continue;
            }

            $entryWorkingDir = $entry['working_dir'] ?? null;
            if ($entryWorkingDir === null) {
                $entryWorkingDir = '';
            }
            $entryWorkingDir = (string) $entryWorkingDir;

            if ($normalizedSubjectWorkingDir !== '') {
                if ($entryWorkingDir !== (string) $normalizedSubjectWorkingDir) {
                    continue;
                }
            }

            foreach ($entry['files'] ?? [] as $manifestPath) {
                $manifestPath = (string) $manifestPath;
                if ($this->pathUnderSnapshotRoot($manifestPath, $snapshotPaths)) {
                    if (! in_array($manifestPath, $includes, true)) {
                        $includes[] = $manifestPath;
                    }
                }
            }
        }

        // (c) db-dump includes for services whose volume is NOT restored.
        $manifestDbDumps = $backup->manifest['db_dumps'] ?? [];
        foreach ($manifestDbDumps as $dbDump) {
            if (($dbDump['status'] ?? '') !== 'ok') {
                continue;
            }
            $dumpPath = $dbDump['dump_path'] ?? '';
            if ($dumpPath === '') {
                continue;
            }
            if (! $this->pathUnderSnapshotRoot($dumpPath, $snapshotPaths)) {
                continue;
            }
            $service = $dbDump['service'] ?? '';
            if ($service === '') {
                continue;
            }
            $subjectApp = $subjectApplications->first(
                fn (Application $app): bool => ($app->compose_service ?? '') === $service
            );
            if ($subjectApp === null) {
                continue;
            }
            if (! VolumeRestoredRule::isRestored($subjectApp, $storageItems, $snapshotPaths)) {
                if (! in_array($dumpPath, $includes, true)) {
                    $includes[] = $dumpPath;
                }
            }
        }

        return array_values(array_unique($includes));
    }

    /**
     * @param  list<string>  $snapshotPaths
     */
    private function pathUnderSnapshotRoot(string $path, array $snapshotPaths): bool
    {
        $normalizedPath = rtrim($path, '/');

        foreach ($snapshotPaths as $root) {
            if ($root === '') {
                continue;
            }

            $normalizedRoot = rtrim($root, '/');

            if ($normalizedPath === $normalizedRoot) {
                return true;
            }

            if ($normalizedRoot !== '' && str_starts_with($normalizedPath, $normalizedRoot.'/')) {
                return true;
            }
        }

        return false;
    }
}
