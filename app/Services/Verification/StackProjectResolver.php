<?php

namespace App\Services\Verification;

use App\Models\Application;
use Illuminate\Support\Collection;

/**
 * Resolves the stack verification project name and working dir once.
 *
 * Project name: first non-empty application compose_project, otherwise the first
 * manifest compose entry whose project is non-null, non-empty and not 'unknown',
 * otherwise 'project'. Working dir: first non-empty application compose_working_dir,
 * otherwise the first manifest entry for the resolved project with a non-empty
 * working_dir, otherwise empty string.
 */
final class StackProjectResolver
{
    /**
     * @param  Collection<int, Application>  $applications
     * @param  list<array{project?: string|null, working_dir?: string|null, files: list<string>, status: string}>  $manifestComposeFiles
     * @return array{projectName: string, workingDir: string}
     */
    public function resolve(Collection $applications, array $manifestComposeFiles): array
    {
        $projectName = '';

        foreach ($applications as $application) {
            if ($application->compose_project !== null && $application->compose_project !== '') {
                $projectName = $application->compose_project;

                break;
            }
        }

        if ($projectName === '') {
            foreach ($manifestComposeFiles as $entry) {
                $project = $entry['project'] ?? null;

                if ($project !== null && $project !== '' && $project !== 'unknown') {
                    $projectName = $project;

                    break;
                }
            }
        }

        if ($projectName === '') {
            $projectName = 'project';
        }

        $workingDir = '';

        foreach ($applications as $application) {
            if ($application->compose_working_dir !== null && $application->compose_working_dir !== '') {
                $workingDir = $application->compose_working_dir;

                break;
            }
        }

        if ($workingDir === '') {
            foreach ($manifestComposeFiles as $entry) {
                $entryProject = $entry['project'] ?? null;

                if ($entryProject === null) {
                    $entryProject = '';
                }

                if ($entryProject !== $projectName) {
                    continue;
                }

                $workingDir = $entry['working_dir'] ?? '';

                if ($workingDir !== '') {
                    break;
                }
            }
        }

        return [
            'projectName' => $projectName,
            'workingDir' => $workingDir,
        ];
    }
}
