<?php

namespace App\Services;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\MountType;
use App\Enums\SizeUnresolvedReason;
use App\Exceptions\DiscoveryFailedException;
use App\Exceptions\TimeoutException;
use App\Models\AlertDismissal;
use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Shared\ImageDigestResolver;
use App\Services\StorageDiscovery\ApplicationIdentityMatcher;
use App\Services\StorageDiscovery\ApplicationNaming;
use App\Services\StorageDiscovery\BackupPolicyDeclarationParser;
use App\Services\StorageDiscovery\ContainerFacts;
use App\Services\StorageDiscovery\ContainerMountParser;
use App\Services\StorageDiscovery\DockerVolumePath;
use App\Services\StorageDiscovery\DockerVolumeSizeParser;
use App\Services\StorageDiscovery\DuSizeParser;
use App\Services\StorageDiscovery\FileTypeProbeParser;
use App\Services\StorageDiscovery\MountSourceResolver;
use App\Services\StorageDiscovery\MountTypeDetector;
use App\Services\StorageDiscovery\StorageSignalParser;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Discovers what actually exists on a server's storage — nothing more.
 *
 * Five steps, all over ServerExecutor, all parsing raw output in PHP:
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
 *   5. a batched `stat -c '%F|%n'` file-type probe over the bind-mount
 *      candidate roots, recording `is_not_backable` for a root that is not a
 *      directory (sockets, device nodes, single-file binds),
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
 * Each staleness is also dated: stale_since is stamped once, on the run where
 * is_stale actually flips false→true, and cleared again when the mount
 * reappears — so it records WHEN the mount went, not "it is gone right now".
 *
 * A non-zero enumeration step is never read as an empty host (phase-16 audit
 * 16j): a failed `docker ps -q` raises DiscoveryFailedException for the scan
 * owner to surface as FAILED + last_scan_error, and a failed `docker inspect`
 * aborts the run before any stale marking. Both leave the stored items exactly
 * as the last good run recorded them — a transient daemon blip may never
 * corrupt state. Only an EMPTY-but-successful `docker ps -q` stales the fleet,
 * because that genuinely means "no containers are running".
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

    /**
     * Batched du: one `du -sb` over every bind-mount host path instead of one
     * round trip per path. GNU du emits one `<bytes>\t<path>` line per argument,
     * so stdout regroups by path in PHP (DuSizeParser::parseAll).
     */
    public const BATCHED_DU_COMMAND = 'du -sb {paths} 2>/dev/null';

    /**
     * Read window for the single batched du. A filesystem walk over every bind
     * mount on a real host (big media dirs, database trees) routinely exceeds
     * the executor's default 30s command window, and the whole point of the
     * batch is to amortize slow paths into one round trip — so give it a wide
     * window and let the worker wait.
     *
     * Raised 600 → 1200s for large volumes: multi-hundred-GB media/photo trees
     * (e.g. Immich's photo library, a Jellyfin `/data` union) can need more than
     * ten minutes for a cold full traversal — an on-Homelab incident. The
     * discovery supervisor's 7200s timeout still bounds the whole scan, so a
     * wider per-command window does not risk an out-of-band worker kill. The
     * per-item fallback gets a tighter window so a genuinely slow path is
     * isolated without babysitting it for ten minutes each.
     */
    public const DU_TIMEOUT_SECONDS = 1200;

    public const DU_FALLBACK_TIMEOUT_SECONDS = 120;

    /**
     * Batched version of CACHE_DIR_FIND_COMMAND: one find over every
     * signal-scanned mount root. `-printf '%p'` (full paths, not the per-item
     * `'%P'` relative form) because "relative" means something different per
     * root; StorageDiscoveryService regroups hits back onto mounts by longest
     * host-path prefix and strips each mount's root.
     */
    public const BATCHED_CACHE_DIR_FIND_COMMAND = "find {paths} -maxdepth 2 -type d \\( -name cache -o -name .cache -o -name tmp \\) -printf '%p\\n'";

    /**
     * Batched replacement for SIGNAL_COUNTS_COMMAND: one find over every mount
     * root emitting `%T@|%p` (epoch mtime | full path) per file. The per-mount
     * file_count / recently-modified counts are derived in PHP per mount (recent
     * = modified within the last day, matching the old `-mtime -1` semantics)
     * — so the batched pass never needs a second remote scan.
     */
    public const BATCHED_SIGNAL_COUNTS_COMMAND = "find {paths} -maxdepth 2 -type f -printf '%T@|%p\\n'";

    /**
     * Batched version of BACKUP_POLICY_FILE_COMMAND: a for-loop echoing a
     * `[P:<path>]` sentinel before each `cat "$p/.backup-policy" 2>/dev/null || true`.
     * BackupPolicyDeclarationParser::parseBatched re-splits the stream by
     * sentinel, keeping file-absence (empty section) the normal case.
     */
    public const BATCHED_POLICY_FILE_COMMAND = 'for p in {paths}; do echo "[P:$p]"; cat "$p/.backup-policy" 2>/dev/null || true; done';

    /**
     * Batched file-type probe for the bind-mount candidate roots (the same
     * non-volume, non-tmpfs, host-path-present set the batched du walks). GNU
     * `stat -Lc %F` prints one file-type line per argument — "directory",
     * "regular file", "regular empty file", "symbolic link", "socket", "fifo",
     * "character special file", "block special file". `%n` is included so stdout
     * regroups by path in PHP: a path that errors writes only to stderr (which is
     * suppressed) and emits no line, so argument order alone is not reliable.
     * The -L flag dereferences symlinks so we test the target's type, not the symlink's.
     */
    public const BATCHED_FILE_TYPE_COMMAND = "stat -Lc '%F|%n' {paths} 2>/dev/null";

    /** Per-item fallback for the batched file-type probe (same format, one path). Uses -L to dereference symlinks. */
    public const FILE_TYPE_COMMAND = "stat -Lc '%F|%n' {path} 2>/dev/null";

    protected ImageDigestResolver $imageDigestResolver;

    public function __construct(
        protected ServerExecutor $executor,
        ?ImageDigestResolver $imageDigestResolver = null,
    ) {
        $this->imageDigestResolver = $imageDigestResolver ?? new ImageDigestResolver($this->executor);
    }

    /**
     * Discover storage items for a server.
     *
     * @return Collection<int, StorageItem>
     *
     * @throws DiscoveryFailedException When the `docker ps -q` enumeration step
     *                                  comes back non-zero. That is a failed
     *                                  probe, not an empty host: the caller must
     *                                  surface it instead of reading an empty
     *                                  collection as "no storage here".
     */
    public function discover(Server $server): Collection
    {
        $ps = $this->executor->execute($server, 'docker ps -q');

        if ($ps->failed()) {
            // A failed probe must not corrupt state: no upsert, no stale
            // marking — the fleet keeps the facts the last good run recorded.
            $this->disconnectAndThrow($server, new DiscoveryFailedException(
                $this->failureMessage('docker ps -q', $ps),
            ));
        }

        if (trim($ps->stdout) === '') {
            $this->markAbsentItemsStale($server, collect());

            return $this->disconnectAndReturn($server, collect());
        }

        $inspect = $this->executor->execute(
            $server,
            "docker inspect --format '{{json .}}' ".ShellQuote::paths(preg_split('/\s+/', trim($ps->stdout)) ?: []),
        );

        if ($inspect->failed()) {
            // The daemon died between `ps` and `inspect`, so there is no
            // container set to parse. Abort BEFORE markAbsentItemsStale: the
            // mounts discovered by the last good run still exist, and a
            // transient blip must not mass-stale them (phase-16 audit 16j).
            Log::warning('StorageDiscoveryService: docker inspect failed, aborting run without staling items', [
                'server_id' => $server->getKey(),
                'error' => $this->failureMessage('docker inspect', $inspect),
            ]);

            return $this->disconnectAndReturn($server, collect());
        }

        $findmnt = $this->findmntFor($server);

        $items = collect();

        $containers = $this->imageDigestResolver->resolve($server, ContainerMountParser::parse($inspect->stdout));

        [$containers, $ownedContainers] = $this->partitionOwnedContainers($containers);

        $this->archiveOwnedApplications($server, $ownedContainers);

        $facts = [];

        foreach ($containers as $container) {
            $containerLabels = $container['labels'];

            $facts[] = [
                'container_name' => $container['container_name'],
                'slug' => $container['slug'] !== '' ? $container['slug'] : strtolower($container['container_name']),
                'image' => $container['image'],
                'image_title' => $containerLabels['org.opencontainers.image.title'] ?? null,
                'compose_project' => $containerLabels['com.docker.compose.project'] ?? null,
                'compose_working_dir' => $containerLabels['com.docker.compose.project.working_dir'] ?? null,
                'compose_service' => $containerLabels['com.docker.compose.service'] ?? null,
            ];
        }

        $labels = ApplicationNaming::resolve($server->getKey(), $facts)['labels'];

        // Track application IDs that have been claimed in this discovery run
        // to prevent cross-matching between different containers in the same run
        $claimedApplicationIds = [];

        foreach ($containers as $container) {
            $containerLabels = $container['labels'];

            // Use the identity matcher to find or create the application
            $matchResult = ApplicationIdentityMatcher::match(
                $server,
                $containerLabels,
                $container['container_name'],
                $container['image'],
                $container['mounts'],
                $claimedApplicationIds
            );

            $application = $matchResult['application'];
            $candidates = $matchResult['candidates'];

            $slug = $container['slug'] !== '' ? $container['slug'] : strtolower($container['container_name']);
            $name = $labels[$container['container_name']];
            $identityKey = $containerLabels['com.stratum.application'] ?? null;

            $containerFacts = ContainerFacts::fromContainer(
                $container,
                $slug,
                $name,
                $identityKey
            );

            if ($application !== null) {
                // Unique match found — update in place, preserving the application id
                $application->applyContainerFacts($containerFacts);
            } else {
                // No unique match (either no candidates or multiple) — create new row
                $application = Application::create(array_merge(
                    ['server_id' => $server->getKey()],
                    $containerFacts->toArray()
                ));

                // If there are multiple candidates, create or refresh a pending proposal
                // for the new application with the candidate IDs
                if ($candidates->count() > 1) {
                    /** @var list<int> $candidateIds */
                    $candidateIds = $candidates->pluck('id')->all();
                    $this->upsertPendingIdentityProposal($server, $application, $candidateIds);
                } elseif ($candidates->isEmpty()) {
                    // Zero candidates: check for redeploy candidates (same compose
                    // project+working_dir and mount destination set) excluding the new app
                    $redeployCandidates = ApplicationIdentityMatcher::redeployCandidates(
                        $server,
                        $containerLabels,
                        $container['mounts'],
                        $application->getKey()
                    );

                    if ($redeployCandidates->isNotEmpty()) {
                        /** @var list<int> $candidateIds */
                        $candidateIds = $redeployCandidates->pluck('id')->all();
                        $this->upsertPendingIdentityProposal($server, $application, $candidateIds);
                    }
                }
            }

            // Mark this application as claimed for this discovery run
            $claimedApplicationIds[] = $application->getKey();

            foreach ($container['mounts'] as $mount) {
                $items->push($this->upsertMount($server, $application, $mount, $findmnt));
            }
        }

        $this->markAbsentItemsStale($server, $items);

        $volumeSizes = $this->volumeSizesFor($server, $items);

        $this->batchSizes($server, $items, $volumeSizes);
        $this->batchSignals($server, $items);
        $this->batchPolicies($server, $items);
        $this->batchFileTypes($server, $items);

        return $this->disconnectAndReturn($server, $items);
    }

    /**
     * Split parsed containers into host workloads and Stratum-owned machinery.
     *
     * Owned containers (verification stacks, restore-test scratch containers,
     * restic/dump sidecars) are transient and must never become Application or
     * StorageItem rows. They are still inspected with everything else so the
     * digest resolution and expected command sequence stay unchanged.
     *
     * @param  list<T>  $containers
     * @return array{0: list<T>, 1: list<T>}
     *
     * @template T of array<string, mixed>
     */
    private function partitionOwnedContainers(array $containers): array
    {
        $partitioned = StratumOwnedContainer::partition($containers);

        return [$partitioned['workloads'], $partitioned['owned']];
    }

    /**
     * Archive any Application row that belongs to a Stratum-owned container.
     *
     * A prior version of discovery could have recorded Stratum's own scratch
     * containers as applications. Archive those rows instead of deleting them
     * (their StorageItems are staled by markAbsentItemsStale) so classification
     * and plan history keep valid foreign keys.
     *
     * @param  list<array<string, mixed>>  $ownedContainers
     */
    private function archiveOwnedApplications(Server $server, array $ownedContainers): void
    {
        $names = [];

        foreach ($ownedContainers as $container) {
            $name = $container['container_name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        if ($names === []) {
            return;
        }

        Application::where('server_id', $server->getKey())
            ->whereIn('container_name', array_values(array_unique($names)))
            ->whereNull('archived_at')
            ->update(['archived_at' => now()]);
    }

    /**
     * Create or refresh a pending ApplicationIdentityProposal for the given application
     * with the provided candidate application IDs.
     *
     * @param  list<int>  $candidateIds
     */
    private function upsertPendingIdentityProposal(Server $server, Application $application, array $candidateIds): void
    {
        ApplicationIdentityProposal::updateOrCreate(
            [
                'server_id' => $server->getKey(),
                'application_id' => $application->id,
                'status' => 'pending',
            ],
            [
                'candidate_application_ids' => $candidateIds,
            ]
        );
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
        $absent = StorageItem::where('server_id', $server->getKey());

        if (! $items->isEmpty()) {
            $absent->whereNotIn('id', $items->pluck('id')->all());
        }

        /** @var list<int> $transitioningIds */
        $transitioningIds = $absent->where('is_stale', false)->pluck('id')->all();

        if ($transitioningIds === []) {
            return;
        }

        StorageItem::whereIn('id', $transitioningIds)->update([
            'is_stale' => true,
            'stale_since' => now(),
        ]);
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
     * Disconnect, then hand the failure to the scan owner.
     *
     * The same teardown ordering as disconnectAndReturn — the raise sits in
     * the try so the session is released before the exception leaves the
     * method — but the run ends by raising rather than returning, so no
     * caller can mistake a failed probe for a result. A disconnect that itself
     * throws surfaces in place of the discovery failure, on both paths.
     */
    private function disconnectAndThrow(Server $server, DiscoveryFailedException $failure): never
    {
        try {
            throw $failure;
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * Machine-facing description of a non-zero command: which command, what
     * exit code, and the first line of the host's own stderr (the actual
     * diagnostic — e.g. "Cannot connect to the Docker daemon at …"). Only ever
     * used for the log/exception text; the user-facing sentence is the scan
     * owner's, so this never lands in the UI verbatim.
     */
    private function failureMessage(string $command, CommandResult $result): string
    {
        $stderr = preg_split('/\R/', trim($result->stderr)) ?: [];
        $firstLine = trim($stderr[0] ?? '');

        return sprintf(
            '%s failed (exit %d): %s',
            $command,
            $result->exitCode,
            $firstLine === '' ? '(no stderr)' : $firstLine,
        );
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
     * Determine mount_scope from findmnt fstype for a given host path.
     *
     * Delegates the deepest-target lookup to
     * MountSourceResolver::backing($findmnt, $hostPath), then maps the
     * resolved fstype through MountSourceResolver::isSharedRemote().
     *
     * Mapping (classification-model.md §2.1):
     *   nfs, nfs4, cifs, smb2, smb3, 9p, virtiofs, fuse.sshfs → shared_remote
     *   everything else (zfs, ext4, xfs, btrfs, tmpfs, ...) → local
     *
     * tmpfs mounts keep existing is_tmpfs semantics completely untouched.
     *
     * @param  array<int, mixed>  $findmnt
     * @return string 'shared_remote' | 'local'
     */
    private function mountScopeFor(?string $hostPath, array $findmnt): string
    {
        $backing = MountSourceResolver::backing($findmnt, $hostPath);

        if ($backing === null) {
            return 'local';
        }

        return MountSourceResolver::isSharedRemote($backing['fstype']) ? 'shared_remote' : 'local';
    }

    /**
     * @param  array{type: string, name: string, source: string, destination: string}  $mount
     * @param  array<int, mixed>  $findmnt
     */
    private function upsertMount(Server $server, Application $application, array $mount, array $findmnt): StorageItem
    {
        $hostPath = $mount['source'] !== '' ? $mount['source'] : null;

        $item = StorageItem::updateOrCreate(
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
                'is_not_backable' => false,
                'is_stale' => false,
                // A mount that reappears un-stales in place, so its staleness
                // window closes here — the next transition starts a fresh one.
                'stale_since' => null,
                'mount_scope' => $this->mountScopeFor($hostPath, $findmnt),
            ],
        );

        // Purge-on-resolve: a stale→fresh transition means this coverage gap is
        // over. Clear the per-key dismissal so a FUTURE stale episode on the same
        // item can re-nag (dismissal acknowledges the current episode only).
        // Guard on "existed before + stale_since changed to null" to avoid firing on
        // first-seen mounts (wasRecentlyCreated) where there was no prior episode.
        if (! $item->wasRecentlyCreated && $item->wasChanged('stale_since') && $item->stale_since === null) {
            AlertDismissal::query()
                ->where('server_id', $server->getKey())
                ->where('dedup_key', "required_mount_gone:{$item->id}")
                ->delete();
        }

        return $item;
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
        $hasVolume = $items->contains(fn (StorageItem $item): bool => $this->needsVolumeSize($item));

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
     * True when this item's size can only come from the once-per-run
     * `docker system df -v` map: a named-volume mount, or a bind mount whose
     * host path is a Docker volume root (or its `_data` directory).
     */
    private function needsVolumeSize(StorageItem $item): bool
    {
        if ($item->mount_type === MountType::VOLUME) {
            return $item->docker_volume_name !== null && $item->docker_volume_name !== '';
        }

        return ! $item->is_tmpfs && DockerVolumePath::volumeName($item->host_path) !== null;
    }

    /**
     * Size every item in as few round trips as the data allows.
     *
     * Named volumes take their size from the once-per-run `docker system df -v`
     * map (populateVolumeSize); bind mounts take ONE batched `du -sb <p1> <p2> ...`
     * instead of one round trip per mount — the old loop cost 4N+ SSH trips per
     * run at N mounts, dominated by per-item du/find/cat calls (the documented
     * batching order in .ai/rules/services.md, only now actually batched).
     *
     * A bind mount whose host path is a Docker volume root (or its `_data`
     * directory) is root-locked like a named volume, so it is sized from the
     * same df-v map and excluded from the du batch.
     *
     * If the batched du exceeds the SSH read deadline (a single enormous host
     * path poisons the whole batch, e.g. a multi-GB database dir), fall back to
     * per-item du so only that offending path is left unresolved — never resolve
     * a slow dir by guessing, and never let it abort the run.
     *
     * @param  Collection<int, StorageItem>  $items
     * @param  array<string, int>|null  $volumeSizes  volume-name → bytes from this run's df-v, or null if df-v timed out
     */
    private function batchSizes(Server $server, Collection $items, ?array $volumeSizes): void
    {
        foreach ($items as $item) {
            if ($item->mount_type === MountType::VOLUME) {
                $this->populateVolumeSize($item, $volumeSizes);
            } elseif ($item->host_path === null || $item->is_tmpfs) {
                if ($item->size_bytes === null) {
                    $item->size_unresolved_reason = SizeUnresolvedReason::TMPFS;
                    $item->save();
                }
            }
        }

        foreach ($items as $item) {
            if ($item->mount_type === MountType::VOLUME || $item->is_tmpfs) {
                continue;
            }

            $volumeName = DockerVolumePath::volumeName($item->host_path);

            if ($volumeName === null) {
                continue;
            }

            if ($volumeSizes === null) {
                $item->size_unresolved_reason = SizeUnresolvedReason::DF_TIMED_OUT;
            } elseif (array_key_exists($volumeName, $volumeSizes)) {
                $item->size_bytes = $volumeSizes[$volumeName];
                $item->size_unresolved_reason = null;
            } else {
                $item->size_unresolved_reason = SizeUnresolvedReason::DOCKER_INTERNAL_PATH;
            }

            $item->save();
        }

        $bindItems = $items->filter(
            fn (StorageItem $item): bool => $item->mount_type !== MountType::VOLUME
                && $item->host_path !== null
                && ! $item->is_tmpfs
                && DockerVolumePath::volumeName($item->host_path) === null,
        );

        if ($bindItems->isEmpty()) {
            return;
        }

        /** @var list<string> $paths */
        $paths = $bindItems->pluck('host_path')->all();

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{paths}', ShellQuote::paths($paths), self::BATCHED_DU_COMMAND),
                self::DU_TIMEOUT_SECONDS,
            );
        } catch (TimeoutException) {
            foreach ($bindItems as $item) {
                $this->populateBasePathDu($server, $item);
            }

            return;
        }

        $sizesByPath = collect(DuSizeParser::parseAll($result->stdout))
            ->mapWithKeys(fn (array $row): array => [$row['path'] => $row['size_bytes']]);

        foreach ($bindItems as $item) {
            $this->applyDuSize($item, $sizesByPath[$item->host_path] ?? null);
        }
    }

    /**
     * Per-item `du -sb` fallback, used only when the batched du timed out so the
     * offending path can be isolated (see batchSizes).
     */
    private function populateBasePathDu(Server $server, StorageItem $item): void
    {
        try {
            $result = $this->executor->execute(
                $server,
                'du -sb '.ShellQuote::quote($item->host_path),
                self::DU_FALLBACK_TIMEOUT_SECONDS,
            );
        } catch (TimeoutException) {
            // A slow host path (e.g. a multi-GB database volume) may exceed the
            // SSH read deadline. The executor already dropped the poisoned
            // session so the next item runs on a fresh one; leave this item's
            // size unresolved instead of aborting the whole discovery run.
            $item->size_unresolved_reason = SizeUnresolvedReason::DU_TIMED_OUT;
            $item->save();

            return;
        }

        $this->applyDuSize($item, DuSizeParser::parse($result->stdout));
    }

    /**
     * Record a bind-mount size from either the batched du map or a per-item du,
     * or leave it unresolved (same reasons as the pre-batching du branch).
     */
    private function applyDuSize(StorageItem $item, ?int $sizeBytes): void
    {
        if ($sizeBytes !== null) {
            $item->size_bytes = $sizeBytes;
            $item->save();

            return;
        }

        $item->size_unresolved_reason = str_starts_with($item->host_path ?? '', '/var/lib/docker/volumes/')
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

    /**
     * Run the cache-dir and file-count `find`s for every signal-scanned mount in
     * ONE round trip each (previously one find pair per mount), then regroup the
     * full-path output back onto mounts by longest-host-path-prefix match — so
     * adjacent/overlapping mounts like `/mnt/media` and `/mnt/media/jellyfin`
     * each receive only their own files.
     *
     * On a TimeoutException (one huge mount poisoning the batch) fall back to the
     * per-item find pair, which can still resolve every other mount.
     *
     * @param  Collection<int, StorageItem>  $items
     */
    private function batchSignals(Server $server, Collection $items): void
    {
        $signalItems = $items->filter(
            fn (StorageItem $item): bool => $item->host_path !== null && ! $item->is_tmpfs,
        )->values();

        if ($signalItems->isEmpty()) {
            return;
        }

        /** @var list<string> $paths */
        $paths = $signalItems->pluck('host_path')->all();
        $quotedPaths = ShellQuote::paths($paths);

        try {
            $cacheDirs = $this->executor->execute(
                $server,
                str_replace('{paths}', $quotedPaths, self::BATCHED_CACHE_DIR_FIND_COMMAND),
            );
            $counts = $this->executor->execute(
                $server,
                str_replace('{paths}', $quotedPaths, self::BATCHED_SIGNAL_COUNTS_COMMAND),
            );
        } catch (TimeoutException) {
            foreach ($signalItems as $item) {
                $this->populateSignals($server, $item);
            }

            return;
        }

        $dirHitsByPath = $this->groupByLongestPrefix($paths, StorageSignalParser::parseCacheDirHits($cacheDirs->stdout), fn (string $hit): string => $hit);
        $recordsByPath = $this->groupByLongestPrefix($paths, StorageSignalParser::parseFileRecords($counts->stdout), fn (array $record): string => $record['path']);
        $recentThreshold = now()->subDay()->getTimestamp();

        foreach ($signalItems as $item) {
            $mountPath = (string) $item->host_path;

            $item->cache_dir_hits = array_map(
                fn (string $fullPath): string => self::stripRoot($mountPath, $fullPath),
                $dirHitsByPath[$mountPath] ?? [],
            );

            $itemRecords = $recordsByPath[$mountPath] ?? [];
            $item->file_count = count($itemRecords);
            $item->recently_modified_file_count = count(
                array_filter($itemRecords, fn (array $record): bool => $record['modified_at'] >= $recentThreshold),
            );

            $item->save();
        }
    }

    /**
     * Reads every mount's `.backup-policy` in ONE round trip (sentinel-framed
     * for-loop — see BATCHED_POLICY_FILE_COMMAND), with the same fail-soft
     * TimeoutException fallback to the per-item read as batchSignals.
     *
     * @param  Collection<int, StorageItem>  $items
     */
    private function batchPolicies(Server $server, Collection $items): void
    {
        $policyItems = $items->filter(
            fn (StorageItem $item): bool => $item->host_path !== null && ! $item->is_tmpfs,
        );

        if ($policyItems->isEmpty()) {
            return;
        }

        /** @var list<string> $paths */
        $paths = $policyItems->pluck('host_path')->all();

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{paths}', ShellQuote::paths($paths), self::BATCHED_POLICY_FILE_COMMAND),
            );
        } catch (TimeoutException) {
            foreach ($policyItems as $item) {
                $this->populateBackupPolicy($server, $item);
            }

            return;
        }

        $declarationsByPath = collect(BackupPolicyDeclarationParser::parseBatched($result->stdout))
            ->mapWithKeys(fn (array $section): array => [$section['path'] => $section['declaration']]);

        foreach ($policyItems as $item) {
            $item->backup_policy_declaration = $declarationsByPath[$item->host_path] ?? null;
            $item->save();
        }
    }

    /**
     * Assign each item to the host path with the longest matching prefix.
     *
     * Both call sites (cache-dir hits and file records) need the same longest-prefix
     * assignment logic. This generic version takes a $pathOf callable to extract the
     * path from each item, and uniformly pre-seeds all host paths so callers never
     * depend on absent keys.
     *
     * @param  list<string>  $hostPaths
     * @param  list<T>  $items
     * @param  callable(T): string  $pathOf
     * @return array<string, list<T>>
     *
     * @template T
     */
    private function groupByLongestPrefix(array $hostPaths, array $items, callable $pathOf): array
    {
        $groups = array_fill_keys($hostPaths, []);
        $sortedPaths = self::longestFirst($hostPaths);

        foreach ($items as $item) {
            $itemPath = $pathOf($item);

            foreach ($sortedPaths as $path) {
                if (self::matchesRoot($path, $itemPath)) {
                    $groups[$path][] = $item;

                    break;
                }
            }
        }

        return $groups;
    }

    /**
     * Host paths ordered longest-first so the first match wins for the deepest
     * mount.
     *
     * @param  list<string>  $hostPaths
     * @return list<string>
     */
    private static function longestFirst(array $hostPaths): array
    {
        $sorted = $hostPaths;
        usort($sorted, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $sorted;
    }

    /**
     * True when a full path belongs to a host path's subtree (or is the root
     * itself).
     */
    private static function matchesRoot(string $hostPath, string $fullPath): bool
    {
        $root = rtrim($hostPath, '/');

        return $fullPath === $hostPath || ($root !== '' && str_starts_with($fullPath, $root.'/'));
    }

    /**
     * Make a full path relative to a mount root — recreates the per-item
     * `-printf '%P'` behaviour from a batched `'%p'` stream.
     */
    private static function stripRoot(string $hostPath, string $fullPath): string
    {
        return ltrim(substr($fullPath, strlen(rtrim($hostPath, '/'))), '/');
    }

    private function populateSignals(Server $server, StorageItem $item): void
    {
        if ($item->host_path === null || $item->is_tmpfs) {
            return;
        }

        try {
            $cacheDirs = $this->executor->execute(
                $server,
                str_replace('{path}', ShellQuote::quote($item->host_path), self::CACHE_DIR_FIND_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        try {
            $counts = $this->executor->execute(
                $server,
                str_replace('{path}', ShellQuote::quote($item->host_path), self::SIGNAL_COUNTS_COMMAND),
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
                str_replace('{path}', ShellQuote::quote($item->host_path), self::BACKUP_POLICY_FILE_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        $item->backup_policy_declaration = BackupPolicyDeclarationParser::parse($result->stdout);
        $item->save();
    }

    /**
     * Probe every bind-mount candidate root's filesystem object type in ONE round
     * trip (`stat -c '%F|%n'`), marking is_not_backable when the root is anything
     * but a directory. VOLUME roots are always directories and tmpfs is ephemeral,
     * so candidates are the same non-volume / non-tmpfs / host_path-present set
     * batchSizes walks. A missing/skipped line leaves the fact false — never claim
     * NOT_BACKABLE without the probe confirming it.
     *
     * On a batched TimeoutException fall back per-item (same fail-soft contract as
     * batchSignals/batchPolicies) so one slow path cannot lose the fact for every
     * mount.
     *
     * @param  Collection<int, StorageItem>  $items
     */
    private function batchFileTypes(Server $server, Collection $items): void
    {
        $probeItems = $items->filter(
            fn (StorageItem $item): bool => $item->mount_type !== MountType::VOLUME && $item->host_path !== null && ! $item->is_tmpfs,
        )->values();

        if ($probeItems->isEmpty()) {
            return;
        }

        /** @var list<string> $paths */
        $paths = $probeItems->pluck('host_path')->all();

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{paths}', ShellQuote::paths($paths), self::BATCHED_FILE_TYPE_COMMAND),
            );
        } catch (TimeoutException) {
            foreach ($probeItems as $item) {
                $this->populateFileType($server, $item);
            }

            return;
        }

        $typesByPath = FileTypeProbeParser::parseAll($result->stdout);
        foreach ($probeItems as $item) {
            $type = $typesByPath[$item->host_path] ?? null;
            $item->is_not_backable = $type !== null && $type !== 'directory';
            $item->save();
        }
    }

    /**
     * Per-item fallback for the batched file-type probe.
     */
    private function populateFileType(Server $server, StorageItem $item): void
    {
        if ($item->host_path === null || $item->is_tmpfs) {
            return;
        }

        try {
            $result = $this->executor->execute(
                $server,
                str_replace('{path}', ShellQuote::quote($item->host_path), self::FILE_TYPE_COMMAND),
            );
        } catch (TimeoutException) {
            return;
        }

        $typesByPath = FileTypeProbeParser::parseAll($result->stdout);
        $type = $typesByPath[$item->host_path] ?? null;
        $item->is_not_backable = $type !== null && $type !== 'directory';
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
}
