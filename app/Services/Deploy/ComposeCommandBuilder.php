<?php

namespace App\Services\Deploy;

use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;
use RuntimeException;

/**
 * Pure builder for docker compose commands executed inside the helper container.
 *
 * All dynamic values are shell-quoted. The builder has no I/O and no config
 * reads — every parameter is passed in explicitly so the same function can be
 * used for up, exec, logs, etc. without leaking configuration coupling.
 *
 * @phpstan-import-type Project from \App\Contracts\StackDatabaseBooterInterface
 */
final class ComposeCommandBuilder
{
    /**
     * Build the docker run command that invokes docker compose.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<array{key: string, destination: string}>,
     *     databases: list<array{service: string, engine: string, dump_source: string, dump_mount: string}>,
     *     verification?: bool,
     * }  $project  One element of DeploymentPlanner::build()['projects'] (extends Project with an optional verification flag)
     * @param  string  $args  The docker compose subcommand and its arguments (e.g. "up -d db", "exec -T db pg_isready -U user -d db").
     * @param  bool  $detached  If true, run the helper container in detached mode with --name.
     * @param  string  $containerName  Required when $detached is true; the container name for `docker run -d --name`.
     * @return string The full docker run command, ready to execute via ServerExecutor.
     *
     * @throws RuntimeException If $detached is true but $containerName is empty.
     */
    public function build(array $project, string $args, bool $detached = false, string $containerName = '', bool $verification = false): string
    {
        if ($detached && $containerName === '') {
            throw new RuntimeException('containerName is required when detached mode is enabled');
        }

        $slug = $project['slug'];
        $deployPath = $project['deploy_path'];
        $composeDir = $project['compose_dir'];
        $files = $project['files'];
        $env = $project['env'];
        $volumes = $project['volumes'];
        $databases = $project['databases'];
        $verification = $verification || (bool) ($project['verification'] ?? false);

        // Base docker run command
        $helperImage = config('deploy.compose_helper_image');
        $runMode = $detached
            ? '-d --name '.ShellQuote::quote($containerName).' --label '.StratumOwnedContainer::MANAGED_LABEL.'=deploy'
            : '--rm';

        $cmd = "docker run {$runMode} ";
        $cmd .= '-v /var/run/docker.sock:/var/run/docker.sock ';
        $cmd .= '-v '.ShellQuote::quote($deployPath).':'.ShellQuote::quote($deployPath).' ';
        $cmd .= '-w '.ShellQuote::quote($composeDir).' ';
        $cmd .= ShellQuote::quote($helperImage).' ';
        $cmd .= 'docker compose ';
        $cmd .= '--project-directory '.ShellQuote::quote($composeDir).' ';
        $cmd .= '-p '.ShellQuote::quote($slug).' ';

        // Compose files in order
        foreach ($files as $file) {
            $cmd .= '-f '.ShellQuote::quote($file['destination']).' ';
        }

        // Override file if project has volumes or databases
        if ($volumes !== [] || $databases !== [] || $verification) {
            $overridePath = $deployPath.'/docker-compose.override.yml';
            $cmd .= '-f '.ShellQuote::quote($overridePath).' ';
        }

        // Env file if present
        if ($env !== null) {
            $cmd .= '--env-file '.ShellQuote::quote($env['destination']).' ';
        }

        // The actual compose subcommand
        $cmd .= $args;

        return $cmd;
    }
}
