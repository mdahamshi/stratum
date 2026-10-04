<?php

namespace Tests\Support\E2E;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;

/**
 * Tier A canned ServerExecutor: a model of the remote docker/restic host.
 *
 * The contract the phase-18 brief sets for this harness, and how each clause is
 * met here:
 *
 *  - **Answers by command pattern.** respond() dispatches on the command's
 *    shape, and every branch is an exact-shape regex, so a reworded command is
 *    an UnexpectedWireCommand rather than a silently-emptied response.
 *  - **Real wire formats.** Payloads come from WireFixtures, which mirrors what
 *    docker and restic actually print (see that class for the shapes).
 *  - **Records every command, in order,** tagged with the server it went to, so
 *    a scenario can assert both the argv and the HOST it was routed to.
 *  - **Fails loudly on anything unexpected.** UnexpectedWireCommand, never a
 *    default empty CommandResult.
 *
 * The host also models the state docker would actually hold: `docker run -d`
 * registers a container, `docker inspect .State` advances its timeline, and
 * `docker rm -f` unregisters it — after which `docker inspect`/`docker logs`
 * return the daemon's real "No such object" error and a non-zero exit. That is
 * what makes poll-after-remove distinguishable from poll-of-a-live-container.
 */
final class RealisticWireExecutor implements ServerExecutor
{
    /** Every command this host models, in dispatch order — kept for the harness docs. */
    public const SUPPORTED = [
        'docker ps -q',
        "docker inspect --format '{{json .}}' <ids>",
        "docker inspect --format '{{json .State}}' <name>",
        'docker run -d --name <name> <argv>',
        'docker logs <name> 2>&1',
        'docker rm -f <name> 2>/dev/null || true',
        'docker kill <name> 2>/dev/null || true',
        "test -f '<path>' && echo OK",
        "df -Pk '<path>' 2>/dev/null || df -Pk /",
        "find '<base>' -mindepth 1 -maxdepth 1 -type d -mtime +<days> 2>/dev/null || true",
        "rm -rf '<path>' 2>/dev/null || true",
    ];

    public function __construct(
        public readonly WireHost $host = new WireHost,
    ) {}

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        return $this->host->respond($server, $command);
    }

    public function disconnect(Server $server): void
    {
        $this->host->recordDisconnect($server);
    }

    /**
     * Bind this executor as the app-wide ServerExecutor for one scenario.
     *
     * Resolution happens at the point of use in every service that drives a
     * run (BackupRunner -> reaper/dumpEngine/resticWrapper, RestoreRunner ->
     * retention, CleanupOldBackupsJob -> runner), and none of those services
     * type-hint the concrete class — so swapping the container binding reaches
     * the real code paths instead of a hand-rebuilt object graph.
     */
    public function bind(): self
    {
        app()->instance(ServerExecutor::class, $this);

        return $this;
    }

    /**
     * Commands issued so far, in order.
     *
     * @return list<string>
     */
    public function commands(): array
    {
        return $this->host->commands();
    }

    /**
     * Commands issued against one server only — how a scenario proves a command
     * went to the TARGET host rather than the source.
     *
     * @return list<string>
     */
    public function commandsFor(Server $server): array
    {
        return $this->host->commandsFor($server);
    }

    /**
     * The single command matching $pattern, or null. Fails the test when the
     * pattern matches more than one command, which is how a scenario asserts
     * "this command ran exactly once" without hand-counting.
     */
    public function only(string $pattern, ?Server $server = null): string
    {
        $matches = $this->find($pattern, $server);

        if (count($matches) !== 1) {
            throw new \RuntimeException(
                "Expected exactly 1 command matching /{$pattern}/, found ".count($matches).":\n"
                .implode("\n", $matches)
            );
        }

        return $matches[0];
    }

    /**
     * All commands matching $pattern, in order.
     *
     * @return list<string>
     */
    public function find(string $pattern, ?Server $server = null): array
    {
        $commands = $server === null ? $this->commands() : $this->commandsFor($server);

        return array_values(array_filter(
            $commands,
            fn (string $command): bool => (bool) preg_match($pattern, $command),
        ));
    }

    /** How many commands matched $pattern. */
    public function countMatching(string $pattern, ?Server $server = null): int
    {
        return count($this->find($pattern, $server));
    }
}
