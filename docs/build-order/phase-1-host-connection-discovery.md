## 1 — Host connection & discovery

### 1.1 — SshServerExecutor implementation

- [x] Implement `SshServerExecutor::execute()` using `ssh2_connect` /
      `ssh2_auth_pubkey_file` (or Laravel Herd's SSH wrapper if already in use) — returns
      `CommandResult` with `exit_code`, `stdout`, `stderr` — **done 2026-09-02**
      (`app/Services/SshServerExecutor.php`. **Library choice reconsidered 2026-09-02:**
      `SshConnection` wraps **phpseclib** (`phpseclib4\Net\SSH2`) instead of ext-ssh2.
      phpseclib is pure PHP — no compiled C extension to install on every container/CI
      runner — which fits roadmap.md's single-container shipping model. It also authenticates
      directly from the in-memory `Server.ssh_key` PEM content via
      `PublicKeyLoader::loadPrivateKey()`, avoiding the temp-file path that
      `ssh2_auth_pubkey_file` requires. The `ssh2_*`-declaring `phpstan-stubs/ssh2.php` and
      its `phpstan.neon` `scanFiles` wiring were removed as unnecessary. `SshServerExecutor`,
      `CommandResult`, and the exception classes were unchanged.)
- [x] Unit test: mock the SSH transport seam, verify `CommandResult` shape on success and
      failure — **done 2026-09-02** (`tests/Unit/SshServerExecutorTest.php` — 8 cases: success,
      non-zero exit preserved, connection-refused, auth-failed, timeout, stderr,
      non-domain exception passthrough, empty output; and `tests/Unit/SshConnectionTest.php`
      — 10 cases covering the phpseclib wrapper: connection/auth/timeout exception
      translation, CommandResult field assembly, non-zero exit, empty output, unrelated
      exception passthrough)
- [x] Handle connection-refused, auth-failed, and timeout cases with distinct, catchable
      exceptions (not just a generic `RuntimeException`) — **done 2026-09-02**
      (`app/Exceptions/ConnectionException.php`, `app/Exceptions/AuthenticationException.php`,
      `app/Exceptions/TimeoutException.php` — all extend `RuntimeException`, each catchable
      independently; the executor's `execute()` lets each propagate distinctly)
- [x] Confirm no other code path shells out directly — grep for `exec(`, `shell_exec(`,
      `proc_open(`, `Symfony\Component\Process` outside of `SshServerExecutor` — **done
      2026-09-02** — the only matches are `SshServerExecutor`/`SshConnection`'s own
      `exec()`/`->exec()` transport calls; no production code bypasses `ServerExecutor` for
      remote command execution

### 1.2 — Host fact model + connection probe

- [x] Connection probe service: runs `uname -a`, `docker version --format '{{json .}}'`,
      `docker info --format '{{json .}}'`, `df -h`, `lsblk -J`, `findmnt -J` — all in one
      SSH session, not six separate connections — **done 2026-09-02**
      (`app/Services/ConnectionProbe.php`). All six dispatch through `ServerExecutor`
      (the probe type-hints the `ServerExecutor` interface; the connection-cache session
      still comes from `SshServerExecutor`). End of batch calls
      `$executor->disconnect($server)` (not `disconnectAll()`) so other servers' cached
      sessions are untouched. `docker info` is run as a reachability/capability check only
      — its output is deliberately not persisted (see design notes in
      `ConnectionProbe::additionalFacts()` docblock). **Follow-up 2026-09-02:** `disconnect()`
      was promoted from SSH-specific public API to the `ServerExecutor` interface itself so
      the probe (and any host code) never binds to the concrete class (see `architecture.md`).
- [x] Parse each command's raw output into `HostFact` columns (OS, kernel, Docker version,
      disk layout) — parsing happens in PHP, never on the remote host — **done 2026-09-02**
      (`app/Services/ConnectionProbe/OsParser.php`,
      `app/Services/ConnectionProbe/DockerVersionParser.php`,
      `app/Services/ConnectionProbe/DiskLayoutParser.php`). `disk_layout` folds in `lsblk`
      (blockdevices verbatim) + `findmnt` (filesystems verbatim) + df usage (parsed rows).
      `uname` → `os`/`kernel`, `docker version` → `docker_version` (Server.Version).
- [x] Store parsed facts on `HostFact` row (upsert keyed on `server_id`, re-created or
      updated per probe run, never appended) — **done 2026-09-02**
      (`HostFact::updateOrCreate(['server_id' => …], …)` with `probed_at = now()`).
      Proxmox fields are left at their defaults — 1.3 owns them.
- [x] Unit tests: fixture each command's raw output (realistic shapes from a real Docker
      host), assert parsed `HostFact` field values — **done 2026-09-02**
      (`tests/Unit/ConnectionProbe/OsParserTest.php`,
      `tests/Unit/ConnectionProbe/DockerVersionParserTest.php`,
      `tests/Unit/ConnectionProbe/DiskLayoutParserTest.php` — real `uname -a` lines,
      real `docker version`/`lsblk -J`/`findmnt -J` JSON shapes, real `df -h` layout,
      mount points with spaces, empty/malformed input)
- [x] Feature test: `ServerExecutor` stub returns canned output for all six commands,
      probe writes a correct `HostFact`; second probe run updates the same row rather than
      duplicating; `disconnect()` called exactly once per successful batch — **done
      2026-09-02** (`tests/Feature/ConnectionProbeTest.php`, no live SSH)

### 1.3 — Proxmox guest detection (same probe, separate parse)

- [x] Add `dmidecode -s system-manufacturer` (via narrowly scoped sudo) or read
      `/sys/class/dmi/id/sys_vendor` to the same single probe session as 1.2 —
      **done 2026-09-04**. Chose the no-sudo path: `cat /sys/class/dmi/id/sys_vendor`
      (world-readable sysfs; dmidecode needs root) for VM detection, and
      `cat /run/systemd/container` (systemd's world-readable copy of the `$container`
      env var it received as PID 1) for LXC detection — `/proc/1/environ` is root-only.
      No sudoers rule was added. Both commands ride the same cached SSH session and
      batch (`CONTAINER_SIGNAL_COMMAND` / `DMI_VENDOR_COMMAND` on `ConnectionProbe`);
      the existing `lsblk -J` output is reused for pool names — no extra command.
      (`app/Services/ConnectionProbe.php`, `app/Services/ConnectionProbe/ProxmoxGuestDetector.php`)
- [x] Parse output → set `host_facts.is_proxmox_guest` (bool),
      `host_facts.proxmox_guest_type` (`vm` | `lxc` | `null`) — **done 2026-09-04**.
      LXC via the container signal (any `lxc`-prefixed value, covers `lxc` and
      `lxc-libvirt`), VM via a case-insensitive `qemu|kvm` match on the DMI vendor,
      everything else bare-metal `null`. LXC is checked first (containers have no DMI).
      `ProxmoxGuestType` enum from 0.2 is used, never a magic string.
- [x] If `is_proxmox_guest == true`, also gather `proxmox_storage_pools` (string[]) from
      guest-side signal — `lsblk` pool names or a well-known Proxmox config path;
      `null` if not a guest — **done 2026-09-04**. Added
      `host_facts.proxmox_storage_pools` (nullable JSON) via
      `2026_09_04_000001_add_proxmox_storage_pools_to_host_facts_table.php` — the only
      field added in this phase, to an existing model (flagged, not a frozen-model
      change). Pools are parsed from the same `lsblk -J` output: LVM volume-group
      names (`pve-root` → `pve`), `zpool`-typed device names (`rpool`), and `zvol`
      prefixes (`tank/data/...` → `tank`); `null` when not a guest, `[]` when a guest
      exposes no pools. These are the pool identifiers visible *inside* the guest —
      PVE-side names like `local-lvm`/`local-zfs` are not exposed to guests, so the
      underlying VG/zpool name is the honest signal (see `ProxmoxGuestDetector`).
- [x] Unit tests: fixture manufacturer strings for VM (`QEMU`, `KVM`), LXC (`LXC`), and
      bare-metal (`Dell Inc.`) — assert correct `ProxmoxGuestType` and `storage_pools`
      — **done 2026-09-04** (`tests/Unit/ConnectionProbe/ProxmoxGuestDetectorTest.php`:
      QEMU/KVM VM, `lxc`/`lxc-libvirt` container, `Dell Inc.` bare metal, `docker`
      container signal not misread as LXC, LVM/zpool/zvol pool parsing incl. dedupe +
      sort, empty/malformed lsblk).
- [x] Verify facts are cached (not re-derived on every classification run) — upsert
      keyed on `server_id`, re-checked only on manual re-scan — **done 2026-09-04**.
      `ConnectionProbeTest` extended (not duplicated): the Proxmox signals run in the
      same 8-command batch with a single `disconnect()` (one SSH session for the whole
      probe), facts land on the same `HostFact` row as the 1.2 facts, and a second
      probe run updates that same row (still exactly one `HostFact` per server).

### 1.4 — Storage discovery service

- [x] `StorageDiscoveryService` — accepts `Server` + existing `HostFact`, returns
      `StorageItem` collection; no classification logic inside this service — **done
      2026-09-04** (`app/Services/StorageDiscoveryService.php`). Reads
      `HostFact.disk_layout['findmnt']` for the tmpfs mount-type hint but still runs
      when no probe fact exists yet. Opens its own session via `ServerExecutor`
      (reusing a cached one if the probe left it open — the architecture diagram
      keeps discovery as a distinct step after the probe, not bound to the probe's
      single-session requirement) and disconnects it at the end of the batch,
      mirroring `ConnectionProbe`.
- [x] Step 1: `docker inspect --format '{{json .}}' $(docker ps -q)` → parse mounts,
      image name, container name into `Application` + `StorageItem` rows — **done
      2026-09-04**. Split into `docker ps -q` followed by a conditional inspect so an
      empty container list degrades to zero rows instead of a docker inspect error.
      Newline-delimited JSON is parsed by
      `app/Services/StorageDiscovery/ContainerMountParser.php` (which also derives the
      Application slug from the image name). Applications upsert on
      `(server_id, container_name)`; StorageItems upsert on
      `(server_id, application_id, mount_path)`. Container labels are stored on
      `Application.metadata` so Phase 2's EXPLICIT matcher
      (`backup: none|daily|…`) has them.
- [x] Step 2: for each mount path, run `du -sb <path>` via `ServerExecutor` → populate
      `StorageItem.size_bytes` — **done 2026-09-04**
      (`app/Services/StorageDiscovery/DuSizeParser.php`; skipped for tmpfs mounts,
      which have no host-side data to measure).
- [x] Step 3: `find <path> -maxdepth 2 -type d -name 'cache' -o -name '.cache' -o -name
      'tmp'` (or similar) → populate `StorageItem` signal fields used later by the
      classification engine (file-count hints, modification-frequency hints) — **done
      2026-09-04**. The find expression is parenthesized
      (`-type d \( -name cache -o -name .cache -o -name tmp \)`) so `-type d` stays
      scoped to the name match, and `-printf '%P'` returns paths relative to the mount
      root (GNU find — consistent with the util-linux/GNU shapes already relied on by
      1.2/1.3). A second labelled command folds two `find | wc -l` counts — total
      files and files modified within a day — into one round trip. Parsed by
      `app/Services/StorageDiscovery/StorageSignalParser.php`.
      **Migration additions (flagged, same pattern as 1.3's `proxmox_storage_pools`):**
      `2026_09_04_000002_add_discovery_signals_to_storage_items_table.php` adds
      `host_path`, `cache_dir_hits` (json), `file_count`,
      `recently_modified_file_count`, `is_tmpfs`, and a unique
      `(server_id, mount_path)` index to `storage_items`;
      `2026_09_04_000003_rekey_storage_items_and_add_is_stale_table.php` replaces that
      index with `(server_id, application_id, mount_path)` and adds `is_stale`
      (default false). Design calls recorded:
      - `mount_path` stores the **container destination** (what Phase 2 curated rules
        match on — e.g. Jellyfin `/cache/transcodes`) while `host_path` stores the
        host-side volume/bind `Source` that `du`/`find` actually run against. tmpfs
        mounts get `mount_path` only (`host_path` null) and are skipped by Steps 2–3.
      - `is_tmpfs` is set when Docker's mount type is `tmpfs` **or** the host path
        resolves inside a tmpfs entry in `HostFact.disk_layout['findmnt']` (catches a
        bind mount of a host tmpfs like `/dev/shm`).
      - **Stale handling (resolved, not flagged):** any `StorageItem` whose
        `(server_id, application_id, mount_path)` was absent from the latest run's
        `docker inspect` set is soft-marked `is_stale = true` — never hard-deleted,
        so future `Classification`/`BackupPlanItem` FKs stay intact. A mount that
        reappears on a later run is un-staled again. An empty-but-successful
        `docker ps -q` (zero running containers) stales the server's rows; a *failed*
        `docker ps` (daemon/connection error) stales nothing — a failed probe never
        corrupts state.
      - **Collision rekey (resolved, not flagged):** the original
        `(server_id, mount_path)` unique key can collide in ordinary Compose setups —
        two unrelated containers mounting different volumes at the same in-container
        destination (e.g. both use `/data`). Key is now
        `(server_id, application_id, mount_path)`, so both rows survive.

      **Follow-up 2026-09-04:** both the above were reviewed against the "flagged"
      list before Phase 1.5 and implemented — stale columns/keys and the collision
      regression (two containers sharing `/data`, asserted as two rows) are covered by
      new tests in `tests/Feature/StorageDiscoveryServiceTest.php`.
- [x] Unit tests: fixture `docker inspect` output (2–3 containers: one with volumes,
      one with only tmpfs, one DB container), assert correct `Application` and
      `StorageItem` records created — **done 2026-09-04**
      (`tests/Unit/StorageDiscovery/ContainerMountParserTest.php`,
      `tests/Unit/StorageDiscovery/DuSizeParserTest.php`,
      `tests/Unit/StorageDiscovery/StorageSignalParserTest.php`,
      `tests/Unit/StorageDiscovery/MountTypeDetectorTest.php` — realistic
      `docker inspect` / `du -sb` / find / findmnt shapes, no live SSH).
- [x] Unit tests: fixture `du` output, assert `size_bytes` populated correctly —
      **done 2026-09-04** (`DuSizeParserTest` covers single and multi-path output,
      CRLF, and malformed → null).
- [x] No tests that require a live SSH connection — all based on `ServerExecutor` stubs
      with realistic output fixtures — **done 2026-09-04**
      (`tests/Feature/StorageDiscoveryServiceTest.php` — full three-step run against a
      mocked executor, exact command-order assertion, tmpfs skipped by du/find,
      re-run updates existing rows instead of duplicating, empty `docker ps` handled,
      two containers sharing a mount_path kept as separate rows, removed container
      staled / remaining updated on re-run, reappearing container un-staled).

  **Follow-up 2026-09-05 — added Step 4:** the `.backup-policy` file read
  (`cat <host_path>/.backup-policy 2>/dev/null || true`, tolerant of absence) into
  `StorageItem.backup_policy_declaration` (nullable string — presence is `IS NOT NULL`,
  no separate boolean). Migration
  `2026_09_05_000001_add_backup_policy_declaration_to_storage_items_table.php`
  (flagged, same pattern as 1.3/1.4's earlier additions). Parsed by
  `app/Services/StorageDiscovery/BackupPolicyDeclarationParser.php` (raw trimmed
  content as-is; only `persistent`/`cache` count as valid declarations at
  classification time, `classification-model.md` §2.1). Skipped for tmpfs mounts
  (no host_path), same as Steps 2–3. Discovery remains judgment-free — the
  declaration is recorded as a fact, never interpreted here.

  **Follow-up (discovered post-build) — named-volume sizing gap:** `du -sb`
  silently fails on `Type: "volume"` mounts because their host-side path
  (`/var/lib/docker/volumes/<name>/_data`) is root-locked, independent of
  `docker` group membership — confirmed via a real homelab host showing
  populated sizes for bind-mounted `StorageItem`s and null sizes for every
  named-volume-backed one. See `architecture.md`'s "Storage sizing: bind
  mounts vs. named volumes" section for the full explanation and the
  dual-strategy fix (`du` for bind, `docker system df -v` for volume).

  - [x] Persist the Docker mount `Type` (`bind` | `volume` | `tmpfs`) on
        `StorageItem` if not already captured distinctly from the existing
        `is_tmpfs` boolean — confirm current state before adding a column;
        `ContainerMountParser` already reads `Type` to feed
        `MountTypeDetector::detect()` for `is_tmpfs`, so this may be "expose
        what's already parsed" rather than "add new parsing." Current state
        (2026-09-07): the raw `Type` is dropped after detection — only the
        boolean `is_tmpfs` is persisted. Done 2026-09-07: added nullable
        `StorageItem.mount_type` (plain string column + `App\Enums\MountType`
        enum cast, per `.ai/rules/models.md`), populated by
        `StorageDiscoveryService::upsertMount()` from the already-parsed
        `$mount['type']`; no data migration (existing rows stay null until
        re-scanned); `is_tmpfs`/`MountTypeDetector`/`ContainerMountParser`
        untouched.
  - [x] For `Type: "volume"` mounts, persist the Docker volume `Name` —
        needed to key the `docker system df -v` lookup, since volume sizing
        isn't path-based. Current state (2026-09-07): the volume name already
        lands in the overloaded `StorageItem.name` display field via
        `StorageDiscoveryService::mountName()` — evaluate whether that's
        sufficient for the lookup key or whether it deserves a dedicated,
        non-display column. Done 2026-09-07: added nullable
        `StorageItem.docker_volume_name` (plain string column, no enum — it is
        an arbitrary daemon name, not a closed set), populated by
        `StorageDiscoveryService::upsertMount()` for `mount_type === VOLUME`
        rows only, null otherwise. Decision: a dedicated column, NOT the
        overloaded `name` — `name` means "volume name" only when
        `mount_type === VOLUME` and is human-facing display text (rendered in
        the servers/classifications views), so using it as the `df -v` key
        would implicitly couple the sizing branch to that display encoding and
        collapse a machine-key into a string views may change/truncate.
        `docker_volume_name` mirrors `host_path`: a single raw-fact column.
        `name`/`mountName()` untouched (display write kept). No data migration
        (existing rows stay null until re-scanned); bind/tmpfs rows stay null.
  - [x] New parser: `DockerVolumeSizeParser` (or similar, matching the
        `DuSizeParser` precedent's one-concern-per-class convention) —
        parses `docker system df -v` output, matches by volume name, returns
        bytes. Confirm the actual output format (`--format` flag support on
        `system df -v` has been historically inconsistent across Docker
        versions — verify against a real Docker version before assuming
        `--format '{{json .}}'` works cleanly; fall back to parsing the
        default tabular output if needed, and document which approach was
        used and why). Done 2026-09-07: `--format` has NO effect when
        `--verbose` is passed (`docker system df --format json` only
        structures the summary rows — `.Type`/`.TotalCount`/`.Active`/
        `.Size`/`.Reclaimable` — per category, with no per-volume data), so
        the default tabular `-v` output is the only parseable form; plain
        tabular parsing chosen (no live box needed to settle it). The
        `Local Volumes space usage:` table is parsed into a
        volume-name → base-1024-bytes map keyed on the `NAME` column (the
        `docker_volume_name` raw-fact key); `HumanSizeWithPrecision` units
        (`kB`/`MB`/`GB`/`TB`/`PB`, fractional allowed) converted to integer
        bytes. Pure static class, no executor/DB I/O — mirrors
        `DuSizeParser` (`parseAll()` map + thin `parse($raw, $name)` lookup).
  - [x] `StorageDiscoveryService` Step 2 branches by `Type`: `bind` → existing
        `du -sb` path (unchanged); `volume` → new Docker-API path; `tmpfs` →
        skip (unchanged). Done 2026-09-07: `discover()` runs `docker system
        df -v` ONCE per run (only when the run has a named-volume item) via the
        new private `volumeSizesFor()`, parses the name→bytes map with
        `DockerVolumeSizeParser::parseAll()`, and threads it into
        `populateSize($server, $item, $volumeSizes)`. `populateSize` branches by
        `mount_type`: VOLUME → lookup `docker_volume_name` in the map (absent →
        left unresolved, NEVER falls back to `du` on the root-locked path, and
        never reads `StorageItem.name`); BIND/null → byte-for-byte the existing
        `du -sb` path; TMPFS + the `is_tmpfs`/`host_path` guard → skip. A
        `TimeoutException` on the df-v execute fails soft (volume sizes
        unresolved for that run, bind/tmpfs sizing unaffected) — same
        established pattern as the per-item `du`. `docker_volume_name === null`
        on a VOLUME row is guarded defensively (leave unresolved, never throw).
        Per-run-not-per-item is a deliberate resource decision; recorded in
        `.ai/rules/storage-discovery.md`. Command order in
        `cannedDiscoveryExecutor`: `[ps, inspect, df -v, ...du(bind only), ...find/count pairs, ...backup-policy cats]`.
  - [x] Unit tests: fixture `docker system df -v` output, assert correct
        byte parsing per volume name. Fixture a mixed docker inspect (some
        bind, some volume, some tmpfs mounts) and assert each StorageItem
        gets sized via the correct strategy. Done 2026-09-07: the byte-parsing
        clause was already satisfied by the landed `DockerVolumeSizeParserTest`
        (human `SIZE` → base-1024 bytes per volume name) — no new parser test
        needed. The mixed-fixture strategy assertions live in the updated
        `tests/Feature/StorageDiscoveryServiceTest.php` end-to-end test, whose
        fixed fixture already mixes volume (`/config`=jellyfin_config, `/cache`,
        `pgdata`), bind (`/media`, `/dev/shm` bind-of-host-tmpfs), and tmpfs
        (`/scratch`, `/tmp`) mounts: volume rows assert a real `size_bytes`
        sourced from a `docker system df -v`-shaped fixture, the bind row keeps
        its du-sourced size, and tmpfs rows stay null. Two focused cases added
        the strata the mixed fixture can't reach: a null-`mount_type` legacy
        mount (unmappable Docker `Type` → `du`, and df-v never issued) and a
        `docker system df -v` `TimeoutException` (whole-run fail-soft: volume
        rows unresolved, bind rows still sized).
  - [x] Feature test: re-run discovery against a server with both mount
        types, assert bind mounts keep their existing sizing behavior
        unchanged (no regression) and volume mounts now get a real
        `size_bytes` instead of `null`. Done 2026-09-07: this is satisfied by
        the updated end-to-end test (mixed fixture: `jellyfin_config`/`jellyfin_cache`/
        `pgdata` volume rows get 12582912/4096/536870912 from the df-v fixture,
        `/media` bind row keeps 10737418240 from `du`, `/dev/shm`+`/scratch`
        stay null) plus the re-run test, which now drives the volume row's size
        change through the df-v fixture (12 MB → 13 MB) instead of the du map.
        The `cannedDiscoveryExecutor` helper was extended with a `$dfOutput`
        parameter, `docker system df -v` added to `$expectedCommands` at its
        true issuance position, and the `$sizes` map demoted to bind rows only.
- [x] **Surface why a StorageItem size is unresolved (record + render the reason)
      — done 2026-09-07.** Two real-world bare-`—` causes were diagnosed on the
      homelab: (A) path-style "volumes" (e.g. immich_db, immich_redis) composed as
      `/var/lib/docker/volumes/<name>:/container/dest` bind mounts — Docker
      inspects these as `Type: bind` + `Name: ''`, so `docker_volume_name` is null
      and they take the `du -sb <host_path>` branch; the dir is root-owned, `du`
      emits nothing parseable on stdout, `DuSizeParser::parse()` returns null, and
      they're also absent from `docker system df -v` — there is NO non-root data
      source, so leave unsized but say why; (B) large bind unions (e.g. immich
      `/data` = `/mnt/photos`, jellyfin `/data/photos`) whose `du -sb` single total
      line only appears after a FULL traversal exceeding the 30s SSH read deadline →
      `TimeoutException` → fail-soft → `—` (the intended fail-soft path, now
      distinguishable). Accepted design: record + surface the reason while sizes stay
      honestly unresolvable non-root. Result: nullable
      `StorageItem.size_unresolved_reason` (plain string column + `SizeUnresolvedReason`
      enum cast, migration `2026_09_07_000003`) set only on unresolved branches
      (`upsertMount` nulls it per run), `volumeSizesFor()` returns `?array` (null =
      df-v timed out), and the server-detail StorageItem size cell renders a muted
      `—` PLUS a humanized reason badge when unresolved. Reasons: DOCKER_INTERNAL_PATH,
      DU_NO_DATA, DU_TIMED_OUT, DF_TIMED_OUT, VOLUME_MISSING_FROM_DF, VOLUME_NAME_NULL,
      TMPFS. See `.ai/rules/storage-discovery.md`.

### 1.5 — Phase 1 quality gate

- [x] Run `./vendor/bin/pint --dirty --format agent` — **pass 2026-09-04** (0 fixes needed)
- [x] Run `./vendor/bin/phpstan analyse` — must pass with no baseline growth — **pass
      2026-09-04** (0 errors)
- [x] Run `./vendor/bin/pest` — all new and existing tests green — **pass 2026-09-04**
      (139 passed, 364 assertions)
- [x] Verify no code outside `SshServerExecutor` calls SSH directly (grep check) — **clean
      2026-09-04** — `rg -n -i 'ssh2_|phpseclib|fsockopen|pfsockopen|stream_socket_client|socket_create|socket_connect|proc_open|shell_exec|passthru|\bexec\s*\(' app/`
      (excluding `SshConnection.php` / `SshServerExecutor.php`) and a broader
      `ssh|SSH2|socket_|curl|Symfony\Component\Process` sweep return nothing executable;
      the only remaining `ssh` references in `app/` are config data on `Server`
      (`ssh_port`/`ssh_user`/`ssh_key`), DI wiring in `AppServiceProvider`, and docblocks
- [x] Verify no `ServerExecutor` stubs in production code paths (only in tests) — **clean
      2026-09-04** — `rg -n 'ServerExecutor|Mockery|shouldReceive|::fake|stub|implements' app/`
      shows only the `ServerExecutor` contract, the single `SshServerExecutor`
      implementation, DI bindings, and the interface-injecting consumers
      (`ConnectionProbe`, `StorageDiscoveryService`); no `Mockery`/`shouldReceive`/`Fake`
      anywhere in `app/`. Stubs/mocks appear only in `tests/` (ConnectionProbeTest,
      StorageDiscoveryServiceTest, SshConnectionTest, SshServerExecutorTest)

**Phase 1 complete (2026-09-04).** All of 1.1–1.5 checked off. Phase 2 (classification
engine) is unblocked.

### 1.6 — UI foundation (do this before any feature UI)
**Read `docs/ui-foundations.md` first** — it establishes the component library,
color/enum badge conventions, and layout patterns every later UI phase must follow.

- [x] Confirm `livewire/flux` is already installed (check `composer.json` — it ships
      by default in the `laravel/livewire-starter-kit` this project was scaffolded
      from). Don't add a redundant install; if it's genuinely missing, that's worth
      flagging before proceeding, not silently fixing. — **confirmed 2026-09-06** —
      `livewire/flux` `^2.13.1` present in `composer.json` (installed 2.17.1); Flux's
      `flux.css` import + `@custom-variant dark` wiring confirmed in
      `resources/css/app.css`
- [x] Laravel Policies for every user-owned model: `Server` (owner via `user_id`),
      and anything reachable from a Server (`HostFact`, `Application`, `StorageItem`,
      `Classification`, `BackupPlan`, `BackupPlanItem`, `Backup`, `Restore`,
      `VerificationRun`, `RecoveryScore`, `DiskLayoutAdvisory`) scoped transitively
      through their owning `Server`. `UserClassificationCorrection` scoped directly
      by its own `user_id`. — **done 2026-09-06** (`app/Policies/*`)
- [x] Register policies, apply `Gate::authorize()` or `$this->authorize()` in every
      Livewire component from this point forward — establish this as the pattern
      before the first feature screen gets built, not retrofitted after. — **done
      2026-09-06** — registered explicitly in
      `AppServiceProvider::registerPolicies()` via `Gate::policy()` (documented
      manual-registration path for Laravel 13; auto-discovery would also work but
      explicit registration makes the transitive chains reviewable). Enforcement
      proven end to end by `tests/Feature/Authorization/*` using an in-test HTTP
      probe (`TestCase::registerAuthorizationProbe()`) that asserts real 403s, not
      silent empty results. The pattern itself (`$this->authorize()`/`Gate::authorize()`
      in every component) is documented in `docs/ui-foundations.md` §Authorization for
      all future UI sessions.
- [x] Base authenticated layout / navigation shell (Livewire 4 single-file
      components, per `AGENTS.md`'s convention note) — a persistent nav with
      Servers / (future) Backups / (future) Settings sections. Reuse the starter
      kit's existing dashboard/auth scaffolding rather than replacing it. — **done
      2026-09-06** — extended the starter kit's `layouts/app/sidebar.blade.php`
      (the `layouts::app` shell) with a "Manage" group: **Servers** (live →
      `servers.index`), **Backups** (disabled placeholder until its phase builds the
      destination), **Settings** (→ existing `profile.edit`). Nothing in
      Fortify's views/routes was touched.
- [x] Empty-state design for "no servers yet" — this is what every new user sees
      first, worth getting right before building the server list itself. — **done
      2026-09-06** — `resources/views/pages/servers/index.blade.php` (`⚡index.blade.php`
      — the `⚡` is Livewire 4's single-file-component filename marker) (Livewire 4
      page component) renders the empty state composed of Flux primitives (no
      dedicated Flux empty-state component exists). This is deliberately a
      placeholder destination that **Phase 1.7 fleshes out into the real server
      list** — kept separate from the list itself so the empty-state pattern is
      reviewable in isolation. Covered by `tests/Feature/ServersIndexPageTest.php`.
- [x] Confirm Tailwind conventions (utility-first, no component library beyond
      what the starter kit ships) and document any design tokens/spacing scale
      choices in a short note so later UI phases stay visually consistent —
      check `/mnt/skills/public/frontend-design/SKILL.md`-equivalent guidance if
      the project has adopted any internal design conventions; if not, this is
      the session to establish them minimally (don't over-invest — a working
      internal design note beats a full design system this early). — **done
      2026-09-06** — no additional design system introduced: `docs/ui-foundations.md`
      remains the sole convention source, extended with an **§Authorization &
      ownership** section (ownership chains, the gate-every-component pattern, nav
      shell state) and an empty-state composition note. No custom design
      tokens/spacing scale were needed beyond Flux's defaults, matching
      `ui-foundations.md`'s "working convention beats a full design system" stance.

### 1.7 — UI additions (Host connection & discovery)
Read `docs/ui-foundations.md` first if this is a fresh session — reuse its component
conventions (Flux, badge colors, list/detail layout patterns) rather than improvising.

- [x] "Add Server" form (name, hostname, SSH port, SSH user, SSH key) — per
      `roadmap.md` Phase 2's mockup. On submit: save, then trigger `ConnectionProbe`
      synchronously or via a dispatched job with a loading state — decide which;
      a first-time add probably wants synchronous feedback ("connecting...",
      then success/failure), not a silent background job the user has to refresh
      to see. **done** (`resources/views/pages/servers/*.blade.php`,
      `app/Http/Requests/StoreServerRequest.php`) — **resolved 2026-09-11 to a
      queued job + loading state** (ui-foundations.md "Server pages"): `save()`
      runs the pre-save connectivity check (`true`), saves the server as
      `ServerConnectionStatus::CONNECTING`, and dispatches `ServerDiscoveryJob`
      (probe + discovery are 8+ SSH round trips — not for the request cycle). The
      show page polls (`wire:poll.2s`) a scanning panel until the worker flips
      CONNECTED/FAILED; FAILED renders the `last_scan_error` + a retry button.
      Both services disconnect their own session at batch end, and the job
      disconnects in `finally` (workers don't fire `terminating`). See
      `.ai/rules/ui.md` for the toast/table conventions.
- [x] Connectivity validation before save — this was flagged as a real gap back
      in Phase 1.1's review (no probe-only connectivity check existed on
      `ServerExecutor`/`SshServerExecutor` at that time). Confirm whether that gap
      was ever closed; if not, this UI session needs a lightweight "test
      connection" action (even just `execute($server, 'true')`) before allowing
      save, so a user doesn't save a server with a typo'd hostname and only find
      out on the next scheduled probe. **done** (`app/Services/HostConnectionTester.php`
      + `app/Services/ConnectionCheckResult.php`) — the gap was still open; it is
      closed *without widening the frozen `ServerExecutor` contract* by running
      `execute($server, 'true')`. The three SSH lifecycle exceptions map to three
      distinct user-facing messages (host unreachable / auth failed / timed out),
      covering the typo'd-hostname-vs-typo'd-key ambiguity. Edit re-runs the check
      only when hostname/port/user/key change, so a rename alone never requires
      the host to be reachable.
- [x] Server list view — name, hostname, last-probed-at, `is_proxmox_guest`/
      `proxmox_guest_type` badge, connection status. **done**
      (`resources/views/pages/servers/index.blade.php`) — Flux table with
      name/hostname/environment badge (`Proxmox VM`/`Proxmox LXC`/`Bare metal`)/
      `Last probed` (`diffForHumans`, or an amber `Not probed` badge when empty)/
      actions. Empty state preserved.
- [x] Server detail view — `HostFact` display (OS, kernel, Docker version, disk
      layout summary), discovered `StorageItem` list with size/path/mount info.
      This is read-only in this phase — classification comes in Phase 2's UI.
      **done** (`resources/views/pages/servers/show.blade.php`) — HostFact cards,
      disk-layout `df -h` summary table, and the raw `StorageItem` discovery facts
      (path/kind/size/mount). No classification surface.
- [x] Shared byte-formatting helper applied to the server detail StorageItem
      list (and anywhere else `size_bytes` renders) — use the shared helper from
      `docs/ui-foundations.md` (auto-scaling units, null-vs-zero distinguished);
      don't inline a fixed-GB format here. This was caught as a real gap during
      a manual homelab check: tiny volumes showing `0.00 GB`, visually
      indistinguishable from unmeasured `—` rows. — **done 2026-09-07** —
      `App\Support\ByteSize` value object (`ByteSize::from($bytes)->toHuman()`).
      Binary units (base-1024): B → KB → MB → GB → TB → PB. Promotes while
      value ≥ 1024. Precision: 1 decimal for KB, 2 for MB/GB/TB/PB (trailing
      zeros stripped). `toHuman()` returns null for null input (caller decides
      rendering); zero → `'0 B'` (never collapsed). Blade uses the convenience
      `toNullableHuman()` (= `'—'` for null). Negative inputs clamped to 0.
      Applied to `⚡show.blade.php` StorageItem table only (sole current consumer).
      Tests: `Unit\ByteSizeTest` (28 cases) + `Feature\ServersShowTest`
      auto-scale regression.
- [x] Manual "re-scan" action — re-runs `ConnectionProbe` + `StorageDiscoveryService`
      on demand, per `architecture.md`'s "re-checked only on manual re-scan" framing
      for cached host facts. **done** (show page `reScan` action) — authorizes
      `update`, flips the server back to `CONNECTING` (clearing `last_scan_error`),
      dispatches `ServerDiscoveryJob` (async — same loading/polling state as Add
      Server), and refuses to double-scan while a connection status is active*.
      The queued job upserts the existing HostFact (never duplicates) and
      re-discovers (stales vanished items); a FAILED scan renders
      `last_scan_error` + retry. *unless the active status is stale — older than
      `ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS` without a status touch, i.e.
      the worker died; reScan reclaims it.
- [x] Server delete/edit — confirm cascade behavior matches the `cascadeOnDelete()`
      decision from the Phase 0 patch session (deleting a Server should cascade
      through everything owned by it) and that the UI warns clearly before this
      irreversible action. **done** — delete goes through a Flux confirmation modal
      (`confirm-server-delete`) naming "a server and everything attached to it";
      `deleteServer` cascades via the DB-level `cascadeOnDelete()` FKs, asserted
      in `tests/Feature/ServersShowTest.php`. Edit reuses the create form and
      validates via `app/Http/Requests/UpdateServerRequest.php`.

### 1.8 — Per-user SSH key management ✅

The current Add Server form requires users to paste a raw PEM private key into a
textarea — a security risk (private keys in a database, even encrypted, are a
high-value target), poor UX (most users don't understand SSH key semantics), and
key sprawl (different key per server means rotation is per-server with no
centralized control). Replace with per-user keypairs: the app generates and stores
encrypted keypairs; users select which key to use when adding a server; the public
key is displayed with instructions to deploy to target servers.

**Why this goes here (1.8, not later):** SSH key storage is infrastructure, not a
feature. Every subsequent phase (backup, restore, verification) depends on
`ServerExecutor::execute()` → `SshConnection::authPublicKey()` → reading the key.
Building this before Phase 2 (classification engine UI) means the classification
screens don't need retrofitting, and Phase 12 (security hardening) doesn't need to
encrypt a column that was never plaintext in the new model.

**Dev-mode deviation (completed):** Legacy `servers.ssh_key` column is dropped
entirely. No data migration path. No legacy fallback anywhere in the codebase.

**Algorithm choice:** Ed25519 via `phpseclib4\Crypt\EC::createKey('Ed25519')`.
Verified at `/usr/bin/php` (PHP 8.5.10) — libsodium (`true`) and
`OPENSSL_KEYTYPE_ED25519` (`true`) both available. Ed25519 is preferred over RSA
for new generation because it produces smaller keys (64 bytes vs 2048+) and is the
standard choice for user-managed SSH keypairs. `phpseclib4\Crypt\RSA` also exists
in the vendor tree but was not chosen.

**Fingerprint formula (verified byte-identical to `ssh-keygen -lf`):**
`'SHA256:'.base64_encode(hash('sha256', base64_decode($publicKeyParts[1], true), true))`
where `$publicKeyParts` is the whitespace-split public key line.

**Identity cache key (in SshServerExecutor):**
`$id.':'.md5($server->ssh_user.'|'.($server->ssh_key_id ?? 'none'))`
where `$id = $server->getKey() ?? hostname.':'.ssh_port`. Changing `ssh_key_id`
forces reconnect. No legacy fallback — `privateKey()` throws
`AuthenticationException` when `ssh_key_id` is null or `sshKey` relation is null.

**Owner-scoped validation:** Ownership + `is_active` check lives in
`serverRules()` via `Rule::exists('user_ssh_keys', 'id')->where(...)` scoped to
`Auth::id()` + `is_active = true`. This runs in the Livewire validate() path
(`$this->validate((new StoreServerRequest())->rules(), ...)`). The `after()` hook
on the FormRequest was removed because Livewire components never invoke it.

**Revoke semantics:** Revoking a key that any server currently references is
**always refused** — the modal lists the dependent server names and hides the
confirm button. Rationale: (1) a race between edit-save and revoke could silently
break scheduled probes; (2) the correct rotation flow is add → reassign → revoke
old; (3) no "force revoke + clear ssh_key_id" path exists, which would leave the
server in an ambiguous "no credential" state with no recovery path. Soft-revoke
sets `is_active = false` only when the key has zero dependent servers.

**Registration auto-generate:** `CreateNewUser::create()` generates a keypair
labeled "default" via constructor-injected `SshKeyGenerator` singleton.

- [x] **Migration + model:** Create `user_ssh_keys` table:
      `id`, `user_id` (FK, cascadeOnDelete), `label` (string, e.g. "laptop",
      "workstation"), `public_key` (text), `private_key` (text, encrypted cast),
      `key_fingerprint` (string, SHA256 fingerprint for display), `is_active`
      (boolean, default true), `timestamps`. Add `ssh_key_id` (nullable FK →
      `user_ssh_keys.id`, nullOnDelete) to `servers` table. Drop `servers.ssh_key`
      column outright (dev-mode deviation). The `UserSshKey` model uses Laravel's
      `encrypted` cast on `private_key`, `#[Hidden(['private_key'])]`.
      `User::sshKeys()` hasMany. `Server::sshKey()` belongsTo.
      `UserSshKey::servers()` hasMany Server. ✅

- [x] **Key generation service:** `App\Services\SshKeyGenerator` — uses
      `phpseclib4\Crypt\EC::createKey('Ed25519')` to generate a keypair.
      Returns `['private_key' => string, 'public_key' => string,
      'key_fingerprint' => string]`. Fingerprint computed from the public key via
      `SHA256` hash (standard `ssh-keygen -lf` format). Verified against
      `ssh-keygen -lf` — results match byte-for-byte.
      Bound as container singleton in `AppServiceProvider`.
      Unit test: generate a key, verify PEM format, verify fingerprint is
      deterministic for same key, verify public key starts with `ssh-ed25519`,
      verify reload via `phpseclib4\Crypt\PublicKeyLoader` produces matching
      public key. ✅

- [x] **Key management UI:** Settings / SSH Keys page (`settings/ssh-keys` route)
      with: list of user's keys (label, fingerprint, active/revoked badge,
      created_at), "Generate New Key" form (label input → public key display with
      copy-to-clipboard + `authorized_keys` deploy instructions), "Revoke Key"
      Flux confirmation modal (blocked when servers reference the key — modal
      lists server names and hides confirm; soft-revoke when unused), "View Public
      Key" modal (for keys where user forgot to copy it). No upload option — app
      generates keys, users deploy public key.
      Sidebar nav item under "Manage". Settings navlist includes SSH Keys link.
      Policy: `UserSshKeyPolicy` with owner-scoped `view`/`update`/`delete`,
      `create` returns true for all authenticated users. Non-owner 403 via
      `$this->authorize()`. ✅

- [x] **Auto-generate on registration:** `CreateNewUser::create()` calls
      `generateDefaultKey()` after `User::create()`, producing a keypair labeled
      "default" via constructor-injected `SshKeyGenerator` singleton.
      `app(CreateNewUser::class)` resolved by container — Fortify's
      `RegisteredUserController` uses method injection. ✅

- [x] **Add Server form update:** Replaced `ssh_key` textarea with a
      `<flux:select wire:model="ssh_key_id">` showing the user's active keys
      (label + fingerprint). Auto-selects if only one key exists. Helper text:
      "Your public key will be used to authenticate…". `StoreServerRequest`
      rules: `ssh_key_id` (required, integer,
      `Rule::exists(...)->where(user_id + is_active)`). `UpdateServerRequest`
      mirrors the same rules. `messages()` returns the friendly "The selected SSH
      key is invalid or inactive." error. ✅

- [x] **Edit Server form update:** Replaced textarea with same dropdown.
      `mount()` sets `ssh_key_id` from current server FK. `credentialsChanged`
      now keys off `ssh_key_id` (identity comparison via `(int)` cast), so
      switching to a different key triggers the connectivity re-check.
      `assertRedirect` still works because `update()` saves and redirects.
      ✅

- [x] **SshServerExecutor update:** `execute()` calls `$this->privateKey($server)`
      instead of reading `$server->ssh_key`. `privateKey()` throws
      `AuthenticationException` ("No SSH key configured for server {hostname}")
      when `ssh_key_id` is null or `sshKey` relation is null. No fallback.
      `identity()` uses `ssh_user|ssh_key_id`. `SshConnection::authPublicKey`
      unchanged — already accepts content string; executor passes
      `$server->sshKey->private_key` (encrypted-cast auto-decrypts on access).
      ✅

- [x] **Tests:** Unit test for `SshKeyGenerator` (key format, fingerprint,
      determinism, phpseclib reload, commented key fingerprinting).
      `UserSshKey` model test (encrypted at rest, hidden attribute, is_active
      cast, owner relation, servers relation).
      Feature test for key management CRUD (generate, list, view public, revoke
      blocked when in use, revoke success when unused, revoked badge, non-owner
      404, policy assertions).
      Feature tests for Add Server (happy path, missing key, invalid key, other
      user's key, inactive key — all enforced via `serverRules()` in Livewire
      validate path). Edit server tests updated (key rotation triggers probe,
      non-owner rejected). Registration default key test.
      `SshServerExecutorTest` updated for `sshKey` relation-based fixtures
      (helper `boundUserSshKey`, `serverBoundToKey`, no legacy ssh_key; new
      "no key configured" test verifying `AuthenticationException`).
      `HostConnectionTesterTest` fixture cleaned. ✅

- [x] **Rules + docs updates:** `.ai/rules/services.md` — updated to note
      `SshKeyGenerator` singleton, Ed25519 via `phpseclib4\Crypt\EC`, cache key
      formula `id:md5(ssh_user|ssh_key_id)`, no legacy fallback, owner+active
      rule in `serverRules()`. `.ai/rules/servers.md` — `ssh_key_id` (required
      integer FK), owner+active validation, Edit Server does NOT re-probe when
      `credentialsChanged` is false (same logic as rename-only).
      `docs/build-order.md` §1.8 rewritten as complete. ✅

**Phase 1.8 complete when:** ✅ ALL satisfied:
- A user can generate a keypair from the UI, see the public key, and copy it
- Add Server form shows a dropdown of user's keys, no textarea
- Legacy `servers.ssh_key` column is dropped (dev-mode deviation — no fallback)
- Revoking a key that servers use is blocked with a clear message listing servers
- Non-owner and inactive key are rejected by `serverRules()` in the Livewire path
- Registration auto-generates a default keypair
- Key rotation (switching `ssh_key_id`) re-runs the connectivity check
- All tests pass (291), phpstan clean (0 errors)
- `SshConnection::authPublicKey` unchanged — already accepts content string

