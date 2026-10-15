<?php

namespace App\Services\Restore;

/**
 * Internal seam for executing restic commands.
 *
 * This interface isolates the ControlPlaneResticBrowser from the concrete
 * Symfony Process implementation, allowing tests to provide canned runners
 * without spawning real processes.
 */
interface ResticProcessRunner
{
    /**
     * Run a restic command with the given arguments and environment.
     *
     * @param  list<string>  $args  Arguments to pass to restic (e.g. ['--no-lock', '-r', 'repo', 'ls', 'snap-id', '/path', '--json'])
     * @param  array<string, string>  $env  Environment variables (credentials, PATH, etc.)
     * @param  int  $timeoutSeconds  Hard timeout in seconds
     * @return ResticProcessResult Exit code, stdout, stderr, and timed-out flag
     */
    public function run(array $args, array $env, int $timeoutSeconds): ResticProcessResult;
}
