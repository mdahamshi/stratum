<?php

namespace App\Services\Verification;

/**
 * Scopes manifest compose file entries to a specific project and working directory.
 *
 * This class centralizes the logic for filtering manifest compose entries that was
 * previously duplicated in StackVerificationIncludeBuilder and StackVerificationProjectInputs.
 */
final class ManifestComposeScope
{
    /**
     * Return the first matching failed entry's non-empty string 'reason', or null.
     *
     * @param  list<array{project?: string|null, working_dir?: string|null, files: list<string>, status?: string, reason?: mixed}>  $manifestComposeFiles
     */
    public function failedCaptureReason(array $manifestComposeFiles, string $projectName, ?string $workingDir): ?string
    {
        $normalizedSubjectWorkingDir = $workingDir === null ? '' : $workingDir;

        foreach ($manifestComposeFiles as $entry) {
            // Only failed entries qualify - missing status defaults to 'ok'
            $status = $entry['status'] ?? 'ok';
            if ($status !== 'failed') {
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

            // When the subject working dir is empty, accept all of the project's entries.
            if ($normalizedSubjectWorkingDir !== '') {
                if ($entryWorkingDir !== (string) $normalizedSubjectWorkingDir) {
                    continue;
                }
            }

            $reason = $entry['reason'] ?? null;
            if (is_string($reason) && $reason !== '') {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Scope manifest compose entries to the subject project and working dir.
     *
     * @param  list<array{project?: string|null, working_dir?: string|null, files: list<string>, status?: string}>  $manifestComposeFiles
     * @return list<array{project?: string|null, working_dir?: string|null, files: list<string>, status: string}>
     */
    public function scope(array $manifestComposeFiles, string $projectName, ?string $workingDir): array
    {
        $scoped = [];
        $normalizedSubjectWorkingDir = $workingDir === null ? '' : $workingDir;

        foreach ($manifestComposeFiles as $entry) {
            // Skip failed entries - missing status defaults to 'ok'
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

            // Treat null and '' as equal for working dirs.
            $entryWorkingDir = (string) $entryWorkingDir;

            // When the subject working dir is empty, accept all of the project's entries.
            if ($normalizedSubjectWorkingDir !== '') {
                if ($entryWorkingDir !== (string) $normalizedSubjectWorkingDir) {
                    continue;
                }
            }

            // Ensure status is always present in returned entries (missing defaults to 'ok')
            $scoped[] = array_merge($entry, ['status' => $status]);
        }

        return $scoped;
    }
}
