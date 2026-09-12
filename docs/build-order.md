# Build order

Checklist for opencode/agent sessions. One phase (or sub-item) per session — don't let a
session run past its scope. Check items off as they land; update this file in the same
PR/commit as the work, same as any other doc in `docs/`.

Start every session with: *"Read AGENTS.md, then docs/README.md, then whichever docs it
points you to for this task."* Then name the specific item below. Implementation runs
through the master/worker pipeline (AGENTS.md "Working process", `~/opencode/README.md`):
decompose with the `taskwarrior-atomic` skill if the item exceeds one session → launch a
worker (`~/opencode/bin/launch-worker.sh`; the supervised `run-worker.sh` reports one Telegram
message per terminal state) → review the
report, run the gates, and tick the item here **in the same commit as the work**.

---

## -1 — Repo analysis (do this first, every fresh build, read-only)

**Completed 2026-09-01.** Findings: zero domain code exists (stock Laravel Livewire
starter kit), Livewire 4 installed vs. docs saying v3 (resolved — keeping v4, docs
updated), PHP composer constraint (`^8.3`) and `composer.json` name/description stale,
sqlite vs. spec'd Postgres undecided. Full report is in the conversation history; action
items are folded into Phase 0 below. Re-run this phase (or at least its enum/grep checks)
after Phase 0 scaffolding lands, and again any time a long gap passes between sessions or
the skeleton changes significantly outside of following this checklist.

Before any implementation session. Output is a written report, not code changes — if the
agent starts fixing things mid-analysis, stop it and make fixing a separate session so the
report stays a clean, reviewable snapshot of *actual* state vs. spec.

Prompt shape: *"Read `AGENTS.md`, `docs/README.md`, and all five docs. Then read the
existing skeleton (models, enums, service class signatures, config) and produce a report:
what exists, what matches spec, what's missing, what contradicts spec, and what looks
implemented but untested. Do not modify any files."*

- [x] Enum audit — do `DataNature`, `Tier`, `Policy`, `DiskLayoutAdvisory::status` etc.
      match the doc-defined value sets exactly (names and casing)?
- [x] Migration audit — do existing migrations already have the four gap-fix fields
      (`UserClassificationCorrection` table, `DiskLayoutAdvisory` status columns,
      `BackupPlanItem` unique constraint, `BackupPlan.previous_plan_id`), partially, or
      not at all?
- [x] `ServerExecutor` contract — does the interface signature in the skeleton match
      `architecture.md` exactly? Any code that bypasses it and shells out directly?
- [x] `BackupPolicyResolver` — does the "implemented match logic" mentioned in project
      state actually cover the full `(data_nature, tier)` table in `backup-model.md` §1,
      or a subset?
- [x] Stray `UNKNOWN`-as-`data_nature` usage — grep for it explicitly, list every hit with
      file/line, don't just report a yes/no
- [x] Anything in the skeleton that isn't in the frozen domain model at all (naming drift,
      extra fields, models not in the 12-model list) — flag, don't silently keep or remove
- [x] Dependencies/config — does `composer.json` match the stated stack (PHP 8.4, Laravel
      12, Livewire 3, Pest, Larastan, Pint)? Flag any version drift before it becomes a
      compatibility surprise mid-build

Treat every finding as a flag, not an auto-fix. Turn confirmed gaps into their own checked
items under Phase 0 below (or a new phase, if analysis turns up something not covered by
the existing four gap fixes) — don't let this session quietly patch things itself.

---

## 0 — Domain skeleton scaffold

**Phase -1 analysis (2026-09-01) found no domain code exists at all** — this repo is the
stock Laravel Livewire starter kit. The four "gap fixes" aren't verification tasks; they're
part of the very first domain code written, so build them in from the start rather than as
follow-up migrations. Don't skip to Phase 1 — host connection has nothing to attach to yet.

### 0.1 — Resolve version drift first (blocks everything below)

- [x] Livewire: keep v4 (installed 4.4.2) — **decided 2026-09-01**, `AGENTS.md` and
      `architecture.md` updated accordingly. New components use Livewire 4's single-file
      form by default.
- [x] `composer.json` — widen `php` constraint from `^8.3` to match the actual stack
      (`^8.5`) — **done 2026-09-01**
- [x] `composer.json` — fix `name`/`description`, still say `laravel/livewire-starter-kit`
      instead of the actual project name — **done 2026-09-01**
- [x] Decide sqlite (current default) vs. PostgreSQL (spec'd stack) for local dev — set
      `.env`/`config/database.php` accordingly before migrations are written against
      Postgres-specific features, if any are planned — **done 2026-09-01** (kept sqlite
      as dev default; TODO comment added in `config/database.php` noting Postgres is the
      target prod stack)

### 0.2 — Enums

- [x] `DataNature`: `PERSISTENT` / `REGENERATABLE` / `DERIVED` / `UNRESOLVED` — **done
      2026-09-01**
- [x] `Tier`: `EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN` — **done 2026-09-01**
- [x] `Policy`: `REQUIRED` / `EXCLUDE` / `REVIEW` / `ASK` — **done 2026-09-01**
- [x] `DiskLayoutAdvisory::status`: `DETECTED` / `SCRIPT_GENERATED` / `USER_CONFIRMED_RUN`
      / `RESTORE_VERIFIED` / `STALE` — **done 2026-09-01** (as `DiskLayoutAdvisoryStatus`)
- [x] `ProxmoxGuestType`: `vm` / `lxc` — **done 2026-09-01**
- [x] Reconcile `config/classification_rules.php` — currently stores `data_nature`/`tier`
      as lowercase strings (`'derived'`, `'confident'`, `'persistent'`) with no enum
      behind them; wire it to reference the new enums once they exist, per
      `classification-model.md` §6 — **done 2026-09-01**

### 0.3 — Migrations & models (12–15 models per `architecture.md`'s frozen list)

- [x] `Server`, `HostFact`, `Application`, `StorageItem` (CORE, minus `User` which
      already exists from the starter kit)
- [x] `ClassificationRule`, `Classification` (INTELLIGENCE)
- [x] `BackupPlan` (with `previous_plan_id`), `BackupPlanItem` (with unique constraint on
      `(plan_id, storage_item_id)`), `BackupDestination`, `Backup` (BACKUP)
- [x] `Restore`, `VerificationRun`, `RecoveryScore` (RECOVERY)
- [x] `DiskLayoutAdvisory` (with `status`, `confirmed_run_at`,
      `last_restore_safety_result_id`) (OPTIMIZATION)
- [x] `UserClassificationCorrection` (per `classification-model.md` §3.1 — not an
      extension of `ClassificationRule`)
- [x] Factories + seeders for every model above, so classification/backup scenarios are
      testable without a live SSH connection (per `AGENTS.md`)

  Design judgment calls recorded while building (all flagged, none silent):
  - `source_classification_resolution_id` on `UserClassificationCorrection` FKs
    `classifications.id` — the model list has no separate "resolution" model, so the
    `Classification` row is the resolution (`classification-model.md` §3.1/§5).
  - Proxmox guest facts (`is_proxmox_guest`, `proxmox_guest_type`) live on `host_facts`,
    not `servers` (matches the "same fact table as OS/kernel" framing).
  - `Server` has no `user_id`: no doc scopes servers per user; the only User link added is
    `userClassificationCorrections()`.
  - `verification_runs.kind` is a plain string (`integrity` / `restore_test` /
    `restore_safety`); per-run `RTO` stays a column, RPO derivation is out of scope.
  - `StorageItem` ↔ `Application` linkage deferred (no pivot in the frozen list; connected
    via `mounted_by` string for now).
  - Toolchain fix: `phpstan.neon` sets `resultCacheSkipIfOlderThanDays: 0` — PHPStan 2.2's
    `ResultCacheManager::restore()` resolves exported-node PHPDocs before Larastan's
    bootstrap defines `LARAVEL_VERSION`, crashing cold-cache runs. Unfixable upstream
    through phpstan 2.2.12 / larastan 3.10.0 (latest); the flag short-circuits the cache.

  **Patched 2026-09-02** (four review items, after the 0.3 build):
  - `UserClassificationCorrection` gained a denormalized `original_tier` (Tier enum cast),
    so the engine-assigned tier survives later classification runs overwriting the
    prompt; `source_classification_resolution_id` kept as a pointer to the prompting
    Classification (`classification-model.md` §5).
  - `Server` gained a required `user_id` FK (cascadeOnDelete) + `belongsTo(User)`;
    `User::servers()` added — multi-tenancy scoping was the missing link, not a
    deliberate spec choice (no auth in scope then).
  - `verification_runs.kind` is now an app-level `VerificationRunKind` enum
    (`INTEGRITY` / `RESTORE_TEST` / `RESTORE_SAFETY`, `verification-model.md` §1/§3);
    column stays a plain string, cast in the model — no native DB enum.
  - `StorageItem.mounted_by` (string) replaced with nullable `application_id` FK +
    `belongsTo(Application)`; `Application::storageItems()` added. One StorageItem is
    mounted by one Application at a time, so an FK beats the string; a pivot was
    considered and rejected (no multi-mount case in the frozen model).

### 0.4 — Execution & policy scaffolds

- [x] `ServerExecutor` interface + `CommandResult` value object, per `architecture.md` —
      **done 2026-09-02** (`app/Contracts/ServerExecutor.php`,
      `app/Contracts/CommandResult.php`)
- [x] `SshServerExecutor` stub (throws "not implemented" — Phase 1 fills this in; the
      contract exists and is the only path host code can take) — **done 2026-09-02**
      (`app/Services/SshServerExecutor.php`)
- [x] `BackupPolicyResolver` covering the full `(data_nature, tier)` → policy table in
      `backup-model.md` §1 — 16 explicit match arms, unit-tested row-by-row — **done
      2026-09-02** (`app/Services/BackupPolicyResolver.php`,
      `tests/Unit/BackupPolicyResolverTest.php`, `tests/Unit/CommandResultTest.php`)

Once 0.1–0.4 are done, re-run a short version of the Phase -1 analysis (just the
"grep for stray `UNKNOWN`-as-`data_nature`" and "enum audit" checks) before starting
Phase 1, since this is the first time those enums will actually exist in code.

**Phase 0 complete (2026-09-02).** All four sub-phases checked off. Enum audit and stray
`UNKNOWN`-as-`data_nature` check passed — every enum value in code exactly matches the
docs, and no `UNKNOWN` references are misused as a `data_nature`. Phase 1 (host connection
& discovery) is unblocked.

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

## 2 — Classification engine (the core IP)

- [x] Tier/data_nature matrix as unit tests *first* — table-by-table from
      `classification-model.md` §1–§2, before matcher implementation — **done
      2026-09-05** (`tests/Unit/Classification/ClassificationEngineTest.php` — 15 cases,
      all failing against the `ClassificationEngine` stub, exactly as intended;
      `app/Services/ClassificationEngine.php` exists as an empty resolver stub whose
      `resolve()` throws "not implemented"). Covers §3.1's five steps in isolation
      (docker label, `.backup-policy` file, UserClassificationCorrection, curated rule,
      heuristic pattern, UNKNOWN fallback), the priority order itself (EXPLICIT label >
      LIKELY heuristic, EXPLICIT correction > CONFIDENT rule, CONFIDENT rule > LIKELY
      heuristic, EXPLICIT `.backup-policy` > CONFIDENT rule), the confidence-is-display-
      only constraint (as a documented test-writing constraint, see §3 note in the test
      file — no implementation to assert against yet), and the UNRESOLVED×EXPLICIT
      impossible-state guard asserted at assignment time (already enforced at policy
      time by `BackupPolicyResolver` since Phase 0.4). **Follow-up 2026-09-05 — both
      design gaps the matcher session needed resolved before implementation**: (1) the
      `.backup-policy` signal now lives on a real `StorageItem.backup_policy_declaration`
      column (single nullable string, not the earlier provisional bool+value pair),
      gathered by a new StorageDiscoveryService step 4 → tests updated to the real
      column name; (2) the docker-label → data_nature mapping (`none`→DERIVED, `hourly`/
      `daily`/`weekly`→PERSISTENT) is now an explicit, reasoned table in
      `classification-model.md` §2.1, and the tests assert all four label values.
- [x] EXPLICIT matcher — docker label convention, `.backup-policy` file — **done
      2026-09-05** (`app/Services/Classification/ExplicitMetadataMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the
      ConnectionProbe/StorageDiscovery precedent). Implements resolution step 1 of
      §3.1 only. Two sub-signals, in order: (1a) the docker `backup` label on
      `Application.metadata.labels` — `none`→DERIVED, `hourly`/`daily`/`weekly`→
      PERSISTENT, per the confirmed table in `classification-model.md` §2.1; (1b)
      `StorageItem.backup_policy_declaration` — `persistent`→PERSISTENT, `cache`→
      DERIVED; unrecognized content stored but treated as no signal (falls through,
      never guessed). Both are read as host facts gathered during discovery, never
      re-derived over SSH. Each returning `Classification` sets `reason` to the
      non-functional-but-lossless signal audit trail (e.g. `EXPLICIT via docker
      label: hourly`), preserving the raw label/declaration value for the eventual
      `BackupPlanItem.reason` material (`build-order.md` §3). `ClassificationEngine`
      now delegates step 1 to this matcher; steps 2–5 throw "not yet implemented"
      so their tests fail loudly instead of vacuously passing. 10 of 18
      `ClassificationEngineTest` cases pass (all EXPLICIT-via-metadata cases,
      both EXPLICIT-over-lower priority-order cases, the UNRESOLVED×EXPLICIT
      guard, and a new unrecognized-declaration fall-through case); the 8 cases
      exercising steps 2–5 still error as intended.
- [x] EXPLICIT matcher — `UserClassificationCorrection` lookup (path_signature match)
      — **done 2026-09-05** (`app/Services/Classification/UserClassificationCorrectionLookupMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the
      ExplicitMetadataMatcher precedent). Implements resolution step 2 of §3.1
      only: computes the item's normalized `path_signature` (detected app slug via
      `ContainerMountParser::imageSlug()` + `mount_path`, bare `mount_path` when no
      app) and matches it against the *owning* user's corrections (scoped via
      `Server.user_id` from the Phase 0 patch-session fix) — never cross-user, never
      a shared/global lookup. A match returns EXPLICIT + the correction's
      `data_nature` + confidence 100 + reason `EXPLICIT via personal correction:
      <data_nature>, originally <original_tier>` (preserving the raw signal per the
      reason-string convention). No match returns null and falls through — step 3
      still errors (the throwing seam). Read-only: never merges into
      `config/classification_rules.php`. Normalizing by app_slug + relative path is
      what makes one correction apply across hosts. `ClassificationEngine` now
      delegates step 2 to this matcher and derives `$currentUserId` from the item's
      server (`getRelation('server')`, so a not-loaded server never lazy-loads);
      steps 3–5 still throw via `resolveRemainingSteps()`. New
      `tests/Unit/Classification/UserClassificationCorrectionLookupMatcherTest.php`
      (exact-match EXPLICIT + data_nature, no-match fall-through, cross-user
      exclusion, cross-host via normalized signature, bare-path signature, exact
      reason format). **ClassificationEngineTest:** 12 of 18 pass now (the two
      step-2 cases — isolated + over-CONFIDENT priority — moved from error to pass
      and now assert confidence + reason); the 6 cases exercising steps 3–5 still
      error as intended.
- [x] CONFIDENT matcher — curated rule table (`config/classification_rules.php`, ~25 apps)
      — **done 2026-09-05** (`app/Services/Classification/CuratedRuleMatcher.php`, one-concern
      per class in `App\Services\Classification`, following the step-2 precedent). Implements
      resolution step 3 of §3.1 only: reads the item's detected app slug
      (`Application.slug`, derived by `ContainerMountParser::imageSlug()` at discovery —
      the single source of app identification, not a second detection scheme) and matches
      its `mount_path` against that app's curated entries in `config/classification_rules.php`.
      A wildcard-free rule `match` fires on exact equality; a `*` match is a glob (any
      characters, incl. `/`) — e.g. Jellyfin `/cache*` → `/cache/transcodes`. A match returns
      `Classification` at CONFIDENT tier with `data_nature` taken **directly** from the matched
      rule entry (never inferred by the matcher), `confidence` from the rule's curated value
      (see the confidence-scoring scheme committed in `.ai/rules/classification.md`), and
      reason `CONFIDENT via curated rule: <slug>:<match>` (embeds the actual rule that fired).
      Malformed entries — missing/invalid `data_nature`, non-CONFIDENT tier, or an invalid
      confidence — are surfaced loudly as config errors, never silently defaulted. Never
      touches step 1 (docker label / `.backup-policy`) or step 2 (`UserClassificationCorrection`).
      Rules are **injected** into the matcher (bound in `AppServiceProvider` from the config
      file) so it stays a pure, DB-less testable lookup. `ClassificationEngine` now delegates
      step 3 in its proper §3.1 position (after step 2, before the steps-4/5 seam), and
      `resolveRemainingSteps()` narrows to steps 4–5. New
      `tests/Unit/Classification/CuratedRuleMatcherTest.php` (exact known path → CONFIDENT 95–99%,
      partial/pattern within a known tree → CONFIDENT 85–94% via Immich `/data/thumbs*`, no-app
      fall-through null, unknown-app fall-through null, known-app-but-unmapped-path fall-through
      null, Jellyfin `/cache/transcodes` → DERIVED + 98, exact reason format, malformed
      data_nature → loud config error). **ClassificationEngineTest:** 15 of 18 pass now — the
      three CONFIDENT cases (isolated known-app/known-path, isolated DB config path, and
      CONFIDENT-over-LIKELY priority) moved from error to pass; the 3 cases exercising steps 4–5
      (two LIKELY, one UNKNOWN) still error as intended. Confidence is display-only — it never
      influences tier selection (curated rule match alone promotes to CONFIDENT).
- [x] LIKELY matcher — generic heuristic patterns (`cache`, `tmp`, `tmpfs` mount, etc.)
      — **done 2026-09-05** (`app/Services/Classification/HeuristicPatternMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the step-3 precedent).
      Implements resolution step 4 of §3.1 only — the "no app identified" fallback tier with
      no app-identity awareness. Two independent signals: (a) a **strict full-path-SEGMENT**
      match against the seven §2.3 patterns (mount_path split on `/`; single-segment patterns
      fire only on exact segment equality, so `/app/mycache_data` does NOT match `cache`; the
      two-segment `.next/cache` fires as consecutive `.next`+`cache` segments), and (b)
      `StorageItem.is_tmpfs` — **tmpfs alone fires LIKELY**, per the §2.3 "strong independent
      signal" reading ("or ... the mount type itself is tmpfs"): a tmpfs mount is ephemeral by
      construction, so no name-pattern corroboration is required. Both signals map to DERIVED:
      tmpfs's one unambiguous assertion is non-durability, which rules out PERSISTENT and
      REGENERATABLE (UNRESOLVED would claim "no signal" when there is a strong one);
      DERIVED×LIKELY resolves to ASK at plan time (backup-model.md §1), so nothing is excluded
      silently. Confidence is three **authored constants** contract-tested in-band by the new
      unit test: pattern-only 60 / tmpfs-only 65 / both 75 (the 50–75% band) — never recomputed
      from path shape, never allowed to promote/demote tier. Both signals score higher than one.
      Reason strings follow the convention, embedding exactly which signal(s) fired
      (`LIKELY via heuristic pattern: cache` / `LIKELY via tmpfs mount type` / comma-joined
      patterns when several segments match / both, `;`-joined). The matcher reads only facts
      StorageItem already carries (mount_path, is_tmpfs) — never touches curated rules,
      corrections, or metadata (steps 1–3), never re-runs discovery (architecture.md's
      discovery/classification boundary). The §3 within-tier confidence corroboration (file
      count / modification frequency under a cache-like path) is deliberately NOT built here —
      nothing in this checklist item calls for it; StorageItem.file_count /
      recently_modified_file_count / cache_dir_hits are the raw facts a future adjustment pass
      reads. `ClassificationEngine` now delegates step 4 in its proper §3.1 position (after
      step 3, before the now step-5-only UNKNOWN seam); `resolveRemainingSteps()` narrows to
      step 5. New `tests/Unit/Classification/HeuristicPatternMatcherTest.php` (all 7 patterns
      → LIKELY DERIVED; tmpfs-alone fires; strict-segment non-matches fall through —
      `/app/mycache_data`, `/app/.next`, `.cache` vs `cache` distinctness; both-signals scores
      75 > 65 > 60; exact reason formats; total miss → null; confidence display-only).
      **ClassificationEngineTest:** 17 of 18 pass now — the two LIKELY cases (isolated
      cache-shaped path, isolated tmpfs mount) moved from error to pass; ONLY the true-UNKNOWN
      case (`/data/foo`: no pattern, not tmpfs) still errors at the step-5 seam, as intended.
      The `ClassificationEngineTest` count in the CONFIDENT item above is a session snapshot; 18
      of 18 becomes reachable only when the UNKNOWN fallback item below lands.
- [x] UNKNOWN fallback — always ask, log resolution (`classification-model.md` §5)
      — **done 2026-09-05** (`app/Services/Classification/UnknownFallbackMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the step-4
      precedent). The terminal, unconditional step of §3.1 (classification-model.md §2.4):
      because there is no step 6, this matcher is the only one that never returns null.
      `ClassificationEngine::resolve()` calls it only after steps 1–4 have each returned
      null, and it unconditionally constructs a `Classification` of tier `UNKNOWN` +
      data_nature `UNRESOLVED`. Confidence is a **fixed authored constant of 0**,
      documented as non-functional: §2.4's UNKNOWN confidence means "how close it came
      to tripping a heuristic", and a path that tripped none has no closeness to measure
      — 0 ("no signal → no confidence estimate") is the honest display value, never gates
      behavior (AGENTS.md rule 5: UNKNOWN always asks regardless). Reason is
      `UNKNOWN: no signal matched` — the "TIER via SOURCE: raw signal" shape drops the
      "via SOURCE" fragment because there is no source; nothing fired is the whole point.
      The matcher is read-only and writes nothing. **resolve() now has zero throwing
      seams** — `resolveRemainingSteps()` is deleted wholesale, replaced by a real step-5
      call; all five §3.1 steps are real, structural blocks. **This checklist item's
      "always ask, log resolution" wording is scoped to the log-only meaning only**: the
      UNKNOWN *classification* (this session) is what makes a path "always ask" at the
      plan step (backup-model.md §1 → ASK, and UNKNOWN blocks finalization per AGENTS.md
      rule 7), but writing the `UserClassificationCorrection` / §5 resolution-log until a
      user actually resolves an UNKNOWN is the **UNKNOWN resolution UI** item
      below — now built (**done 2026-09-06**). New
      `tests/Unit/Classification/UnknownFallbackMatcherTest.php` (always UNKNOWN/UNRESOLVED,
      never null — terminal contract, fixed 0 non-functional confidence, identical result
      for any item it reaches). **ClassificationEngineTest:** all **18 of 18 pass** — the
      previously-erroring true-UNKNOWN case (`/data/foo`, no pattern, not tmpfs) and the
      unrecognized-declaration fall-through case now return real UNKNOWN/UNRESOLVED results
      (asserting confidence 0 + reason), zero errors, zero skips. Every matcher in the
      Phase 2 matrix is now structural; the "tests first" approach from the phase's start
      finally closes the loop.
- [x] Full resolution-order integration test (§3.1's five-step order, end to end)
      — **done 2026-09-06** (`tests/Feature/ClassificationEngineResolutionOrderTest.php`,
      7 cases, 32 assertions). Deliberately DIFFERENT from the 18-case unit matrix:
      it boots the app (Feature suite, RefreshDatabase) and resolves the engine out of
      the real container (`app(ClassificationEngine::class)`), so the production
      dependency chain itself is what's under test — the AppServiceProvider
      `CuratedRuleMatcher` binding fed the real `config/classification_rules.php`; real
      DB rows (Server / Application / StorageItem / UserClassificationCorrection)
      re-read via Eloquent with relations eager-loaded; and a real whole-table
      `UserClassificationCorrection` query passed into `resolve()`. One realistic
      end-to-end case per tier: docker `backup: none` label → EXPLICIT DERIVED; a real
      owning-user correction → EXPLICIT PERSISTENT (with a second user's identical-
      signature correction in the same collection proving cross-user exclusion on real
      data); a real Immich curated rule → CONFIDENT PERSISTENT 99 (entry exists only in
      the shipped config, never in the unit slice — behavioral proof the container-bound
      matcher read the real file); a real tmpfs mount → LIKELY DERIVED 65; a no-signal
      item → UNKNOWN/UNRESOLVED. Priority proven on real data, not synthetic cases:
      Jellyfin `/cache/transcodes` matches BOTH the curated `/cache*` rule and the
      `cache` heuristic (verified via a real `HeuristicPatternMatcher` call on the same
      item), yet the engine resolves CONFIDENT 98, never LIKELY. Determinism confirmed:
      resolving each item twice yields identical tier/nature/confidence/reason. **Caught
      nothing the unit matrix missed** — the container-wired engine behaved exactly as the
      hand-constructed engine did (no DI, config, or DB-cast surprises).

**Phase 2 complete (2026-09-06).** All classification-engine checklist items — the
tier/matrix unit tests through the full resolution-order integration test — are checked
off, closing out the engine itself. Phase 3 (backup planner) is unblocked. The
remaining Phase 2 items below (classification results view, UNKNOWN/LIKELY confirmation
UI, CONFIDENT/EXPLICIT display-only review, manual re-classification trigger) are UI
work, tracked the same way Phase 1's 1.6/1.7 sit after Phase 1's banner — they don't
block the backup planner.
Read `docs/ui-foundations.md` first if this is a fresh session — reuse its component
conventions (Flux, badge colors, list/detail layout patterns) rather than improvising.

- [x] Classification results view per Server — list every `StorageItem` with its
      resolved `Classification` (data_nature, tier, confidence, reason string).
      Group or filter by tier for scannability (EXPLICIT/CONFIDENT shown for
      review; LIKELY/UNKNOWN need action). — **done 2026-09-06**: `pages::classifications.index`,
      server-grouped, data_nature + tier filters, badge colors per `ui-foundations.md`.
      **Fix 2026-09-09**: view now renders effective state (correction nature + EXPLICIT tier + 100%
      confidence) for resolved paths; filters apply to effective values, not raw classification row.
      **Follow-up 2026-09-09 (str-011):** Servers render as click-to-expand accordions; header `server-toggle-{id}`, body `server-section-{id}`. LIKELY rows
      gained "Disagree" dropdown; all resolved rows gained inline "Edit" affordance. Accordion tests
      added to `ClassificationResultsPageTest.php`.
      **Follow-up 2026-09-10:** accordion sections toggle independently — all start closed,
      each header opens/closes only its own section (multiple open at once), state
      `array $expandedServerIds`.
- [x] UNKNOWN resolution UI — the actual "[Mark as persistent] [Mark as
      regeneratable] [Mark as derived]" buttons from the roadmap mockup. On
      click: create a `UserClassificationCorrection` row (user_id, path_signature,
      data_nature, original_tier = the UNKNOWN tier being corrected,
      source_classification_resolution_id). This is the first place that model
      actually gets written to — read the model's exact current columns before
      building this, and re-read `classification-model.md` §5 for the full list
      of what should be captured at this moment (path, size, mount type, host
      OS/app context).
      — **done 2026-09-06**: three resolution buttons on UNKNOWN rows in
      `pages::classifications.index`, writing a `UserClassificationCorrection` via
      `App\Services\PathSignatureBuilder` (`{app_slug}:{mount_path}` / bare
      `mount_path` — byte-for-byte the frozen step-2 matcher's rule, pinned by
      contract tests incl. a real-engine re-match at EXPLICIT). The `(user_id,
      path_signature)` unique collision updates the existing correction in place
      rather than erroring; the row flips to a green "Resolved: …" badge + success
      toast. Schema writes exactly the model's columns (user_id, path_signature,
      data_nature, original_tier, source_classification_resolution_id); §5's size /
      mount-type / host-OS context tables don't exist on the model, so they are
      deliberately not captured. Does NOT re-run the engine — that's the manual
      re-classification trigger item below.
- [x] LIKELY confirmation UI — per `classification-model.md` §1, LIKELY tier
      "ask for confirmation on first backup; remember the answer per exact path
      afterward." Confirm what "remember" means concretely — does confirming a
      LIKELY match also write a `UserClassificationCorrection` (promoting it to
      EXPLICIT for next time), or is there a different, lighter-weight
      "confirmed" flag directly on `Classification`? This is a real design
      question worth resolving before building the button, not guessing.
      — **done 2026-09-06**: **design decision (recorded in
      `.ai/rules/classification.md`): the CORRECTION mechanism.** "Remember per
      exact path afterward" maps onto the `(user_id, path_signature)` correction
      key + §3.1 step-2 matcher re-match at EXPLICIT — the only "per exact path"
      persistence that re-resolves future runs (the engine is frozen, so a
      confirmation flag on `Classification` has no read path and would re-ask
      every run — a spec violation). Confirming is a first-class declaration of
      the path's data_nature, identical in epistemic weight to an UNKNOWN
      resolution, so it writes the same table: a single "Confirm as Derived"
      button on LIKELY rows calls the page's `confirmLikely()` (mirrors
      `resolveUnknown()` — authorize `update`, validate `tier === LIKELY` and
      data_nature not UNRESOLVED, `PathSignatureBuilder::forItem`,
      `updateOrCreate` on `(user_id, path_signature)` with `original_tier =
      Tier::LIKELY` + `source_classification_resolution_id`, drop the cached
      corrections, success toast). The policy consequence is intended:
      `backup-model.md` §1's `DERIVED×LIKELY→ASK` becomes `EXPLICIT DERIVED→
      EXCLUDE` on the next run — "the user said this is fine" means the plan
      stops asking and excludes. A pre-existing correction for the signature is
      updated in place (most recent user answer wins, same as the UNKNOWN flow).
      Confirmed LIKELY rows flip to a green "Confirmed: [nature]" badge, both
      the heuristic data_nature and confidence badges unchanged. Re-running the
      real container `ClassificationEngine` settles the confirmed path at
      EXPLICIT DERIVED (`EXPLICIT via personal correction: derived, originally
      likely`) — regression-tested in
      `tests/Feature/ClassificationLikelyConfirmationTest.php`. No engine or
      matcher files touched.
      **Follow-up 2026-09-09 (str-011):** LIKELY rows gained a "Disagree"
      dropdown (`overrideLikely()`, original_tier = LIKELY) mirroring the
      CONFIDENT row's affordance; every resolved row (LIKELY confirmed, UNKNOWN
      resolved, CONFIDENT overridden) gained an inline "Edit" that re-opens the
      three-nature picker — same tier-specific action, `updateOrCreate` writes
      the correction in place, Cancel writes nothing. Tests added:
      `ClassificationLikelyOverrideTest.php`, `ClassificationEditCorrectionTest.php`.
- [x] CONFIDENT/EXPLICIT display-only review — these tiers don't need a
      confirmation action per the tier definitions, just visibility, but
      consider whether a user should be able to override an EXPLICIT/CONFIDENT
      classification if they disagree (e.g. a mis-detected app). If yes, that's
      effectively a new correction path worth designing explicitly rather than
      accidentally allowing it through a generic "edit" button.
      — **done 2026-09-07**: **design decision (recorded in
      `.ai/rules/classification.md`): CONFIDENT is overridable, EXPLICIT
      app-declared is not.** A "Disagree" dropdown on CONFIDENT rows writes a
      `UserClassificationCorrection` (`original_tier = Tier::CONFIDENT`) via
      `PathSignatureBuilder` + `updateOrCreate` on `(user_id, path_signature)`
      — byte-for-byte the UNKNOWN-resolution write path — because the frozen
      engine's step-2 matcher already outranks the step-3 curated rule
      (`classification-model.md` §3.1), so the path settles at EXPLICIT with
      the user's nature on the next run with zero engine/schema changes. Both
      EXPLICIT and CONFIDENT rows render their full review surface (tier +
      data_nature badges, confidence, reason string). EXPLICIT app-declared
      (docker label / `.backup-policy`) is deliberately display-only: step 1
      runs before step 2, so a correction can never outrank app-declared
      metadata without reordering the frozen engine — flagged, not built. The
      per-server empty state is now filter-aware so an EXP/CONF-only server
      reads sensibly unfiltered and under a LIKELY/UNKNOWN filter.
      Regression-tested in `tests/Feature/ClassificationConfidentOverrideTest.php`
      (write surface, cross-user forbidden, in-place update, pre-existing
      correction overwrite, EXPLICIT/UNKNOWN rejection, real-engine re-match
      at EXPLICIT) + `tests/Feature/ClassificationResultsPageTest.php`
      (EXP/CONF render, no-confirm/no-generic-edit affordance). No matcher,
      engine, or migration touched.
      **Follow-up 2026-09-09 (str-011):** Every resolved row (CONFIDENT
      overridden, LIKELY confirmed, UNKNOWN resolved) gained an inline "Edit"
      that re-opens the three-nature picker — same tier-specific action,
      `updateOrCreate` writes the correction in place, Cancel writes nothing.
      Tests added: `ClassificationEditCorrectionTest.php`.
- [x] Manual re-classification trigger — re-run `ClassificationEngine` for a
      Server's `StorageItem`s on demand (e.g. after correcting several UNKNOWNs,
      confirm re-running doesn't re-ask already-resolved paths).
      — **done 2026-09-08 (fix)**: the classification results view renders the
      latest `Classification` per `StorageItem` only (`latest('id')->first()`) —
      rows are append-only run history, so showing every row re-ran the *duplicate
      "same volume twice" bug* after each re-classify. Filters apply before
      `latest('id')`; see `.ai/rules/classifications.md`.
      — **done 2026-09-07**: new `App\Services\ClassificationRunner` (`run(Server): int`)
      appends a fresh `Classification` row per non-stale `StorageItem` per run —
      real engine from the container, owner's `UserClassificationCorrection`s loaded
      once and passed to every `resolve()`. Stale items are skipped, never an error,
      never aborting the run. A run is purely the appended rows: no correction writes,
      no `StorageItem` mutation, no `ClassificationRun`/`ClassificationBatch` model.
      The step-2 matcher re-matches corrections on `path_signature`, so a path the
      user already resolved/confirmed settles at **EXPLICIT via personal correction**
      on re-run — never re-asked (regression-tested end to end). Button on
      `pages::classifications.index` (per-server `Re-classify`, authorizes `update`,
      `data-test="reclassify"`), toasts `Re-classified :count volume(s).` /
      info `No storage items to classify.`. Tests:
      `tests/Feature/ClassificationRunnerTest.php` (5 — no items → 0, stale skipped,
      correction re-match at EXPLICIT, append-only second run, cross-user isolation)
      + `tests/Feature/ClassificationsReclassifyTest.php` (5 — button render, real row
      persists + renders, end-to-end UNKNOWN→resolved re-match, zero-items info toast,
      cross-user 403). No engine/matcher/migration/model changes.

## 3 — Backup planner
Read `docs/ui-foundations.md` first if this is a fresh session — the plan review
screen's Policy badges (REQUIRED/EXCLUDE/REVIEW/ASK) must match the established
color mapping, and the manifest is exactly the kind of list screen the layout
conventions section covers.
- [x] `BackupPolicyResolver` — verify existing skeleton match logic against
      `backup-model.md` §1 table exactly; write missing tests — **verified 2026-09-08**
      (`app/Services/BackupPolicyResolver.php`, `tests/Unit/BackupPolicyResolverTest.php`
      — full 16-arm matrix covered: PERSISTENT×4=REQUIRED, DERIVED×EXPLICIT/CONFIDENT=EXCLUDE,
      DERIVED×LIKELY/UNKNOWN=ASK, REGENERATABLE×EXPLICIT/CONFIDENT=REVIEW,
      REGENERATABLE×LIKELY/UNKNOWN=ASK, UNRESOLVED×CONFIDENT/LIKELY/UNKNOWN=ASK,
      UNRESOLVED×EXPLICIT throws)
- [x] `BackupPlanItem` provenance (`reason` string generation per match) — **done 2026-09-08**
      (`App\Services\BackupPlanBuilder::build(Server): BackupPlan`, provenance reason
      template `<display-name> <mount_path> — <DATA_NATURE> / <TIER> — <classification.reason>`,
      included mapping REQUIRED/REVIEW→true EXCLUDE/ASK→false, previous_plan_id
      chaining, per-policy buckets total/required/excluded/review/unknown, DB::transaction,
      tests listed in `tests/Feature/BackupPlanBuilderTest.php`; finalization gating and
      diffing are the next rounds)
- [x] Plan finalization gating — UNKNOWN blocks, REGENERATABLE doesn't — **done 2026-09-08**
      (`app/Services/PlanFinalization.php` — `canFinalize()`, `blockingItems()`, `finalize()`;
       `app/Exceptions/PlanBlockedException.php` — carries blocking `Collection` + count;
       only ASK (policy = ASK) items block; REQUIRED/REVIEW/EXCLUDE never block;
       `blocked_reason` format: `"Blocked by N path(s): <mount>A, <mount>B"` capped at 5;
       `tests/Feature/PlanFinalizationTest.php` — 12 cases covering success, REGENERATABLE
       non-blocking, single/multi ASK blocking, exact blocked_reason string, exception
       payload, double-finalize guard, deterministic ordering)
- [x] Plan diffing — join on `previous_plan_id` chain, UNKNOWN-pile-over-time query
      — **done 2026-09-09** (`app/Services/PlanDiffService.php::diff()` returns
      `PlanItemChange` collection joined on `storage_item_id`; `unknownPileOverTime()`
      walks the `previous_plan_id` chain with batched query, 100-plan cap + cycle
      guard, ASK-only counts/sizes, newest→oldest; `tests/Feature/PlanDiffServiceTest.php`
      — 12 cases covering all diff types, ordering, chain walk, cycle guard; no new
      tables — schema already present per `backup-model.md` §1.2)
- [x] Backup plan review screen — per `backup-model.md` §1's manifest shape:
      Required / Excluded / Review / Unknown totals, with per-item `reason`
      strings visible (this is the direct value of `BackupPlanItem.reason`
      existing — surface it, don't just compute it and hide it).
      **Completed 2026-09-09** — `resources/views/pages/plans/⚡index.blade.php`,
      `Route::livewire('plans', 'pages::plans.index')->name('plans.index')`,
      sidebar link updated (`icon="archive-box"`, `route('plans.index')`),
      `Policy` enum `label()`/`badgeColor()` added (REQUIRED→blue/Excluded→slate/Review→amber/Ask→red),
      latest-plan-per-server eager load (`->with(['plans' => fn ($q) => $q->latest()->limit(1), ...])`),
      totals via `ByteSize::toNullableHuman()`, review-pending vs finalized chip (READ-ONLY),
      `tests/Feature/BackupPlanReviewScreenTest.php` — 8 feature tests mirroring
      `ClassificationResultsPageTest`/`BackupPlanBuilderTest` fixtures.
      **Follow-up 2026-09-09 (str-011):** Servers render as click-to-expand accordions; header `server-toggle-{id}`, body `server-section-{id}`. Accordion tests
      added to `PlanDiffViewTest.php`.
      **Follow-up 2026-09-10:** accordion sections toggle independently — all start closed,
      each header opens/closes only its own section (multiple open at once).
- [x] Plan finalization action — respect the UNKNOWN-blocks-finalization rule
      from `backup-model.md` §1; the UI must clearly show WHY a plan can't be
      finalized yet (which specific UNKNOWN items are blocking) rather than a
      generic disabled button. **Completed 2026-09-09** — Volt `finalize` action
      with confirm modal on `pages::plans.index`; `BackupPlanPolicy::update`
      authorization; blocking callout from `PlanFinalization::blockingItems()`
      capped at 5 paths; REVIEW items never block; `unset($this->servers)` state
      refresh; `PlanBlockedException`/`LogicException` caught for toasts;
      `tests/Feature/PlanFinalizationScreenTest.php` — 6 feature tests (finalize
      success, blocked reason, REVIEW non-blocking, cross-user 403,
      double-finalize guard, modal render).
- [x] REVIEW item surfacing — `REGENERATABLE` items flagged for review (per
      §1.1's rebuild-cost framing) need their own visual treatment distinct from
      blocking UNKNOWN items, since REVIEW doesn't block finalization.
      **Completed 2026-09-09** — Amber `flux:callout variant="warning"` sibling to the
      red blocking callout, live from `$plan->items->where('policy', Policy::REVIEW)`,
      capped at 5 mount paths with `+N more`; REVIEW table rows get an amber
      `flux:icon.arrow-path` mini marker next to the Policy badge with
      `data-test="review-row-{item-id}"`; REVIEW never blocks finalization —
      callout renders on finalized plans too (informational); test file
      `tests/Feature/PlanReviewSurfacingTest.php` (6 tests).
- [x] Plan diff view — per `backup-model.md` §1.2, using the `previous_plan_id`
      chain: show what changed since the last plan run (items newly included/
      excluded, policy changes). This is explicitly called out as feeding the
      beta metric "UNKNOWN rate trending down over time" (`roadmap.md`) — the UI
      should make that trend visible, not just the raw diff.
      **Completed 2026-09-09** — Added `#[Computed] planDiff()` and `unknownTrend()`
      to `pages::plans.index` Livewire component; renders "What changed since the
      last run" block per server with `previousPlan`: lists added/removed/changed
      rows with app name, mount path, old→new policy badges, size via
      `ByteSize::toNullableHuman()`; "No changes since the last run" notice when
      diff empty; UNKNOWN-pile trend "UNKNOWN paths over recent runs" inline series
      newest→oldest from `unknownPileOverTime()` with `data-test="unknown-trend"`;
      `data-test` hooks: `plan-diff-{server->id}`, `diff-change-{storageItemId}`,
      `plan-diff-no-changes`; unit tests `tests/Unit/PlanDiffServiceTest.php` (15
      tests), feature test `tests/Feature/PlanDiffViewTest.php` (6 tests); no
      regression in existing plan tests.

## 4 — Disk Layout Advisor (Proxmox wedge)
Read `docs/ui-foundations.md` first if this is a fresh session — this phase needs
the script/code display block and the lifecycle/status stepper components the
foundations doc calls out as worth building once and reusing.

**§4 complete 2026-09-10** (`str-012`). The full advisory loop is in: escalation
resolver → DETECTED advisory created on server-page load (idempotent sync on
mount, safe to re-run after re-scan/re-classify) → generate script (pool from
`host.proxmox_storage_pools`, never hardcoded) → inline review + copy → honest
"confirm run" checkbox → USER_CONFIRMED_RUN. Restore-safety verification stays
in Phase 8.

- [x] Escalation check — `data_nature IN (DERIVED, REGENERATABLE)` +
      `host.is_proxmox_guest` + disk match (`classification-model.md` §4) —
      **done 2026-09-10** (`app/Services/DiskLayout/EscalationResolver.php` +
      `app/Support/DiskLayoutDiskMapper.php`)
- [x] Script generator — hypervisor script (`backup-model.md` §5.1): allocate
      a new disk on the chosen storage pool, size = classified path size +
      headroom multiplier, attach as a new scsi/virtio device with `backup=0`.
      Storage pool name sourced from `host.proxmox_storage_pools` — never
      hardcoded. Reviewable shell script output, never auto-executed —
      **done 2026-09-10** (`app/Services/DiskLayout/ScriptGenerator.php`);
      guest script is a separate method, and the UI gates it behind the
      hypervisor step's confirmation
- [x] Script generator — guest script (`backup-model.md` §5.1): mkfs + mount new
      disk, stop affected containers, rsync cache path to new mount, rebind mount
      into containers, restart containers. **The UI must gate the guest script
      behind explicit confirmation that the hypervisor script ran** — its `mkfs`
      target device won't exist otherwise; hard dependency per §5.1, not a
      suggestion
- [x] Dynamic input sourcing (`backup-model.md` §5.2) — explicit checkpoint: disk
      size computed from `StorageItem.size_bytes` (the `du` measurement already
      gathered at discovery) × headroom multiplier, rounded up — never a fixed
      placeholder like `20G`; storage pool name from `host.proxmox_storage_pools`
      or asked of the user at generation time — never hardcoded to `local-lvm`
- [x] Restore-safety warning on BOTH scripts (`backup-model.md` §5.3) — both the
      hypervisor and guest script end with the restore-safety reminder, not just
      the guest script, since a user may run the hypervisor step, get interrupted,
      and forget the guest step exists; point it at the same restore-safety docs
      `verification-model.md` §3 scores against
- [x] `DiskLayoutAdvisory` status lifecycle wired to script generation /
      user-confirmed-run — **done 2026-09-10** (`generateScript` →
      `SCRIPT_GENERATED` + `generated_at`, `confirmRun` →
      `USER_CONFIRMED_RUN` + `confirmed_run_at`, both in `pages/servers/show`)
- [x] Advisory banner/alert — per `roadmap.md`'s mockup ("⚠ 61 GB of Jellyfin
      cache is on the same disk vzdump backs up..."), surfaced wherever relevant
      (server detail page, or a dedicated advisories list) when a
      `DiskLayoutAdvisory` exists with status `DETECTED`
- [x] "Generate migration script" action — triggers script generation, transitions
      `DiskLayoutAdvisory.status` to `SCRIPT_GENERATED`, displays the script for
      review (per `backup-model.md` §5, "User reviews and runs manually — never
      automatic")
- [x] Script display/download — the script must be genuinely reviewable, not
      just a black-box download; show it inline with syntax highlighting or
      similar, plus a copy/download action — inline `<pre>` block + Alpine
      clipboard copy
- [x] "I've run this" confirmation — transitions status to `USER_CONFIRMED_RUN`
      (`confirmed_run_at` timestamp). This is a manual, honest-system checkbox,
      not a verification — the actual verification is Phase 8's restore-safety
      check
- [x] Two-step script flow follow-up (str-016) — scripts stored split into
      `host_script_content` / `guest_script_content`; `host_confirmed_at`
      nullable timestamp gates the guest step (UI unlocks the guest card +
      confirm-run trigger only after host confirmation). `DiskLayoutAdvisoryStatus`
      enum unchanged. Legacy single-blob rows render as-is in the host card. Pool
      free-text placeholder is now "Enter the zfs or lvm pool name on which we can
      create new volume here". — **done 2026-09-11** (`pages/servers/show`)
      + `confirmHostRun`, tests in `DiskLayoutAdvisoryUiTest`
- [x] Status lifecycle display — show where an advisory sits in its lifecycle
      (`DETECTED → SCRIPT_GENERATED → USER_CONFIRMED_RUN → RESTORE_VERIFIED`,
      or `STALE`) clearly, since a user needs to know if an advisory has gone
      stale and needs re-review

## 5 — Backup engine
Read `docs/ui-foundations.md` first if this is a fresh session.
- [x] restic wrapper — manifest → destination (S3/B2/R2/Wasabi/MinIO/Hetzner) — **Completed 2026-09-10**: `app/Services/Backup/ResticWrapper.php`, `app/Services/Backup/ResticRepository.php`, `app/Services/Backup/ResticJsonParser.php`, `app/Enums/BackupDriver.php`, `config/backup.php`, migration `2026_09_10_083104_add_repository_password_to_backup_destinations_table.php`
- [x] `pg_dump`/`mysqldump` before volume snapshot for detected DBs — **Completed 2026-09-10**: `app/Services/Backup/DatabaseDumpEngine.php`, `app/Services/Backup/DatabaseContainerDetector.php`, `app/Services/Backup/BackupRunner.php`, `app/Jobs/RunBackupPlanJob.php`
- [x] Backup destination configuration form — S3/B2/R2/Wasabi/MinIO/Hetzner
      credentials (per `backup-model.md` §2's supported destination list).
      **Completed 2026-09-11**: `resources/views/pages/backups/destinations.blade.php`,
      `app/Http/Requests/StoreBackupDestinationRequest.php`,
      `app/Http/Requests/UpdateBackupDestinationRequest.php`,
      `app/Policies/BackupDestinationPolicy.php`,
      `database/migrations/2026_09_10_222836_add_user_id_to_backup_destinations_table.php`.
      ⚠️ **Known gap**: credentials stored in plaintext (Phase 12 scope — flagged as
      requested: `app/Http/Requests/StoreBackupDestinationRequest.php`,
      `app/Http/Requests/UpdateBackupDestinationRequest.php`).
- [x] Backup run history/log view — per Server or per plan, list `Backup` records
      with status, size, timestamp, destination. **Completed 2026-09-11**:
      second tab ("Run History") in `pages::backups.destinations`, with expandable
      detail row and database-dump status badges.
- [x] Manual "run backup now" trigger, separate from the schedule (useful for
      testing a newly finalized plan without waiting for 02:00). **Completed
      2026-09-11**: finalized-plan gate + D6 running-guard + destination selection
      modal in `pages::plans.index`, dispatches `RunBackupPlanJob` via Horizon.

## 6 — Schedules & retention
Read `docs/ui-foundations.md` first if this is a fresh session.
- [x] `CreateBackupJob`, `CleanupOldBackupsJob` via Horizon
- [x] Retention policy config (7 daily / 4 weekly / 12 monthly default)
- [x] Schedule configuration form — per `backup-model.md` §3's default (daily
      02:00), let a user adjust time/frequency.
- [x] Retention policy form — 7 daily / 4 weekly / 12 monthly defaults, editable.
- [x] Next-scheduled-run display, so a user can confirm their config took effect
      without waiting for the actual scheduled time.

## 7 — Restore
Read `docs/ui-foundations.md` first if this is a fresh session — the restore
wizard's disabled Cache option needs a visually distinct treatment, not just an
unchecked checkbox; check the foundations doc for the app's confirmation-modal
convention too, since restore destination confirmation is exactly that case.
- [x] Selective restore into fresh location — never in-place. `RestoreRunner`
      resolves include filters on the Laravel side from the snapshot's own paths
      (`restic snapshots <id> --json`), runs `restore --target` with host
      bind mounts into a fresh `{base_dir}/{server}/{backup}/{restore}` dir,
      and marks the row COMPLETED/FAILED. Default base
      `/var/tmp/stratum/restores`, configurable via `RESTORE_BASE_DIR`.
- [x] Cache explicitly unselectable in restore UI (not just unchecked)
- [x] Restore wizard — per `backup-model.md` §4's mockup: Database / Persistent
      files checkboxes, with Cache "greyed out / unavailable by design, not just
      unchecked" — implemented as a genuinely disabled, visually distinct
      `flux:checkbox disabled` option with caption "Never backed up — excluded
      data is not a restore option" (matches the doc's explicit reasoning).
      Database is auto-selected only when the snapshot's manifest has
      `db_dumps`; a backup without dumps keeps it disabled.
- [x] Restore destination confirmation — staged QUEUED Restore row + exact
      deterministic target path shown in the modal ("A fresh numbered folder
      ... originals untouched"), Cancel deletes the staged row, Start dispatches
      `RunRestoreJob`. One QUEUED/RUNNING restore per server (D6 guard).
- [x] Restore progress/status view — recent-restores list per server with
      QUEUED→RUNNING→COMPLETED/FAILED badges + live poll while a run is active.

### §7 completion notes (2026-09-12)
- Design decision: restore target root is **configurable** (`config/restore.php`
  → `RESTORE_BASE_DIR`, default `/var/tmp/stratum/restores`); per-run path is
  deterministic `{base}/{server_id}/{backup_id}/{restore_id}`.
- Component semantics: snapshot stores each absolute mount path plus the db-dump
  staging dir; Database-only → `--include` the dump dir, Persistent-only → all
  snapshot paths minus the dump dir, both → whole snapshot (empty includes).
- `ResticWrapper::restore()` never writes to the original — `--target` always
  points at the fresh base; `run()` refuses any non-COMPLETED backup or one
  without `snapshot_id` (R7).
- Verification phase (§8) builds on this: the fresh target is exactly what the
  scratch-container restore test exercises.

## 7.5 — Gap-fill rounds (2026-09-12)

Deep doc-vs-code audit (build-order × classification/backup/verification specs ×
roadmap/ui-foundations × git history). These are spec-promised capabilities that
were never scheduled, plus follow-ups on half-done items. Approved by the user
2026-09-12; A2 = implement, A10 = formally deferred, corpus = spec-guided and
worker-authored.

- [x] **GF-1 — Curated CONFIDENT corpus, remaining ~22 apps** (`classification-model.md`
      §2.2). Matcher ships but the table has only jellyfin/immich/postgres and an
      explicit `TODO` (config/classification_rules.php:63). Author the rest
      spec-guided: PostgreSQL/MySQL/MariaDB/MongoDB/Redis; Jellyfin/Plex/Immich
      already in; Nextcloud/Vaultwarden/Ghost/WordPress/n8n/Gitea;
      Sonarr/Radarr/Prowlarr/qBittorrent; `node_modules/.cache`, `.next/cache`,
      build caches. **Every rule names `data_nature` explicitly per path** and
      carries the doc's confidence band (95–99 exact known path, 85–94 partial /
      pattern). App-group → separate atomic tasks; each extends the
      `CuratedRuleMatcherTest` table. Remove the TODO when done.
- [x] **GF-2 — UNKNOWN-resolution audit fields** (`classification-model.md` §5:
      "the schema should support it from day one"). Migration + capture of
      resolution context on the correction record: size, mount type, host OS/app
      context, chosen data_nature, engine tier before correction. UI display-only.
- [x] **GF-3 — Within-tier corroborating confidence nudge** (§3). LIKELY paths gain
      \*display\* confidence from `file_count` / `recently_modified_file_count` /
      `cache_dir_hits` (already gathered). Display-only: **never changes tier or
      behavior** (AGENTS rule 5); only a real rule match promotes a tier.
- [x] **GF-4 — Resolution-log → rule growth loop** (§6 + roadmap Phase 13). Surface
      `user_classification_corrections` to the operator with a reviewed "promote
      to curated rule" action that writes `config/classification_rules.php` —
      manual, in-repo, per-account review. No crowdsourcing/external rules repo
      (AGENTS rule 8).
- [x] **GF-5 — LXC persistent-mounting warning in guest script** (`backup-model.md`
      §5.1 follow-up fix). Audit the emitted guest script and add a regression test:
      it must flag `pct set <id> --mp0 …` for persistent LXC mounting and never
      invent an fstab/guest-internal mechanism.
- [ ] **GF-6 — Backup fail-closed regression tests for D1–D7** (`backup-model.md` §2).
      One test per decision, focused on the invariants that have no checklist line:
      D2 detached+poll with 2h budget; D3 idempotent `restic cat config`→`init`;
      D4 **ALL detected DB dumps failed/skipped → backup FAILED**; env-only
      `RESTIC_PASSWORD` (never in argv); manifest/`--json` parse fail-close;
      one-RUNNING guard; finalized-plan requirement.
- [ ] **GF-7 — Verification cadence** (`verification-model.md` §6 + §4). Weekly
      verified-restore schedule + more-frequent integrity checks; this defines the
      "2× scheduled test interval" input for the §4 staleness cap. Run-now trigger
      already itemized in §8.
- [ ] **GF-8 — Restore-safety fold-back branch** (§2). Deferred: no
      `RecoveryScoreCalculator` exists until Phase 8. Parked below — revisit at Phase 8.
- [ ] **GF-9 — Drop legacy `servers.ssh_key` via a real migration.** The column was
      removed by rewriting the create migration in-place (b8fe2a4); dev DBs from
      before 2026-09-06 keep a dead column (migration numbering even skips
      000018). Add the drop migration so every DB converges.
- [ ] **GF-10 — `⚡` SFC convention fix.** `resources/views/pages/backups/destinations.blade.php`
      is the only Livewire page missing the `⚡` prefix. Rename to
      `⚡destinations.blade.php` (class-based component unchanged, `pages::backups.destinations`).
- [ ] **GF-11 — Remove dead `config/restore.php` poll keys.** `ResticWrapper` reads
      `backup.poll_interval_ms` / `backup.max_run_seconds` (config/backup.php:28,34);
      restore.php's own `poll_interval_ms`/`max_run_seconds` (lines 16,22) are
      never read. Delete them so the polling contract lives in exactly one place.

Gap-fill round 2 (2026-09-12, from the live Home.l discovery failure + user design
pre-approval). Root cause found in production: Horizon's supervisor-1 `timeout => 60`
kills `ServerDiscoveryJob` mid-`du`, and the worker-level kill is
un-catchable inside the job's `catch (\Throwable)` → no `failScan`, server stuck in
`connection_status=discovering` for the full 2h staleness window. Fixes below.

- [x] **GF-12 — Discovery on a dedicated long-timeout Horizon queue.** Add a
      `discovery` supervisor to `config/horizon.php` (`timeout => 7200`, `tries => 1`,
      mirroring supervisor-1 shape) and route every `ServerDiscoveryJob` dispatch to
      the `discovery` queue. `ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS` (7200)
      stays the UI's staleness bound; the supervisor must never kill the job before
      it. Routing discovery off `default` also removes it from the
      Horizon/multiplex `queue:listen` contention.
      — **GF-12a done** (`str-030`, `bc1edb8`, supervisor config). **GF-12b done**
      (`str-031`): routed via `$this->onQueue('discovery')` in the constructor. The
      prompt's originally-prescribed `public string $queue = 'discovery';` is
      impossible on PHP 8.5 — `Illuminate\Bus\Queueable` declares `public $queue;`
      and a differing class-level default is an incompatible trait-property override
      (compile-time fatal). `onQueue()` is the correct single routing point; the
      regression guard `public bool $deleteWhenMissingModels = true;` was restored in
      the same round. `DU_TIMEOUT_SECONDS` raised 600 → 1200s for large-volume
      (multi-hundred-GB media/photo) full traversals — still bounded by the 7200s
      supervisor, so no out-of-band kill risk.
- [ ] **GF-13 — `NOT_BACKABLE` data nature for never-backable paths.** New
      `DataNature::NOT_BACKABLE` (+ `Tier::EXPLICIT`) for mount roots that hold no
      copyable content: sockets/fifos/char/block devices (`/var/run/docker.sock`) and
      single-file bind mounts (`/etc/localtime`). Detected during discovery via a
      batched `stat -c %F` probe (GNU coreutils, parsed on the Laravel side — AGENTS
      rule 2), recorded as a StorageItem host fact, resolved to
      `NOT_BACKABLE`×`EXPLICIT` by a new early-step matcher, `EXCLUDE` in the policy
      matrix, and hidden from the results list. Spec rows added to
      `classification-model.md` §0.1 and `backup-model.md` §1.
- [ ] **GF-14 — Long-running backup/restore/verification job supervision.** After
      GF-12 lands, audit `BackupRunner`/restore/verification jobs against Horizon's
      per-supervisor `timeout` and give each long-running job class a dedicated
      queue+supervisor the same way discovery gets one. Split into per-job tasks
      during implementation.

Deferred / parked (2026-09-12, recorded here so they don't resurface as drift):

- **Deferred: PostgreSQL production switch.** Dev stays sqlite (Phase 0.1 decision,
  `config/database.php:20-21` TODO is load-bearing). roadmap topology assumes
  postgres; a real conversion is parked — revisit before Phase 13 Beta prep.
- **Deferred: time-to-first-backup metric** (roadmap beta metrics). Instrument
  first-BACKCOMPLETED timestamp when the beta metrics dashboard is built.
- **Parked: charts vehicle decision** (ui-foundations: Flux Pro vs standalone lib
  vs custom). Must be resolved before the Phase-8 Recovery Score trend and Phase-13
  dashboard. No code until then.
- **Parked: spec-doc reconciliations (C1–C7).** Known contradictions between spec
  prose and shipped behavior (UNKNOWN 0-vs-42% confidence example, §0.1 "always
  REVIEW"/§1 REGENERATABLE blanket wording vs the ASK-blocking matrix, "global
  schedules in v1" vs per-plan, `ClassificationResolution` model named but FK
  rerouted to `classifications.id`, the three phase-numbering schemes, lowercase
  `unknown` / "CACHE" leftovers, loose §5 worked-example arithmetic). Frozen-model
  files — reconcile deliberately, one doc per session, after the implementation
  gaps above.

## 8 — Verified restore + Recovery Score
 Read `docs/ui-foundations.md` first if this is a fresh session — the Recovery
 Score card is explicitly called out there as worth its own real design pass, not
 a one-off inline build.
- [ ] Scratch-container restore test (spin up → restore → health check → teardown)
- [ ] `RecoveryScoreCalculator` — one test per component in `verification-model.md` §2
- [ ] Staleness cap + unknown-data penalty as independent, separately-tested modifiers
- [ ] Restore-safety check — VM vs. LXC branching per `verification-model.md` §3
- [ ] Regression tests against the two worked examples in §5 (94/100, 41/100)
- [ ] The Recovery Score card itself — per `verification-model.md` §5's two
      worked examples (94/100 and 41/100 mockups) and §2's component table.
      Should be legible to a non-technical client at a glance, per `roadmap.md`'s
      explicit framing ("makes this legible to a non-technical client instantly").
- [ ] Component-level breakdown — each of the six scored components (backup
      completed, DB dump integrity, persistent volumes, derived-data exclusion,
      restore-safety, verified restore test) shown individually with pass/fail,
      not just the rolled-up number.
- [ ] Staleness cap / unknown-data penalty explanation — when either modifier
      applies (per §4), the UI should say so explicitly ("capped at 50 — restore
      not verified within 2x interval"), not just show a lower number with no
      explanation.
- [ ] Manual "run verification now" trigger.
- [ ] Verification run history.
- [ ] Restore-safety check display for Proxmox guests (§3) — VM vs. LXC branch
      result shown clearly, tied to the relevant `DiskLayoutAdvisory` if one
      exists.

## 9 — Demo asset

- [ ] Scripted disaster + recovery on your own homelab (content, not code — no session needed)

## 10 — Alerts & disk protection
Read `docs/ui-foundations.md` first if this is a fresh session.
- [ ] SSH-poll-based growth alerts (named causes, not just "disk full")
- [ ] Alerts list/notification view — per `roadmap.md`'s mockup ("Jellyfin cache
      grew 35 GB in 24 hours ⚠", "Disk at 85%..."), named-cause alerts, not
      generic "disk full" messages.
- [ ] Alert configuration (thresholds, if any are meant to be user-adjustable —
      check if the roadmap implies fixed thresholds or configurable ones; if
      unspecified, flag it as a decision needed before building the settings UI).

## 11 — Migration helper
Read `docs/ui-foundations.md` first if this is a fresh session.
- [ ] Copy persistent volumes + db, skip cache, to new host
- [ ] Migration wizard — pick target host, review what will be copied (persistent
      volumes + DB, skip cache, per `roadmap.md`), confirm and run.

## 12 — Security & hardening
Read `docs/ui-foundations.md` first if this is a fresh session.
- [ ] Encrypt SSH keys, S3 credentials at rest
- [ ] Audit log: user, action, resource, timestamp, IP, result
- [ ] SSH host key verification, API rate limiting
- [ ] Audit log viewer — user, action, resource, timestamp, IP, result (per
      `roadmap.md`'s Phase 13 spec) — this is largely a read-only list/filter UI
      once the underlying audit logging exists.
- [ ] SSH key management — if credential rotation needs a UI beyond editing the
      Server form (e.g. viewing key fingerprint, rotation history).

## 13 — Beta prep
Read `docs/ui-foundations.md` first if this is a fresh session — the metrics
dashboard likely needs a chart component, which is explicitly flagged there as a
Flux-Pro-or-alternative decision point, not something to build blind.
- [ ] Metrics instrumentation (classification accuracy, backup size reduction, RTO, etc.
      per `roadmap.md` "Metrics that matter in beta")
- [ ] Simple internal metrics dashboard — classification accuracy (UNKNOWN rate
      trend, using Phase 3's plan-diffing work), backup size reduction, restore
      success rate, verified-restore pass rate (per `roadmap.md`'s "Metrics that
      matter in beta" list). This can be minimal/internal-only — it's for you to
      watch beta health, not a polished customer-facing feature.

---

## Explicitly not a session on this list

If a task seems to require one of these, stop — don't implement it speculatively:

- `AgentServerExecutor` (Go agent)
- Community/crowdsourced classification rules
- Teams / RBAC / SSO
- Kubernetes support
- Live Proxmox API integration (disk creation, automated migration execution)
- Managed/hosted control plane