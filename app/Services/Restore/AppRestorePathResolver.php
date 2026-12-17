<?php

namespace App\Services\Restore;

use App\Models\Application;
use App\Models\Backup;
use App\Models\StorageItem;

final class AppRestorePathResolver
{
    /**
     * Derive the backup-manifest paths that belong to a single application.
     *
     * Pure: reads only the backup manifest array and Eloquent relations.
     *
     * @return list<string>
     */
    public function resolve(Backup $backup, Application $application): array
    {
        $manifest = is_array($backup->manifest) ? $backup->manifest : [];

        $snapshotPaths = $this->stringList($manifest['snapshot_paths'] ?? []);
        $snapshotPathLookup = [];
        foreach ($snapshotPaths as $snapshotPath) {
            $snapshotPathLookup[rtrim($snapshotPath, '/')] = true;
        }

        $paths = [];

        // 1. Volumes: StorageItem rows for this app whose host_path is in the snapshot.
        $storageItems = StorageItem::query()
            ->where('application_id', $application->getKey())
            ->whereNotNull('host_path')
            ->get(['host_path']);

        foreach ($storageItems as $storageItem) {
            $hostPath = $storageItem->host_path;
            if (! is_string($hostPath) || $hostPath === '') {
                continue;
            }

            if (isset($snapshotPathLookup[rtrim($hostPath, '/')])) {
                $paths[] = $hostPath;
            }
        }

        // 2. Compose files: matching project + working_dir, skipping failed entries.
        $composeFiles = $this->arrayList($manifest['compose_files'] ?? []);
        $appProject = (string) ($application->compose_project ?? '');
        $appWorkingDir = (string) ($application->compose_working_dir ?? '');

        foreach ($composeFiles as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $status = $entry['status'] ?? 'ok';
            if ($status === 'failed') {
                continue;
            }

            $entryProject = (string) ($entry['project'] ?? 'unknown');
            $entryWorkingDir = (string) ($entry['working_dir'] ?? '');

            if ($entryProject !== $appProject) {
                continue;
            }

            if ($entryWorkingDir !== $appWorkingDir) {
                continue;
            }

            $files = $this->stringList($entry['files'] ?? []);
            foreach ($files as $file) {
                if ($file !== '') {
                    $paths[] = $file;
                }
            }
        }

        // 3. Database dumps: matching compose_project, ok status, non-empty dump_path.
        $dbDumps = $this->arrayList($manifest['db_dumps'] ?? []);

        foreach ($dbDumps as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entryProject = (string) ($entry['compose_project'] ?? '');
            if ($entryProject !== $appProject) {
                continue;
            }

            if (($entry['status'] ?? null) !== 'ok') {
                continue;
            }

            $dumpPath = $entry['dump_path'] ?? null;
            if (! is_string($dumpPath) || $dumpPath === '') {
                continue;
            }

            $paths[] = $dumpPath;
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    /**
     * @return list<mixed>
     */
    private function arrayList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values($value);
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
