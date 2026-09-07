<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Enums\SizeUnresolvedReason;
use App\Exceptions\TimeoutException;
use App\Models\Application;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\BackupPolicyDeclarationParser;
use App\Services\StorageDiscovery\ContainerMountParser;
use App\Services\StorageDiscovery\DockerVolumeSizeParser;
use App\Services\StorageDiscovery\DuSizeParser;
use App\Services\StorageDiscovery\MountTypeDetector;
use App\Services\StorageDiscovery\StorageSignalParser;
use Illuminate\Support\Collection;

/**
 * Discovers what actually exists on a server's storage — nothing more.
 *
 * Three steps, all over ServerExecutor, all parsing raw output in PHP:
 *   1. `docker inspect` running containers into Application + StorageItem rows,
 *   2. `docker system df -v` once per run for named volumes + `du -sb
 *      <host-path>` per bind mount into size_bytes (volume paths are root-locked
 *      and un-`du`-able; tmpfs mounts stay unsized),
 *   3. `find`-based signals (cache-named dirs, file count, recently-modified
 *      file count) into StorageItem's signal columns, plus a tmpfs mount-type
 *      hint derived from the existing HostFact's findmnt table,
 *   4. `cat` of a `.backup-policy` file at the mount root into
 *      StorageItem.backup_policy_declaration — an EXPLICIT-tier signal for the
 *      Phase 2 engine (classification-model.md §2.1), recorded here as a fact,
 *      not interpreted.
 *
 * Step 4 is part of discovery because the `.backup-policy` file is host-side
 * state ("what exists"), not something classification can derive on its own.
 * The engine reads backup_policy_declaration like it reads is_tmpfs or
 * cache_dir_hits; it never re-derives the file.
 *
 * This service is the outer boundary of architecture.md's three-layer model:
 * it records "what exists" and never judges it. There is intentionally no
 * data_nature/tier logic here — that belongs to the Phase 2 classification
 * engine. Mounts are recorded as they are (volume, bind, or tmpfs); whether a
 * tmpfs mount or a cache-named directory implies anything about the data is
 * left entirely to the reader.
 *
 * StorageItems upsert on (server_id, application_id, mount_path), so two
 * unrelated containers mounting different volumes at the same in-container
 * destination stay separate rows. Rows from the previous run whose mount is
 * absent from the latest docker inspect output are soft-marked is_stale = true
 * (never hard-deleted — Phase 2 Classification and BackupPlanItem rows may
 * reference them); a mount that reappears on a later run is un-staled again.
 *
 * Discovery opens its own ServerExecutor session (reusing a cached one if a
 * prior probe left it open, otherwise fresh — see architecture.md's host
 * connection flow) and disconnects when the batch is done, mirroring
 * ConnectionProbe's lifecycle handling.
 */
class StorageDiscoveryService
{
    /**
     * Cache/tmp-named directories under a mount, `-printf '%P'` so paths come
     * back relative to the mount root. The parenthesized expression keeps
     * `-type d` scoped to the name match (the un-parenthesized `-o` form would
     * drop the type filter for `.cache`/`tmp`).
     */
    public const CACHE_DIR_FIND_COMMAND = "find {path} -maxdepth 2 -type d \\( -name cache -o -name .cache -o -name tmp \\) -printf '%P\\n'";

    /**
     * Two `find | wc -l` counts in one round trip, labelled for PHP-side parsing.
     * `file_count` is the total file count at depth ≤ 2; `recently_modified` is
     * the subset modified within the last day — the two file-count /
     * modification-frequency hints the classification engine reads later.
     */
    public const SIGNAL_COUNTS_COMMAND = 'printf "file_count="; find {path} -maxdepth 2 -type f | wc -l; printf "recently_modified="; find {path} -maxdepth 2 -type f -mtime -1 | wc -l';

    /**
     * Reads the `.backup-policy` file at a mount root (classification-model.md
     * §2.1). `2>/dev/null || true` makes absence of the file the normal case:
     * empty stdout, exit code 0 — never a failure the caller has to special-case.
     */
    public const BACKUP_POLICY_FILE_COMMAND = 'cat {path}/.backup-policy 2>/dev/null || true';

    public function __construct(protected ServerExecutor $executor) {}

    /**
     * Discover storage items for a server.
     *
     * @return Collection<int, StorageItem>
     */
    public function discover(Server $server): Collection
    {
        $ps = $this->executor->execute($server, 'docker ps -q');

        if ($ps->failed()) {
            return $this->disconnectAndReturn($server, collect());
        }

        if (trim($ps->stdout) === '') {
            $this->markAbsentItemsStale($server, collect());

            return $this->disconnectAndReturn($server, collect());
        }

        $inspect = $this->executor->execute(
            $server,
            "docker inspect --format '{{json .}}' ".implode(' ', preg_split('/\s+/', trim($ps->stdout)) ?: []),
        );

        $findmnt = $this->findmntFor($server);

        $items = collect();

        foreach (ContainerMountParser::parse($inspect->stdout) as $container) {
            $application = Application::updateOrCreate(
                ['server_id' => $server->getKey(), 'container_name' => $container['container_name']],
                [
                    'slug' => $container['slug'] !== '' ? $container['slug'] : strtolower($container['container_name']),
                    'name' => self::humanize($container['slug'] !== '' ? $container['slug'] : $container['container_name']),
                    'image' => $container['image'],
                    'metadata' => ['labels' => $container['labels']],
                ],
            );

            foreach ($container['mounts'] as $mount) {
                $items->push($this->upsertMount($server, $application, $mount, $findmnt));
            }
        }

        $this->markAbsentItemsStale($server, $items);

        $volumeSizes = $this->volumeSizesFor($server, $items);

        foreach ($items as $item) {
            $this->populateSize($server, $item, $volumeSizes);
        }

        foreach ($items as $item) {
            $this->populateSignals($server, $item);
        }

        foreach ($items as $item) {
            $this->populateBackupPolicy($server, $item);
        }

        return $this->disconnectAndReturn($server, $items);
    }

    /**
     * Soft-mark this server's StorageItems stale when their mount was not part
     * of the latest discovery run.
     *
     * Only rows that were not just (re)created this run are touched, keyed on
     * (server_id, application_id, mount_path). Stale is the persistent remnant
     * of a mount that has since disappeared — a hard delete would risk FK
     * references from Classification or BackupPlanItem, so the row stays.
     *
     * @param  Collection<int, StorageItem>  $items  Items upserted by this run
     */
    private function markAbsentItemsStale(Server $server, Collection $items): void
    {
        $currentIds = $items->pluck('id');

        if ($currentIds->isEmpty()) {
            StorageItem::where('server_id', $server->getKey())->update(['is_stale' => true]);

            return;
        }

        StorageItem::where('server_id', $server->getKey())
            ->whereNotIn('id', $currentIds->all())
            ->update(['is_stale' => true]);
    }

    /**
     * @param  Collection<int, StorageItem>  $items
     * @return Collection<int, StorageItem>
     */
    private function disconnectAndReturn(Server $server, Collection $items): Collection
    {
        try {
            return $items;
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function findmntFor(Server $server): array
    {
        $hostFact = HostFact::where('server_id', $server->getKey())->first();

        if ($hostFact === null || ! is_array($hostFact->disk_layout['findmnt'] ?? null)) {
            return [];
        }

        return $hostFact->disk_layout['findmnt'];
    }

    /**
     * @param  array{type: string, name: string, source: string, destination: string}  $mount
     * @param  array<int, mixed>  $findmnt
     */
    private function upsertMount(Server $server, Application $application, array $mount, array $findmnt): StorageItem
    {
        $hostPath = $mount['source'] !== '' ? $mount['source'] : null;

        return StorageItem::updateOrCreate(
            ['server_id' => $server->getKey(), 'application_id' => $application->getKey(), 'mount_path' => $mount['destination']],
            [
                'name' => self::mountName($mount),
                'host_path' => $hostPath,
                'docker_volume_name' => self::dockerVolumeName($mount),
                'mount_type' => MountType::tryFrom($mount['type']),
                'backup_policy_declaration' => null,
                'size_bytes' => null,
                'size_unresolved_reason' => null,
                'cache_dir_hits' => [],
                'file_count' => null,
                'recently_modified_file_count' => null,
                'is_tmpfs' => MountTypeDetector::detect($mount['type'], $hostPath ?? '', $findmnt),
                'is_stale' => false,
            ],
        );
    }

    /**
     * Run `docker system df -v` ONCE per discovery run, not once per volume
     * item — the command is resource-intensive (Docker traverses the filesystem
     * of every image, container, and volume), so per-item invocation would issue
     * N redundant SSH round-trips for identical output. Only executes when this
     * run actually has a volume item; otherwise the map stays empty and no
     * command is issued.
     *
     * Returns null ONLY when the df-v execute() timed out (the whole run's
     * volume sizes are unresolvable); [] when no volume item requires df-v;
     * otherwise the parsed volume-name → bytes map.
     *
     * @param  Collection<int, StorageItem>  $items
     * @return array<string, int>|null volume-name → bytes keyed on docker_volume_name,
     *                                 or null if the df-v timed out
     */
    private function volumeSizesFor(Server $server, Collection $items): ?array
    {
        $hasVolume = $items->contains(
            fn (StorageItem $item): bool => $item->mount_type === MountType::VOLUME
                && $item->docker_volume_name !== null
                && $item->docker_volume_name !== '',
        );

        if (! $hasVolume) {
            return [];
        }

        try {
            $result = $this->executor->execute($server, 'docker system df -v');
        } catch (TimeoutException) {
            // df traverses every volume's filesystem and can exceed the SSH read
            // deadline (same fail-soft pattern as a slow `du` — the executor
            // already dropped the poisoned session). Leave volume sizes
            // unresolved for this run; bind/tmpfs sizing is unaffected. Null
            // signals the DF_TIMED_OUT reason to every volume row.
            return null;
        }

        return DockerVolumeSizeParser::parseAll($result->stdout);
    }

    /**
     * @param  array<string, int>|null  $volumeSizes  volume-name → bytes from this run's df-v, or null if df-v timed out
     */
    private function populateSize(Server $server, StorageItem $item, ?array $volumeSizes): void
    {
        if ($item->mount_type === MountType::VOLUME) {
            $this->populateVolumeSize($item, $volumeSizes);

            return;
        }

        if ($item->host_path === null || $item->is_tmpfs) {
            if ($item->size_bytes === null) {
                $item->size_unresolved_reason = SizeUnresolvedReason::TMPFS;
                $item->save();
            }

            return;
        }

        try {
            $result = $this->executor->execute($server, 'du -sb '.self::shellQuote($item->host_path));
        } catch (TimeoutException) {
            // A slow host path (e.g. a multi-GB database volume) may exceed the
            // SSH read deadline. The executor already dropped the poisoned
            // session so the next item runs on a fresh one; leave this item's
            // size unresolved instead of aborting the whole discovery run.
            $item->size_unresolved_reason = SizeUnresolvedReason::DU_TIMED_OUT;
            $item->save();

            return;
        }

        $sizeBytes = DuSizeParser::parse($result->stdout);

        if ($sizeBytes !== null) {
            $item->size_bytes = $sizeBytes;
            $item->save();

            return;
        }

        $item->size_unresolved_reason = str_starts_with($item->host_path, '/var/lib/docker/volumes/')
            ? SizeUnresolvedReason::DOCKER_INTERNAL_PATH
            : SizeUnresolvedReason::DU_NO_DATA;
        $item->save();
    }

    /**
     * Size a named-volume mount from the once-per-run `docker system df -v`
     * map, keyed on docker_volume_name (never `du`, never the display `name`).
     *
     * A volume's host_path is the root-locked `/var/lib/docker/volumes/<name>/_data`
     * dir the non-root SSH user can't `du`, so the only reliable size is Docker's
     * own accounting. If the volume is absent from the map (it vanished between
     * inspect and df, or its row was unparseable) leave it unresolved — never
     * fall back to `du` on the root-owned path.
     *
     * @param  array<string, int>|null  $volumeSizes
     */
    private function populateVolumeSize(StorageItem $item, ?array $volumeSizes): void
    {
        if ($volumeSizes === null) {
            $item->size_unresolved_reason = SizeUnresolvedReason::DF_TIMED_OUT;
            $item->save();

            return;
        }

        $volumeName = $item->docker_volume_name;

        // upsertMount only sets VOLUME with a non-empty docker_volume_name, but
        // guard defensively — if it is somehow null/empty, leave unresolved
        // rather than keying on nothing or falling back to `du`. Never throw.
        if ($volumeName === null || $volumeName === '') {
            $item->size_unresolved_reason = SizeUnresolvedReason::VOLUME_NAME_NULL;
            $item->save();

            return;
        }

        $sizeBytes = $volumeSizes[$volumeName] ?? null;

        if ($sizeBytes !== null) {
            $item->size_bytes = $sizeBytes;
            $item->save();

            return;
        }

        $item->size_unresolved_reason = SizeUnresolvedReason::VOLUME_MISSING_FROM_DF;
        $item->save();
    }

    private function populateSignals(Server $server, StorageItem $item): void
    {
        if ($item->host_path === null || $item->is_tmpfs) {
            return;
        }

        try {
            $cacheDirs = $this->executor->execute(
                $server,
                str_replace('{path}', self::shellQuote($item->host_path), self::CACHE_DIR_FIND_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        try {
            $counts = $this->executor->execute(
                $server,
                str_replace('{path}', self::shellQuote($item->host_path), self::SIGNAL_COUNTS_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        $item->cache_dir_hits = StorageSignalParser::parseCacheDirHits($cacheDirs->stdout);
        $item->fill(StorageSignalParser::parseCounts($counts->stdout));
        $item->save();
    }

    private function populateBackupPolicy(Server $server, StorageItem $item): void
    {
        if ($item->host_path === null || $item->is_tmpfs) {
            return;
        }

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{path}', self::shellQuote($item->host_path), self::BACKUP_POLICY_FILE_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        $item->backup_policy_declaration = BackupPolicyDeclarationParser::parse($result->stdout);
        $item->save();
    }

    /**
     * @param  array{type: string, name: string, source: string, destination: string}  $mount
     */
    private static function dockerVolumeName(array $mount): ?string
    {
        if (MountType::tryFrom($mount['type']) !== MountType::VOLUME || $mount['name'] === '') {
            return null;
        }

        return $mount['name'];
    }

    /**
     * @param  array{type: string, name: string, source: string, destination: string}  $mount
     */
    private static function mountName(array $mount): string
    {
        if ($mount['type'] === 'volume' && $mount['name'] !== '') {
            return $mount['name'];
        }

        $path = $mount['type'] === 'tmpfs' ? $mount['destination'] : $mount['source'];

        return basename($path) !== '' ? basename($path) : $mount['destination'];
    }

    private static function humanize(string $slug): string
    {
        return ucfirst(str_replace('-', ' ', $slug));
    }

    /**
     * Single-quote a path for embedding in a remote shell command.
     */
    private static function shellQuote(string $path): string
    {
        return "'".str_replace("'", "'\\''", $path)."'";
    }
}
