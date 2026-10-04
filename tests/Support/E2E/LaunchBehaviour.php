<?php

namespace Tests\Support\E2E;

/**
 * What one `docker run -d` sidecar does once it is on the host.
 *
 * Modelled as a scripted timeline rather than a per-command response table so
 * the same container NAME resolves consistently across launch → poll → logs →
 * rm. That consistency is the whole point of a realistic wire: a canned
 * executor keyed on call order cannot tell a poll of a live container from a
 * poll of a removed one, which is exactly the distinction
 * ResticWrapper::pollContainer() gets wrong (B2E-9).
 */
final class LaunchBehaviour
{
    /**
     * @param  list<string>  $states  one `docker inspect '{{json .State}}'` payload per poll;
     *                                the last entry repeats once the list is exhausted
     * @param  string  $logs  stdout of `docker logs <name> 2>&1`
     * @param  int  $launchExitCode  exit code of `docker run -d` itself
     * @param  ('timeout'|'closed'|null)  $launchFailure  the SSH transport fault to
     *                                                    raise instead of returning a launch result. A keyword rather than a
     *                                                    Throwable because production builds the message from the command
     *                                                    AFTER redaction (SshConnection redacts before it throws), so the
     *                                                    wire has to build it too or a scenario would be asserting against a
     *                                                    message shape production can never produce.
     * @param  (\Closure(string): bool)|null  $fileGuard  given the host path the sidecar would
     *                                                    write, returns whether it actually wrote it; defaults to "written iff exit 0"
     */
    public function __construct(
        public readonly array $states,
        public readonly string $logs = '',
        public readonly int $launchExitCode = 0,
        public readonly string $launchStderr = '',
        public readonly ?string $launchFailure = null,
        public readonly mixed $fileGuard = null,
    ) {}

    /**
     * The default: one poll sees it running, the next sees it exited 0.
     *
     * One running poll is the minimum that exercises the heartbeat write in
     * pollContainer() — a timeline that went straight to exited would never
     * touch it.
     */
    public static function exitsCleanly(string $logs = ''): self
    {
        return new self(
            states: [WireFixtures::runningState(), WireFixtures::exitedState(0)],
            logs: $logs,
        );
    }

    /** Exits non-zero after one running poll, with the restic/dump log it printed. */
    public static function exitsWithCode(int $exitCode, string $logs = ''): self
    {
        return new self(
            states: [WireFixtures::runningState(), WireFixtures::exitedState($exitCode)],
            logs: $logs,
        );
    }

    /** Killed by the kernel OOM killer: docker reports 128+SIGKILL and OOMKilled. */
    public static function oomKilled(string $logs = ''): self
    {
        return new self(
            states: [
                WireFixtures::runningState(),
                WireFixtures::exitedState(137, oomKilled: true),
            ],
            logs: $logs,
        );
    }

    /** Keeps reporting running forever, so only the poll budget can end it. */
    public static function neverExits(string $logs = ''): self
    {
        return new self(states: [WireFixtures::runningState()], logs: $logs);
    }

    /** Runs for $polls polls before exiting 0 — the long-backup shape. */
    public static function runsFor(int $polls, string $logs = ''): self
    {
        $states = array_fill(0, max(1, $polls), WireFixtures::runningState());
        $states[] = WireFixtures::exitedState(0);

        return new self(states: $states, logs: $logs);
    }

    /** `docker run -d` itself failed — daemon down, bad image, bad network. */
    public static function launchFails(string $stderr): self
    {
        return new self(states: [], launchExitCode: 125, launchStderr: $stderr);
    }

    /**
     * The remote command was killed by a signal: phpseclib receives no exit-status
     * message at all, so SshConnection::exec() records -1 with empty stderr.
     *
     * Modelled as the launch exit code because that is literally what reaches
     * ServerExecutor::execute(); recording it as 0 would persist whatever partial
     * output arrived as fact.
     */
    public static function launchKilledBySignal(): self
    {
        return new self(states: [], launchExitCode: -1, launchStderr: '');
    }

    /**
     * The SSH channel died during the launch, before any container existed.
     *
     * Register it against the sidecar whose launch should die; the message is
     * built by WireHost from the redacted command.
     */
    public static function launchTimesOut(): self
    {
        return new self(states: [], launchFailure: 'timeout');
    }

    /** The SSH connection closed mid-launch. */
    public static function launchDisconnects(): self
    {
        return new self(states: [], launchFailure: 'closed');
    }

    /** Polls transiently unreadable, then settles — the flaky-inspect shape. */
    public static function exitsAfterInspectFailures(int $failures, string $logs = ''): self
    {
        $states = [];
        for ($i = 0; $i < max(1, $failures); $i++) {
            $states[] = WireFixtures::exitedState(1, error: 'driver failed programming external connection on endpoint: dial unix /var/run/docker.sock: connect: connection refused');
        }
        $states[] = WireFixtures::runningState();
        $states[] = WireFixtures::exitedState(0);

        return new self(states: $states, logs: $logs);
    }

    /**
     * Exits 0 but writes no dump file — the silent pg_dump-with-no-output case.
     * Guards nothing, so the `test -f` probe must fail.
     */
    public static function exitsWithoutWriting(): self
    {
        return new self(
            states: [WireFixtures::runningState(), WireFixtures::exitedState(0)],
            fileGuard: fn (string $path): bool => false,
        );
    }

    /** Override the container's log stream (used for restic subcommands). */
    public function withLogs(string $logs): self
    {
        return new self(
            $this->states,
            $logs,
            $this->launchExitCode,
            $this->launchStderr,
            $this->launchFailure,
            $this->fileGuard,
        );
    }

    /**
     * Decide whether the sidecar's write landed, given the host path it targeted.
     *
     * A dump sidecar bind-mounts the staging dir at /dumps and writes
     * /dumps/<file>, so on a clean exit the file is on the HOST at
     * {stagingDir}/<file> before anything reads it.
     */
    public function wroteFile(string $hostPath): bool
    {
        $exitsCleanly = ($this->states === [] ? 0 : $this->finalExitCode()) === 0;

        if ($this->fileGuard instanceof \Closure) {
            return (bool) ($this->fileGuard)($hostPath);
        }

        return $exitsCleanly;
    }

    /** Exit code the container eventually settles on. */
    public function finalExitCode(): int
    {
        if ($this->states === []) {
            return 0;
        }

        $last = json_decode($this->states[count($this->states) - 1], true);

        return (int) ($last['ExitCode'] ?? 0);
    }
}
