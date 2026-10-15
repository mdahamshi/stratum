<?php

namespace App\Services\Restore;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Concrete ResticProcessRunner using Symfony Process.
 *
 * Executes the local restic binary with the provided arguments and environment.
 * Credentials are passed via Process::setEnv() only — never via argv.
 */
final class SymfonyResticProcessRunner implements ResticProcessRunner
{
    public function __construct(
        private readonly string $resticBinary = 'restic',
    ) {}

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $env
     */
    public function run(array $args, array $env, int $timeoutSeconds): ResticProcessResult
    {
        $command = array_merge([$this->resticBinary], $args);

        $processEnv = array_merge([
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
        ], $env);

        $process = new Process($command, null, $processEnv);
        $process->setTimeout($timeoutSeconds);

        try {
            $process->run();

            return new ResticProcessResult(
                $process->getExitCode(),
                $process->getOutput(),
                $process->getErrorOutput(),
                false,
            );
        } catch (ProcessTimedOutException $e) {
            return ResticProcessResult::timeout(
                $process->getOutput(),
                $process->getErrorOutput(),
            );
        }
    }
}
