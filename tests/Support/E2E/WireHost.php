<?php

namespace Tests\Support\E2E;

use App\Contracts\CommandResult;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Support\CommandRedactor;

/**
 * The remote host behind RealisticWireExecutor: what is running, what exists on
 * disk, and what each docker/restic command answers.
 *
 * The central design choice is that `docker run -d` REGISTERS a container and
 * `docker inspect .State` ADVANCES a per-container timeline. Production code
 * polls by NAME, not by call order, so the only way a canned host can stay
 * honest is to keep per-name state. That is what lets a scenario distinguish
 *
 *   - polling a container that is still up (Running: true → keep polling)
 *   - polling one that exited (Running: false + ExitCode → stop, read logs)
 *   - polling one that was already removed (daemon "No such object", exit 1)
 *
 * Restic payload defaults are derived from the launch command rather than
 * configured per scenario: a `backup --json` launch answers with a real summary
 * whose paths are the paths restic was actually mounted, and `snapshots <id>
 * --json` answers with that snapshot's recorded paths. A scenario therefore
 * cannot accidentally assert a snapshot listing that contradicts the argv it
 * asked restic to back up.
 */
final class WireHost
{
    /** @var array<string, array{id: string, record: string}> container name => inspect record */
    private array $appContainers = [];

    /** @var array<string, LaunchBehaviour> launch-argv regex => scripted timeline */
    private array $scripts = [];

    /** @var array<string, array{behaviour: LaunchBehaviour, polls: int, target: string|null}> live sidecars */
    private array $live = [];

    /** @var array<string, string> snapshot id => path roots recorded in that snapshot */
    private array $snapshots = [];

    /** @var array<string, bool> host paths that exist as files */
    private array $files = [];

    /** @var array<string, bool> host paths that are known to be empty (zero-byte) */
    private array $fileEmpties = [];

    /** @var array<string, array<string, int>> base dir => child dir => age in days */
    private array $childDirectories = [];

    /** @var list<string> */
    private array $commands = [];

    /** @var array<int, list<string>> */
    private array $commandsByServer = [];

    /** @var list<int> */
    private array $disconnects = [];

    private int $launchSequence = 0;

    /** @var list<string> */
    private array $omittedSnapshotPaths = [];

    private int $snapshotSequence = 0;

    private int $availableKilobytes = 104857600;

    // ---------------------------------------------------------------- host setup

    /**
     * Put a container on the host, the way `docker run -d` would.
     *
     * @param  array<string, string>  $env
     * @param  list<array{Source: string, Destination: string, RW?: bool}>  $mounts
     * @param  array<string, string>  $labels
     */
    public function withContainer(
        string $name,
        string $image,
        array $env = [],
        array $mounts = [],
        array $labels = [],
        ?string $networkMode = null,
    ): self {
        $id = WireFixtures::containerId('app:'.$name);

        $this->appContainers[$name] = [
            'id' => $id,
            'record' => WireFixtures::inspectRecord($id, $name, $image, $env, $mounts, $labels, $networkMode),
        ];

        return $this;
    }

    /**
     * Script the timeline for sidecars whose launch command matches $pattern.
     *
     * Later registrations win, so a scenario can put a default in a helper and
     * override the one subcommand it cares about.
     */
    public function script(string $pattern, LaunchBehaviour $behaviour): self
    {
        $this->scripts[$pattern] = $behaviour;

        return $this;
    }

    /** Pretend a file exists on the host (e.g. an already-written dump). */
    public function withFile(string $path): self
    {
        $this->files[$path] = true;

        return $this;
    }

    /** Register a child directory under $base with an age, for `find -mtime +N`. */
    public function withChildDirectory(string $base, string $child, int $ageDays): self
    {
        $this->childDirectories[$base][$child] = $ageDays;

        return $this;
    }

    /**
     * Drop these paths from every `restic snapshots` answer.
     *
     * Models a repository that genuinely does not contain them, which is the
     * only way to show that a Recovery Score component is derived from snapshot
     * content rather than from plan state.
     */
    public function omitSnapshotPaths(array $paths): self
    {
        $this->omittedSnapshotPaths = array_values($paths);

        return $this;
    }

    /** Free space reported by `df -Pk`, in kilobytes. */
    public function withAvailableKilobytes(int $kilobytes): self
    {
        $this->availableKilobytes = $kilobytes;

        return $this;
    }

    /** True while a sidecar with this name is registered on the host. */
    public function hasContainer(string $name): bool
    {
        return isset($this->live[$name]);
    }

    /** True if any live sidecar name starts with the given prefix. */
    public function hasContainerStartingWith(string $prefix): bool
    {
        foreach (array_keys($this->live) as $name) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** True if the host path exists as a file. */
    public function hasFile(string $path): bool
    {
        return isset($this->files[$path]);
    }

    /** Path roots recorded in a snapshot, as this host reported them. */
    public function snapshotPaths(string $snapshotId): array
    {
        return $this->snapshots[$snapshotId] ?? [];
    }

    /**
     * Put a snapshot into the repository that was not produced by a run in this
     * scenario — the pre-existing state of a repo that has been backing up for
     * weeks.
     *
     * Insertion order is oldest-first, which is the order restic's unfiltered
     * `snapshots --json` array uses.
     *
     * @param  list<string>  $paths
     */
    public function recordSnapshot(string $snapshotId, array $paths): self
    {
        $this->snapshots[$snapshotId] = array_values($paths);
        $this->snapshotSequence++;

        return $this;
    }

    // ---------------------------------------------------------------- recording

    public function recordDisconnect(Server $server): void
    {
        $this->disconnects[] = (int) $server->getKey();
    }

    /** @return list<string> */
    public function commands(): array
    {
        return $this->commands;
    }

    /** @return list<string> */
    public function commandsFor(Server $server): array
    {
        return $this->commandsByServer[(int) $server->getKey()] ?? [];
    }

    /** @return list<int> */
    public function disconnects(): array
    {
        return $this->disconnects;
    }

    // ---------------------------------------------------------------- dispatch

    /**
     * Answer one command, recording it first.
     *
     * Anything not matched below is a defect in the harness or in production
     * code reaching for an unmodelled command — either way it is thrown, never
     * answered with an empty result.
     */
    public function respond(Server $server, string $command): CommandResult
    {
        $this->commands[] = $command;
        $this->commandsByServer[(int) $server->getKey()][] = $command;

        $normalised = trim($command);

        if ($normalised === 'docker ps -q') {
            return $this->dockerPs();
        }

        if (preg_match("/^docker inspect --format '\{\{json \.\}\}' (?<ids>.+)$/", $normalised, $m) === 1) {
            return $this->dockerInspectAll(trim($m['ids']));
        }

        if (preg_match("/^docker inspect --format '\{\{json \.State\}\}' (?<name>\S+)$/", $normalised, $m) === 1) {
            return $this->dockerInspectState($m['name']);
        }

        if (preg_match('/^docker run -d --name (?<name>\S+)/', $normalised, $m) === 1) {
            return $this->dockerRun($m['name'], $normalised);
        }

        if (preg_match('/^docker logs (?<name>\S+) 2>&1$/', $normalised, $m) === 1) {
            return $this->dockerLogs($m['name']);
        }

        if (preg_match('/^docker rm -f (?<name>\S+) 2>\/dev\/null \|\| true$/', $normalised, $m) === 1) {
            return $this->dockerRemove($m['name']);
        }

        if (preg_match('/^docker kill (?<name>\S+) 2>\/dev\/null \|\| true$/', $normalised, $m) === 1) {
            return $this->dockerKill($m['name']);
        }

        if (preg_match("/^test -s (?<path>'.+') && echo OK$/", $normalised, $m) === 1) {
            return $this->testFileSize(unquote($m['path']));
        }

        if (preg_match("/^test -f (?<path>'.+') && echo OK$/", $normalised, $m) === 1) {
            return $this->testFile(unquote($m['path']));
        }

        // The engine locks each finished dump down to owner-only immediately
        // after the dump sidecar exits; chmod 0600 succeeds on the virtual host.
        if (preg_match("/^chmod 0600 (?<path>'.+\\.dump')$/", $normalised, $m) === 1) {
            return new CommandResult(0, '');
        }

        if (str_starts_with($normalised, 'df -Pk ')) {
            return $this->df();
        }

        if (preg_match("/^find (?<base>'.+') -mindepth 1 -maxdepth 1 -type d -mtime \+(?<days>\d+) 2>\/dev\/null \|\| true$/", $normalised, $m) === 1) {
            return $this->find(unquote($m['base']), (int) $m['days']);
        }

        if (preg_match("/^rm -rf (?<path>'.+') 2>\/dev\/null \|\| true$/", $normalised, $m) === 1) {
            return $this->rmRf(unquote($m['path']));
        }

        if (preg_match("/--entrypoint rm .* -rf (?<path>'.+)$/", $normalised, $m) === 1) {
            return $this->rmRf(unquote($m['path']));
        }

        if ($normalised === 'id -u') {
            return new CommandResult(0, "1000\n");
        }

        if ($normalised === 'id -g') {
            return new CommandResult(0, "1000\n");
        }

        if (str_contains($normalised, '--entrypoint sh')) {
            // RootTree boundary preparation is a no-op on the virtual wire host
            return new CommandResult(0, '');
        }

        if (preg_match("/^mkdir -p (?<path>'.+')$/", $normalised, $m) === 1) {
            // mkdir -p is a no-op for the wire host - directories are virtual
            return new CommandResult(0, '');
        }

        throw new UnexpectedWireCommand($command);
    }

    // ---------------------------------------------------------------- docker

    private function dockerPs(): CommandResult
    {
        $ids = array_values(array_map(
            fn (array $container): string => $container['id'],
            $this->appContainers,
        ));

        return new CommandResult(0, $ids === [] ? '' : implode("\n", $ids)."\n");
    }

    /**
     * `docker inspect --format '{{json .}}'` over one or more IDs.
     *
     * docker answers with ONE JSON OBJECT PER LINE, and fails the whole command
     * if any one ID is unknown — which is what BackupRunner::detectDatabases()
     * treats as "no databases at all".
     */
    private function dockerInspectAll(string $idList): CommandResult
    {
        $byId = [];
        foreach ($this->appContainers as $container) {
            $byId[$container['id']] = $container['record'];
        }

        $records = [];
        foreach (preg_split('/\s+/', trim($idList)) ?: [] as $id) {
            if ($id === '') {
                continue;
            }

            if (! isset($byId[$id])) {
                return new CommandResult(
                    1,
                    '',
                    "Error response from daemon: No such object: {$id}",
                );
            }

            $records[] = $byId[$id];
        }

        return new CommandResult(0, $records === [] ? '' : implode("\n", $records)."\n");
    }

    /**
     * `docker inspect --format '{{json .State}}'` on one container name.
     *
     * An unknown name is the daemon's error and a non-zero exit, NOT an empty
     * stdout: production code that ignores `failed()` here reads "" as
     * "container exited" (ResticWrapper::pollContainer).
     */
    private function dockerInspectState(string $name): CommandResult
    {
        $container = $this->live[$name] ?? null;

        if ($container === null) {
            return new CommandResult(
                1,
                '',
                "Error response from daemon: No such object: {$name}",
            );
        }

        $states = $container['behaviour']->states;
        $index = min($container['polls'], count($states) - 1);
        $container['polls']++;
        $state = $states[$index];

        if (! (json_decode($state, true)['Running'] ?? false)) {
            $this->settleSidecar($name, $container);
        }

        $this->live[$name] = $container;

        return new CommandResult(0, $state."\n");
    }

    /**
     * `docker run -d`: register the container, or fail the way docker would.
     *
     * @throws \Throwable when the scripted launch models a dead SSH channel
     */
    private function dockerRun(string $name, string $command): CommandResult
    {
        $behaviour = $this->behaviourFor($command);

        // Production builds the transport message from the command AFTER
        // redaction, so the wire does the same — a secret in a failed launch
        // must not resurface through the exception text.
        if ($behaviour->launchFailure !== null) {
            $redacted = CommandRedactor::redact($command);

            throw $behaviour->launchFailure === 'timeout'
                ? new TimeoutException('SSH command timed out: '.$redacted)
                : new ConnectionException('SSH connection closed during command: '.$redacted);
        }

        if ($behaviour->launchExitCode !== 0) {
            return new CommandResult($behaviour->launchExitCode, '', $behaviour->launchStderr);
        }

        $this->launchSequence++;
        $id = WireFixtures::containerId("sidecar:{$name}:{$this->launchSequence}");

        $resolved = $behaviour;

        // A dump sidecar's log is whatever it wrote to stdout; everything else
        // gets the real output for the restic subcommand it was launched with.
        if ($resolved->logs === '' && preg_match('/\b(?:pg_dump|mysqldump)\b/', $this->shellArgumentOf($command)) === 1) {
            $resolved = $resolved->withLogs('');
        } elseif ($resolved->logs === '' && preg_match('/restic\/\S+/', $command, $image) === 1) {
            $resolved = $resolved->withLogs($this->defaultResticLogs($command, $image[0]));
        }

        $this->live[$name] = [
            'behaviour' => $resolved,
            'polls' => 0,
            'target' => $this->hostWriteTarget($command),
        ];

        return new CommandResult(0, $id."\n");
    }

    private function dockerLogs(string $name): CommandResult
    {
        $container = $this->live[$name] ?? null;

        if ($container === null) {
            return new CommandResult(
                1,
                '',
                "Error response from daemon: No such container: {$name}",
            );
        }

        return new CommandResult(0, $container['behaviour']->logs);
    }

    private function dockerRemove(string $name): CommandResult
    {
        unset($this->live[$name]);

        return new CommandResult(0, "{$name}\n");
    }

    private function dockerKill(string $name): CommandResult
    {
        $container = $this->live[$name] ?? null;

        if ($container !== null) {
            $container['behaviour'] = new LaunchBehaviour(
                states: [WireFixtures::exitedState(137, error: 'killed by the poll budget')],
            );
            $this->live[$name] = $container;
        }

        return new CommandResult(0, "{$name}\n");
    }

    // ---------------------------------------------------------------- filesystem

    private function testFile(string $path): CommandResult
    {
        return isset($this->files[$path])
            ? new CommandResult(0, "OK\n")
            : new CommandResult(1, '');
    }

    /** Check if a file exists and has non-zero size. */
    private function testFileSize(string $path): CommandResult
    {
        return isset($this->files[$path]) && ! isset($this->fileEmpties[$path])
            ? new CommandResult(0, "OK\n")
            : new CommandResult(1, '');
    }

    /** Mark a host path as known to be empty (zero-byte), so that test -f passes
     *  but test -s fails. Useful for modelling a dump that left a zero-byte file. */
    public function markFileAsEmpty(string $path): void
    {
        $this->fileEmpties[$path] = true;
    }

    private function df(): CommandResult
    {
        return new CommandResult(0, WireFixtures::dfOutput($this->availableKilobytes));
    }

    private function find(string $base, int $minAgeDays): CommandResult
    {
        $children = $this->childDirectories[$base] ?? [];

        $lines = [];
        foreach ($children as $child => $ageDays) {
            if ($ageDays > $minAgeDays) {
                $lines[] = rtrim($base, '/').'/'.$child;
            }
        }

        return new CommandResult(0, $lines === [] ? '' : implode("\n", $lines)."\n");
    }

    private function rmRf(string $path): CommandResult
    {
        $prefix = rtrim($path, '/').'/';

        foreach (array_keys($this->files) as $file) {
            if ($file === $path || str_starts_with($file, $prefix)) {
                unset($this->files[$file]);
            }
        }

        foreach (array_keys($this->childDirectories) as $base) {
            if ($base === $path || str_starts_with($base, $prefix)) {
                unset($this->childDirectories[$base]);
            }
        }

        return new CommandResult(0, '');
    }

    // ---------------------------------------------------------------- scripting

    /** The scripted timeline for a launch command, or the default one. */
    private function behaviourFor(string $command): LaunchBehaviour
    {
        foreach ($this->scripts as $pattern => $behaviour) {
            if (preg_match($pattern, $command) === 1) {
                return $behaviour;
            }
        }

        return LaunchBehaviour::exitsCleanly();
    }

    /**
     * Real restic output for the subcommand the sidecar was launched with.
     *
     * Deriving it here (rather than making every scenario script it) is what
     * keeps the snapshot listing honest: the paths restic reports are the ones
     * restic was actually mounted.
     */
    private function defaultResticLogs(string $command, string $image): string
    {
        $subcommand = $this->resticSubcommand($command, $image);

        return match ($subcommand['verb']) {
            'cat' => '',
            'init' => "created restic repository 4a1f0c9b2d3e5f6a7b8c9d0e1f2a3b4c5d6e7f8091a2b3c4d5e6f708192a3b4c\n",
            'backup' => $this->resticBackupLogs($command),
            'snapshots' => WireFixtures::resticSnapshotsLog(
                $subcommand['snapshotId'] === '' ? $this->latestSnapshotId() : $subcommand['snapshotId'],
                $this->pathsForSnapshotQuery($subcommand['snapshotId']),
                $this->resticHostArgument($command),
            ),
            'forget' => WireFixtures::resticForgetLog($this->resticHostArgument($command), ['9a8b7c6d5e4f3a2b']),
            'restore' => "restored 4211/4211\n",
            default => '',
        };
    }

    /** @return array{verb: string, snapshotId: string} */
    private function resticSubcommand(string $command, string $image): array
    {
        // The argv after the image is the restic subcommand line. Single-quote
        // decoding matters: `--host 'stratum-1'` must not smuggle a verb through.
        $tail = substr($command, strpos($command, $image) + strlen($image));
        $argv = self::tokenise($tail);
        $verb = $argv[0] ?? '';

        $snapshotId = '';
        if ($verb === 'snapshots') {
            // The snapshot id is a POSITIONAL argument, so it has to be picked out of the
            // argv rather than assumed to sit at index 1: `snapshots  --json` (an
            // empty id, which is what production builds when it has no id to hand)
            // puts the --json FLAG there, and reading index 1 would silently invent
            // an id.
            foreach (array_slice($argv, 1) as $argument) {
                if (! str_starts_with($argument, '-')) {
                    $snapshotId = $argument;

                    break;
                }
            }
        }

        return ['verb' => $verb, 'snapshotId' => $snapshotId];
    }

    /**
     * A restic backup's summary line, with a fresh snapshot id recorded against
     * the paths restic was mounted read-only for this run.
     */
    private function resticBackupLogs(string $command): string
    {
        $this->snapshotSequence++;
        $snapshotId = substr(hash('sha256', 'snapshot-'.$this->snapshotSequence), 0, 8);

        $this->snapshots[$snapshotId] = $this->mountedReadOnlyPaths($command);

        return WireFixtures::resticBackupLog($snapshotId);
    }

    private function latestSnapshotId(): string
    {
        if ($this->snapshots === []) {
            $this->snapshotSequence++;
            $id = substr(hash('sha256', 'snapshot-'.$this->snapshotSequence), 0, 8);
            $this->snapshots[$id] = [];

            return $id;
        }

        return array_key_last($this->snapshots);
    }

    /**
     * The listing `restic snapshots` answers with.
     *
     * An EMPTY id means production code asked for "all snapshots" — the shape
     * restic returns when it was not given a filter — so the host answers with
     * every snapshot it holds, oldest first, which is what a real repo does.
     * That is the observable harm of asking without an id, and the reason an
     * empty snapshot id is a finding rather than a cosmetic one.
     *
     * @return list<string>
     */
    private function pathsForSnapshotQuery(string $requestedSnapshotId): array
    {
        $recorded = $requestedSnapshotId === ''
            ? $this->snapshots
            : array_intersect_key($this->snapshots, array_flip([$requestedSnapshotId]));

        if ($recorded === []) {
            $recorded = [$this->latestSnapshotId() => $this->snapshots[$this->latestSnapshotId()] ?? []];
        }

        $paths = [];
        foreach ($recorded as $id => $snapshotPaths) {
            foreach ($snapshotPaths as $path) {
                $paths[$path] = $id;
            }
        }

        $ordered = array_keys($paths);
        $oldest = array_slice($ordered, 0, 1);

        $listed = array_values(array_filter(
            $ordered,
            fn (string $path): bool => ! in_array($path, $this->omittedSnapshotPaths, true),
        ));

        // A bare `snapshots --json` with no filter: restic's array is ordered
        // oldest-first, and the parser reads [0] — so the OLDEST snapshot's
        // paths are what a caller sees.
        if ($requestedSnapshotId === '') {
            $listed = $oldest === [] ? [] : array_values(array_filter(
                $this->snapshots[array_key_first($recorded)] ?? [],
                fn (string $path): bool => ! in_array($path, $this->omittedSnapshotPaths, true),
            ));
        }

        return array_values($listed);
    }

    /**
     * Apply the write a dump sidecar makes when it exits, on the HOST.
     *
     * The sidecar writes /dumps/<file> with /dumps bind-mounted from the
     * staging dir, so the host path that appears is {stagingDir}/<file> — the
     * `test -f` probe the engine runs next must find it there.
     */
    private function settleSidecar(string $name, array $container): void
    {
        $target = $container['target'];

        if ($target === null || $container['behaviour']->finalExitCode() !== 0) {
            return;
        }

        if ($container['behaviour']->wroteFile($target)) {
            $this->files[$target] = true;
        }
    }

    /** The host path a launch command writes to, or null if it writes nothing. */
    private function hostWriteTarget(string $command): ?string
    {
        if (preg_match("/-v '(?<staging>[^']+)':\/dumps/", $command, $mount) !== 1) {
            return null;
        }

        if (preg_match('#(?:-f|>) (?<file>/dumps/[^ \'"]+)#', $command, $write) !== 1) {
            return null;
        }

        // The sidecar writes /dumps/<file> INSIDE the container; /dumps is the
        // bind mount of the staging dir, so on the host the file lands at
        // {staging}/<file> — not at {staging}/dumps/<file>.
        return rtrim($mount['staging'], '/').'/'.basename($write['file']);
    }

    /** @return list<string> */
    private function mountedReadOnlyPaths(string $command): array
    {
        preg_match_all("/-v '([^']+)':\S+:ro/", $command, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    private function resticHostArgument(string $command): string
    {
        if (preg_match("/--host '(?<host>[^']+)'/", $command, $m) === 1) {
            return $m['host'];
        }

        return 'unknown';
    }

    /** The `sh -c '<script>'` argument of a dump launch, if present. */
    private function shellArgumentOf(string $command): string
    {
        if (preg_match("/sh -c '(.+)'$/", $command, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private static function tokenise(string $line): array
    {
        return shellWords($line);
    }
}

/**
 * Split a shell command line into argv, honouring single quotes and the
 * `'\''` escape the production command builders emit.
 *
 * Public because it is the only way a scenario can prove that an interpolated
 * credential really is ONE shell word — a `toContain("-e PGPASSWORD='...")`
 * assertion would still pass if the value could escape its quotes.
 *
 * @return list<string>
 */
function shellWords(string $line): array
{
    $argv = [];
    $current = '';
    $inQuotes = false;
    $started = false;
    $length = strlen($line);

    for ($i = 0; $i < $length; $i++) {
        $char = $line[$i];

        if ($char === "'") {
            $inQuotes = ! $inQuotes;
            $started = true;

            continue;
        }

        if (! $inQuotes && $char === '\\' && ($line[$i + 1] ?? '') === "'") {
            $current .= "'";
            $i++;
            $started = true;

            continue;
        }

        if (! $inQuotes && ctype_space($char)) {
            if ($started) {
                $argv[] = $current;
                $current = '';
                $started = false;
            }

            continue;
        }

        $current .= $char;
        $started = true;
    }

    if ($started) {
        $argv[] = $current;
    }

    return $argv;
}

/**
 * Reverse one shell word produced by the production command builders.
 *
 * Only the single-quote form (and its `'\''` escape) is accepted, so a test
 * that hand-assembles a path without quoting cannot accidentally match.
 */
function unquote(string $token): string
{
    if (! str_starts_with($token, "'") || ! str_ends_with($token, "'") || strlen($token) < 2) {
        throw new UnexpectedWireCommand($token, 'not a single-quoted shell word');
    }

    return str_replace("'\\''", "'", substr($token, 1, -1));
}
