<?php

namespace Tests\Support\E2E;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use Symfony\Component\Process\Process;

/**
 * Tier B ServerExecutor: runs the command line against the LOCAL docker daemon.
 *
 * The command Stratum builds is a complete POSIX shell command line meant for a
 * remote host — `docker run -d …`, `docker inspect --format …`, `test -f … && …`.
 * On a machine whose docker daemon is the local one, `sh -c "<command>"` is
 * therefore a faithful stand-in for the SSH transport: same argv, same exit
 * codes, same stdout/stderr. Nothing is interpreted or rewritten, which is what
 * makes a Tier B failure attributable to Stratum rather than to the harness.
 *
 * What this does NOT model, and the report says so: the SSH transport itself
 * (channel loss, read timeouts, redaction-at-the-seam). Those are Tier A's job;
 * Tier B is here to prove that the real restic, the real pg_dump and the real
 * snapshot/restore round trip work against a real object store.
 */
final class LocalDockerExecutor implements ServerExecutor
{
    /** @var list<array{command: string, exit: int, stdout: string, stderr: string, ms: int}> */
    public array $log = [];

    public function __construct(
        private readonly int $defaultTimeoutSeconds = 600,
    ) {}

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        // The persistent poll interval is a no-op here: docker's own exit is the
        // signal, and pollContainer() blocks on it. Left at the production value
        // so a hang would be caught rather than hidden.
        config(['backup.poll_interval_ms' => 5000]);

        $started = microtime(true);
        $process = Process::fromShellCommandline($command);
        $process->setTimeout($timeoutSeconds ?? $this->defaultTimeoutSeconds);
        $process->run();

        $result = new CommandResult(
            (int) $process->getExitCode(),
            $process->getOutput(),
            $process->getErrorOutput(),
        );

        $this->log[] = [
            'command' => $command,
            'exit' => $result->exitCode,
            'stdout' => $result->stdout,
            'stderr' => $result->stderr,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ];

        return $result;
    }

    /**
     * No session to evict: there is no SSH connection, and tearing anything down
     * here would kill the very containers the run is using.
     */
    public function disconnect(Server $server): void {}

    /** Every command this executor ran, in order. */
    public function commands(): array
    {
        return array_column($this->log, 'command');
    }
}
