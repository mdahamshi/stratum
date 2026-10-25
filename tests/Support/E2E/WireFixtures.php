<?php

namespace Tests\Support\E2E;

/**
 * Byte-level payload builders for the Tier A canned executor.
 *
 * `.ai/rules/general.md` forbids mocking ServerExecutor with made-up output:
 * every payload here mirrors what a real host emits, so a parser change that
 * only tolerates the hand-rolled shape fails these scenarios.
 *
 * Shapes are taken from the real tools, not from the production parser:
 *
 *   docker inspect --format '{{json .}}'      one JSON object per line
 *   docker inspect --format '{{json .State}}' one JSON object (State slice)
 *   docker ps -q                              newline-separated 64-hex IDs
 *   restic backup --json                      NDJSON status lines + a summary line
 *   restic snapshots <id> --json              a single JSON array of snapshot objects
 *   restic forget --prune --json              a JSON ForgetGroup array, then prune text
 */
final class WireFixtures
{
    /** restic and docker never emit these, but keeping keys honest avoids drift. */
    private const STATE_DEFAULTS = [
        'Status' => 'exited',
        'Running' => false,
        'Paused' => false,
        'Restarting' => false,
        'OOMKilled' => false,
        'Dead' => false,
        'Pid' => 0,
        'ExitCode' => 0,
        'Error' => '',
    ];

    /** A 64-hex lowercase container ID, the only shape docker ever prints. */
    public static function containerId(string $seed): string
    {
        return substr(hash('sha256', $seed), 0, 64);
    }

    /**
     * One line of `docker inspect --format '{{json .}}'` output.
     *
     * @param  array<string, string>  $env  KEY => value; emitted as docker does, `KEY=value`
     * @param  list<array{Source: string, Destination: string, RW?: bool}>  $mounts
     * @param  array<string, string>  $labels
     */
    public static function inspectRecord(
        string $id,
        string $name,
        string $image,
        array $env = [],
        array $mounts = [],
        array $labels = [],
        ?string $networkMode = null,
        string $stateStatus = 'running',
    ): string {
        $envList = [];
        foreach ($env as $key => $value) {
            $envList[] = "{$key}={$value}";
        }

        $record = [
            'Id' => $id,
            'Created' => '2026-10-03T09:14:22.418973435Z',
            'Path' => '/docker-entrypoint.sh',
            'Args' => ['sh'],
            'State' => array_merge(self::STATE_DEFAULTS, [
                'Status' => $stateStatus,
                'Running' => $stateStatus === 'running',
                'Pid' => $stateStatus === 'running' ? 4242 : 0,
                'StartedAt' => '2026-10-03T09:14:22.518973435Z',
                'FinishedAt' => '0001-01-01T00:00:00Z',
            ]),
            'Image' => 'sha256:'.substr(hash('sha256', 'image-'.$image), 0, 64),
            'Name' => '/'.$name,
            'RestartCount' => 0,
            'Driver' => 'overlayfs',
            'Platform' => 'linux',
            'Config' => [
                'Hostname' => substr($id, 0, 12),
                'Domainname' => '',
                'User' => '',
                'AttachStdin' => false,
                'AttachStdout' => false,
                'AttachStderr' => false,
                'Tty' => false,
                'OpenStdin' => false,
                'StdinOnce' => false,
                'Env' => $envList,
                'Cmd' => [],
                'Image' => $image,
                'Volumes' => null,
                'WorkingDir' => '',
                'Entrypoint' => ['docker-entrypoint.sh'],
                'OnBuild' => null,
                'Labels' => $labels,
            ],
            'HostConfig' => [
                'Memory' => 0,
                'NetworkMode' => $networkMode ?? 'bridge',
                'Binds' => null,
                'AutoRemove' => false,
                'RestartPolicy' => ['Name' => 'no', 'MaximumRetryCount' => 0],
                'LogConfig' => ['Type' => 'json-file', 'Config' => []],
            ],
            'Mounts' => array_map(
                fn (array $mount): array => [
                    'Type' => 'bind',
                    'Source' => $mount['Source'],
                    'Destination' => $mount['Destination'],
                    'Mode' => '',
                    'RW' => $mount['RW'] ?? true,
                    'Propagation' => 'rprivate',
                ],
                $mounts,
            ),
            'NetworkSettings' => [
                'Bridge' => '',
                'Gateway' => '172.17.0.1',
                'IPAddress' => '172.17.0.'.(hexdec(substr($id, 0, 2)) % 200 + 2),
                'Ports' => [],
                'Networks' => [
                    'bridge' => [
                        'NetworkID' => substr(hash('sha256', 'net'), 0, 64),
                        'IPAddress' => '172.17.0.'.(hexdec(substr($id, 0, 2)) % 200 + 2),
                        'Gateway' => '172.17.0.1',
                    ],
                ],
            ],
        ];

        return self::json($record);
    }

    /** `docker inspect --format '{{json .State}}'` while the container is up. */
    public static function runningState(string $name = ''): string
    {
        return self::json(array_merge(self::STATE_DEFAULTS, [
            'Status' => 'running',
            'Running' => true,
            'Pid' => 4242,
            'StartedAt' => '2026-10-03T09:14:22.518973435Z',
            'FinishedAt' => '0001-01-01T00:00:00Z',
        ]));
    }

    /**
     * `docker inspect --format '{{json .State}}'` once the container has exited.
     *
     * $exitCode is the CONTAINER's exit code, which is how a signal death
     * surfaces: docker reports 128+signal for a SIGKILL, so a real OOM kill
     * lands on 137 with OOMKilled true, never on a null.
     */
    public static function exitedState(int $exitCode = 0, bool $oomKilled = false, string $error = ''): string
    {
        return self::json(array_merge(self::STATE_DEFAULTS, [
            'Status' => 'exited',
            'Running' => false,
            'ExitCode' => $exitCode,
            'OOMKilled' => $oomKilled,
            'Error' => $error,
            'StartedAt' => '2026-10-03T09:14:22.518973435Z',
            'FinishedAt' => '2026-10-03T09:19:41.882103117Z',
        ]));
    }

    /** A `docker inspect .State` payload for a container that still has a HEALTHCHECK. */
    public static function runningWithHealth(string $healthStatus = 'starting'): string
    {
        $state = json_decode(self::runningState(), true);
        $state['Health'] = ['Status' => $healthStatus, 'FailingStreak' => 0, 'Log' => []];

        return self::json($state);
    }

    /**
     * restic backup --json: a status line stream terminated by the summary
     * message ResticJsonParser::parseResticSummary() keys on.
     *
     * Verified against restic/restic (upstream internal/ui/backup/json.go, tag v0.17.0):
     *   STATUS message (message_type: "status") carries:
     *     - total_files, total_bytes, files_done, bytes_done, percent_done,
     *       seconds_elapsed, seconds_remaining, error_count, current_files
     *   VERBOSE_STATUS message (message_type: "verbose_status") carries:
     *     - action, item, duration, data_size, data_size_in_repo, metadata_size,
     *       metadata_size_in_repo, total_files
     *   SUMMARY message (message_type: "summary") carries:
     *     - data_added, total_files_processed, total_bytes_processed, snapshot_id,
     *       files_new, files_changed, files_unmodified, dirs_new, dirs_changed,
     *       dirs_unmodified, data_blobs, tree_blobs, data_added_packed,
     *       total_duration, dry_run
     *
     * The parser ONLY reads the summary message. Status/verbose_status keys
     * (bytes_done, files_done) are distinct from summary keys (data_added).
     */
    public static function resticBackupLog(
        string $snapshotId,
        int $totalFiles = 4211,
        int $totalBytes = 8_912_345_678,
        int $filesNew = 4211,
        int $bytesAdded = 8_912_345_678,
    ): string {
        $lines = [
            self::json(['message_type' => 'status', 'seconds_elapsed' => 0, 'percent_done' => 0, 'total_files' => $totalFiles, 'total_bytes' => $totalBytes]),
            self::json(['message_type' => 'status', 'seconds_elapsed' => 12, 'percent_done' => 0.42, 'total_files' => $totalFiles, 'total_bytes' => $totalBytes, 'files_done' => 1, 'bytes_done' => 1048576]),
            self::json(['message_type' => 'verbose_status', 'seconds_elapsed' => 18, 'percent_done' => 0.9, 'action' => 'scan_finished', 'data_size' => $totalBytes, 'total_files' => $totalFiles]),
            self::json([
                'message_type' => 'summary',
                'files_new' => $filesNew,
                'files_changed' => 0,
                'files_unmodified' => 0,
                'dirs_new' => 7,
                'dirs_changed' => 1,
                'dirs_unmodified' => 210,
                'data_blobs' => 41,
                'tree_blobs' => 9,
                'data_added' => $bytesAdded,
                'data_added_packed' => $bytesAdded,
                'total_files_processed' => $totalFiles,
                'total_bytes_processed' => $totalBytes,
                'total_duration' => 19.412345678,
                'snapshot_id' => $snapshotId,
                'dry_run' => false,
            ]),
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * restic snapshots <id> --json: a single JSON array, which is what
     * ResticJsonParser::parseSnapshotPaths() json_decodes whole (any trailing
     * text would make it return [] and silently empty snapshot_paths).
     *
     * The snapshot object includes a `summary` key matching restic 0.19.1's
     * SnapshotSummary struct (internal/data/snapshot.go). The summary contains:
     *   - backup_start, backup_end (timestamps)
     *   - files_new, files_changed, files_unmodified
     *   - dirs_new, dirs_changed, dirs_unmodified
     *   - data_blobs, tree_blobs
     *   - data_added (unpacked bytes added)
     *   - data_added_packed (packed/compressed bytes added in repo) -- this is
     *     the closest analogue to "stored bytes"
     *   - total_files_processed, total_bytes_processed
     *
     * The excluded-paths field carries restic's real Snapshot json tag
     * `excludes` (restic v0.17.0 internal/restic/snapshot.go:24), never
     * `exclude_paths`.
     *
     * @param  list<string>  $paths
     */
    public static function resticSnapshotsLog(
        string $snapshotId,
        array $paths,
        string $host = 'stratum-1',
        string $time = '2026-10-03T09:19:41.882103117Z',
        int $dataAddedPacked = 650,
    ): string {
        $backupStart = $time;
        $backupEnd = date('c', strtotime($time) + 1); // ~1 second later

        return self::json([[
            'time' => $time,
            'tree' => substr(hash('sha256', 'tree-'.$snapshotId), 0, 64),
            'paths' => array_values($paths),
            'hostname' => $host,
            'username' => 'root',
            'uid' => 0,
            'gid' => 0,
            'id' => str_pad($snapshotId, 64, '0'),
            'short_id' => $snapshotId,
            'excludes' => [],
            'tags' => [],
            'parent' => substr(hash('sha256', 'parent-'.$snapshotId), 0, 64),
            'original' => null,
            'program_version' => 'restic 0.19.1',
            'summary' => [
                'backup_start' => $backupStart,
                'backup_end' => $backupEnd,
                'files_new' => count($paths) > 0 ? 1 : 0,
                'files_changed' => 0,
                'files_unmodified' => 0,
                'dirs_new' => count($paths) > 0 ? 1 : 0,
                'dirs_changed' => 0,
                'dirs_unmodified' => 0,
                'data_blobs' => 1,
                'tree_blobs' => 2,
                'data_added' => 674,
                'data_added_packed' => $dataAddedPacked,
                'total_files_processed' => count($paths) > 0 ? 1 : 0,
                'total_bytes_processed' => 13,
            ],
        ]]);
    }

    /**
     * restic forget --json output followed by prune chatter, which is the real
     * shape under --prune: one ForgetGroup array first, then free-form prune
     * progress the parser must not try to read as JSON.
     *
     * ForgetGroup.Host is a single string, emitted as `"host"` (restic v0.17.0
     * cmd/restic/cmd_forget.go), not a `hosts` array.
     *
     * @param  list<string>  $removedSnapshotIds
     */
    public static function resticForgetLog(string $host, array $removedSnapshotIds = [], array $keptSnapshotIds = []): string
    {
        $group = self::json([[
            'tags' => null,
            'host' => $host,
            'paths' => null,
            'keep' => array_map(fn (string $id): array => ['id' => str_pad($id, 64, '0'), 'short_id' => $id], $keptSnapshotIds),
            'remove' => array_map(fn (string $id): array => ['id' => str_pad($id, 64, '0'), 'short_id' => $id], $removedSnapshotIds),
            'reasons' => $removedSnapshotIds === []
                ? []
                : [['count' => count($removedSnapshotIds), 'type' => 'last-in-month']],
        ]]);

        return $group
            ."\nload indexes\n"
            ."pack all blobs\n"
            ."[0/1] 100.00%  1 / 1 packs deleted\n"
            ."repository 3f9a1c2e pruned\n";
    }

    /** A restic subcommand that failed: the real error message shape, exit non-zero. */
    public static function resticErrorLog(string $message, ?int $exitCode = 1): string
    {
        $payload = ['message_type' => 'error', 'error' => $message];

        if ($exitCode !== null) {
            $payload['exit_code'] = $exitCode;
        }

        return self::json($payload)."\n";
    }

    /** `restic snapshots` against a repository that has never been initialised. */
    public static function resticMissingRepositoryLog(): string
    {
        return self::json([
            'message_type' => 'error',
            'error' => 'Fatal: unable to open config file: stat: no such file or directory',
        ])."\n";
    }

    /** `df -Pk` output, including the header the space probe parses by column. */
    public static function dfOutput(int $availableKilobytes = 104857600): string
    {
        $total = $availableKilobytes + 20481264;

        return "Filesystem     1024-blocks     Used Available Capacity Mounted on\n"
            .'/dev/sda2         '.str_pad((string) $total, 8).' '.str_pad('20481264', 8).' '.str_pad((string) $availableKilobytes, 8)."      22% /\n";
    }

    /**
     * `docker run -d` failure: the daemon's own error, on stderr, exit 125.
     */
    public static function dockerLaunchFailure(string $message = 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock. Is the docker daemon running?'): string
    {
        return 'docker: Error response from daemon: '.$message."\n";
    }

    /**
     * JSON with docker's byte shape: unescaped slashes, unescaped unicode.
     */
    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
