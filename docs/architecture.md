# Architecture

## Stack

PHP 8.5 / Laravel 13 / Livewire 4 / Tailwind / PostgreSQL / Redis / Horizon / Pest / Larastan / Pint.

## Execution abstraction

All host interaction goes through one interface so SSH can be swapped for an agent later without touching any calling code:

```php
interface ServerExecutor {
    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult;
    public function disconnect(Server $server): void;   // added 2026-09-02: hosts manage connection
}
```

- `disconnect(Server $server)` was added to the frozen interface on 2026-09-02 (Phase 1.2 follow-up) so
  host code can release an individual server's cached connection through the abstraction instead of
  binding to the concrete `SshServerExecutor`. It closes/evicts that server's session only — other
  servers' cached connections are untouched. Previously this lifecycle method lived only on the SSH
  implementation, forcing `ConnectionProbe` to type-hint the concrete class and defeating the swap-for-an-agent
  purpose of the interface.
- v1 implementation: `SshServerExecutor`.
- `AgentServerExecutor` only gets built once continuous monitoring or SSH latency is a proven, not hypothetical, problem (deferred — see roadmap "Deliberately deferred", Go agent).
- Implementation: `app/Contracts/ServerExecutor.php`, `app/Contracts/CommandResult.php`, `app/Services/SshServerExecutor.php`.
- Every phase below (discovery, classification signal-gathering, backup, restore, verification) calls `ServerExecutor::execute()` — none of them know or care whether it's SSH or an agent underneath.

Root-written host trees: any tree a root container writes (restic backups/restores, verification scratch targets) has SSH-user-writable boundary directories with snapshot-owned data beneath them. Boundaries are prepared with `App\Services\Shared\RootTree` (`mkdir -p` plus a non-recursive `chown` through a root container); never `chown` recursively, never run restic as the SSH user, and moving or removing such a tree goes through `RootTree` as well. The service owns the protocol. This applies to backup, restore, and verification trees.

## Host connection & discovery flow (Phases 2–3)

```
Add Server (name, hostname, port, user, select SSH key from user's keypair)
        │
        ▼
Connection probe:  uname, docker version, docker info, df, lsblk, findmnt
        │
        ▼
Host fact table:  OS, kernel, Docker version, disk layout
        │
        ▼
Storage discovery:  docker inspect (mounts) → docker system df -v (named-volume sizes)
                    / du (bind-mount sizes) → find (signals) → .backup-policy file
                    (EXPLICIT declarations, classification-model.md §2.1) → stat -Lc
                    (file-type signals for NOT_BACKABLE)
        │
        ▼
Classification engine (see classification-model.md)
```

Implementation: `app/Jobs/ServerDiscoveryJob.php` (orchestration), `app/Services/HostConnectionTester.php` (pre-save connectivity check), `app/Services/ConnectionProbe.php` + `app/Services/ConnectionProbe/*` (probe parsers), `app/Models/HostFact.php` (facts), `app/Services/StorageDiscoveryService.php` + `app/Services/StorageDiscovery/*` (parsers), `app/Services/ClassificationEngine.php`.

### Where Proxmox detection fits (Phase 4.5 dependency)

Proxmox-guest detection is a **host-level fact**, gathered once during the initial connection probe alongside `uname`/`docker version` — not a per-classification-run check. It belongs in the same fact table as OS and kernel version:

```
Connection probe adds:
  cat /sys/class/dmi/id/sys_vendor + cat /run/systemd/container  (world-readable, no sudo)
  → host.is_proxmox_guest: bool
  → host.proxmox_guest_type: vm | lxc | null
  → host.proxmox_storage_pools: string[] | null
```

Implementation: `app/Services/ConnectionProbe/ProxmoxGuestDetector.php`, `app/Enums/ProxmoxGuestType.php`.

This runs once per host (cached, re-checked only on manual re-scan), because it doesn't change between backups. The classification→advisor escalation check (`app/Services/DiskLayout/EscalationResolver.php`) reads this fact — it never re-derives it — when deciding whether a CACHE-classified path needs to be escalated to the Disk Layout Advisor (see `classification-model.md` §4.3).

`proxmox_guest_type` is stored separately from the boolean because VM vs. LXC diverge later: the excluded-disk restore procedure is not the same for both (LXC mount points can be wiped on restore in a way plain VM disks aren't), and `verification-model.md`'s restore-safety check branches on this field.

`proxmox_storage_pools` (e.g. `["pve", "rpool"]` — the underlying VG/zpool names visible from inside the guest) is gathered the same way, only for hosts where `is_proxmox_guest` is true. This is what the Disk Layout Advisor's hypervisor-side script (`backup-model.md` §5.2) reads to let the user pick a target pool for the new excluded disk, instead of hardcoding one — pool naming isn't consistent across Proxmox installs. Note this fact describes the storage *visible from the guest* (PVE-side names like `local-lvm`/`local-zfs` are not exposed), gathered via a guest-side signal or asked at setup, not queried through a live Proxmox API connection — the platform still has no direct hypervisor access (see Non-goals below).

### Storage sizing: bind mounts vs. named volumes (Phase 1.4 follow-up)

Docker's `docker inspect` reports each mount's `Type` as `bind`, `volume`, or `tmpfs` — read during discovery to set `StorageItem.is_tmpfs`, and, since the 1.4 named-volume follow-up, also persisted as the `StorageItem.mount_type` enum fact (nullable — non-Docker storage items have none). It matters for sizing too, because bind mounts and named volumes have fundamentally different filesystem permission profiles:

- **Bind mounts** (`Type: "bind"`) — `Source` is an explicit host path the user chose. Ordinary filesystem permissions apply; the non-root SSH user can typically `du` it directly (per `AGENTS.md`'s non-root SSH constraint).
- **Named volumes** (`Type: "volume"`) — `Source` is Docker-managed, under `/var/lib/docker/volumes/<name>/_data`, which is root-owned and locked down (typically `root:root`, mode `710`) regardless of `docker` group membership. `docker` group membership grants daemon-socket access (`docker ps`/`inspect`/etc.) — it does **not** grant filesystem read access under Docker's own data directory. A non-root SSH user's `du` against a named-volume path will silently fail or return nothing, even though `docker inspect` itself succeeds.

This means `StorageDiscoveryService`'s sizing step cannot use one strategy for every mount. Branched by `Type`:

- `Type: "bind"` → `du -sb <host_path>` (unchanged — works today), **except** when the source is a Docker volume root.
- **Bind to a Docker volume root** — a bind mount whose `Source` is exactly `/var/lib/docker/volumes/<name>` or `/var/lib/docker/volumes/<name>/_data` is a root-locked volume root in disguise (a compose file can bind-mount the volume directory directly). It is sized like a named volume: `DockerVolumePath::volumeName()` derives `<name>` from the path, and the once-per-run `docker system df -v` map supplies the bytes — never `du`. `docker_volume_name` is **not** written for these bind items; the derived name is only a df-v lookup key. A deeper subpath (e.g. `.../_data/sub`) is not the whole volume and stays unresolved as `DOCKER_INTERNAL_PATH` (as does a volume root missing from the map).
- `Type: "volume"` → `docker system df -v`, parsed for the matching volume **name**, never the filesystem path. `docker system df -v` runs through the same `ServerExecutor`/Docker-daemon path already proven to work (no new permission surface, no elevated SSH access) and reports Docker's own internal size accounting per named volume. Named-volume sizing is therefore keyed by volume name, not `host_path` — persisted during discovery as `StorageItem.docker_volume_name` (nullable string, the raw `Name` fact from the `docker inspect` mount entry; populated for `Type: "volume"` mounts only), so the sizing branch never reads the overloaded display `name`. Because the command is resource-intensive (Docker traverses the filesystem of every image, container, and volume), it is issued **once per discovery run** (when the run has at least one named-volume mount or a bind to a Docker volume root) and its parsed name→bytes map is shared by every volume row — never once per volume item.
- `Type: "tmpfs"` → unsized, `size_bytes` stays `null` (unchanged) — no filesystem or Docker-API measurement is meaningful for ephemeral RAM-backed storage.

Implementation: `app/Enums/MountType.php`, `app/Services/StorageDiscovery/MountTypeDetector.php`, `app/Services/StorageDiscovery/DockerVolumePath.php`, `app/Services/StorageDiscovery/DockerVolumeSizeParser.php`, `app/Services/StorageDiscovery/ContainerMountParser.php`, `app/Services/StorageDiscovery/DuSizeParser.php`.

### Application identity matching (Phase 2.5)

Storage discovery must recognize when a container has been recreated, renamed, or updated — so that its `Application` record (and associated `StorageItem` history) is preserved instead of duplicated. This is done by `ApplicationIdentityMatcher`, which applies a six-rung ladder of stable Docker identity facts. The first rung with any candidate wins; if multiple candidates match at a rung, a new row is created (the ambiguity is recorded for operator review).

1. **Operator label** — `com.stratum.application` matched against `Application.identity_key`. An operator can set this label on any container to force a stable identity across image changes, renames, or compose project changes.
2. **Compose project + service + container number** — `com.docker.compose.project`, `com.docker.compose.service`, `com.docker.compose.container-number`.
3. **Compose working_dir + service + container number** — `com.docker.compose.project.working_dir`, `com.docker.compose.service`, `com.docker.compose.container-number`.
4. **First compose config file + service + container number** — the first file from `com.docker.compose.project.config_files`, plus service and container number.
5. **Exact `container_name`** — the Docker container name.
6. **Last resort: `slug` + sorted mount destinations** — only when exactly one existing application shares the same image slug and the same set of mount destination paths.

A container whose `com.docker.compose.oneoff` label is `True`/`true` skips matching entirely and always creates a new row (one-off jobs like `docker compose run` must not re-link).

The matched (or new) `Application` row is updated in place with the latest `container_name`, `slug`, `name`, `image`, `metadata`, `runtime_env`, `compose_project`, `compose_working_dir`, `compose_config_files`, `compose_service`, `compose_container_number`, and `identity_key` — preserving its primary key so `StorageItem` foreign keys remain valid.

#### Application dismissal (Phase 2.5 follow-up)

- **`archived_at`** is a nullable timestamp column on `Application`. An application can be dismissed only when it has **no non-stale `StorageItem`** rows. Dismissal archives the application by setting `archived_at` to the current timestamp — it never deletes rows.
- **`backup_excluded_at`** is a nullable timestamp column on `Application` and a standalone application's exclusion flag (no compose project). When set, the application is excluded from backup: its storage items become `SKIP` in the plan, its compose files are not staged, and its database dumps are skipped. This exclusion is controlled independently of dismissal and survives re-discovery.
- Dismissal writes one `application.dismiss` audit row carrying the application's `displayName()` at the moment of dismissal.
- Every pending `ApplicationIdentityProposal` whose `application_id` **or** `candidate_application_ids` array names the archived application is rejected (`status = rejected`, `resolved_at` set).
- The archived application is **excluded** from:
  1. The Applications table,
  2. Stale items,
  3. Identity matching (it is never considered a candidate by `ApplicationIdentityMatcher::match()`),
  4. Redeploy candidates (it is never proposed by `ApplicationIdentityMatcher::redeployCandidates()`).

#### Redeploy candidates (Phase 2.5 follow-up)

When `ApplicationIdentityMatcher::match()` returns no application and no candidates (the container has no identity match at any rung), `ApplicationIdentityMatcher::redeployCandidates()` proposes every **non-archived** application that satisfies all of the following:

- Same non-null `compose_project`
- Same non-null `compose_working_dir`
- Same sorted set of storage-item `mount_path` values as the container's mount destinations (image upgrades allowed — the image slug is not compared)

When `redeployCandidates()` returns a non-empty collection, exactly one pending `ApplicationIdentityProposal` is created for the new application, with `candidate_application_ids` carrying **all** of the matching application ids. When no application matches, no proposal is created. The new application is created first (as a standalone row), then the proposal links them for operator confirmation or rejection.

Implementation: `app/Services/StorageDiscovery/ApplicationIdentityMatcher.php`, `app/Services/StorageDiscoveryService.php`, `app/Models/ApplicationIdentityProposal.php`.

### Application display names and confirmation (Phase 2.5 follow-up)

- **`name_override`** is a nullable column on `Application` that stores explicit user intent. It is never written by discovery — only by the operator through the Applications table UI.
- **`Application.name`** remains non-nullable and is the computed display name produced by `ApplicationNaming::resolve()` (a deterministic label that includes the stable word: stack base + word + service segment, e.g. `babble-sunshine` / `babble-sunshine-worker`). The pre-word edit default (the same label without the word, e.g. `babble` / `babble-worker`) comes from `ApplicationNaming::defaultsFor()`. Discovery writes `name` (the computed label) on every run to reflect the current container identity; it never writes `name_override`. The computed `name` is not the pre-word default — the edit field pre-fills the default, while `displayName()` shows the computed name when no override is set.
- **`displayName()`** is the single source for display. It returns the override only when it is set and non-empty (`$this->name_override !== '' && $this->name_override !== null`), otherwise `name`. (It is not a null-coalescing `??` over the raw value.)
- **Identity hint**: when at least one listed application has a null `identity_key`, one note renders below the Applications table. It lists up to five affected `displayName()` values, then `and N more` when longer, and ends with the exact instruction `Add com.stratum.application to their compose service labels, then re-scan.`
- **Applications table editing**: the Livewire table edits `name_override` inline. The edit field pre-fills the pre-word default from `ApplicationNaming::defaultsFor()` (e.g. `babble` / `babble-worker`). It stores the exact typed value, validated as `[A-Za-z0-9-]+`, max 64 characters, unique per `server_id`. Every change is audited as `application.rename` with the old and new `displayName()`. A reset action clears `name_override` (sets it to `null`), so `displayName()` falls back to the computed `name`.
- **Pending identity proposals** live in a separate `application_identity_proposals` table/model (`ApplicationIdentityProposal`) — not columns on `Application`. Fields: `server_id`, nullable `application_id` (the newly created application; nulled on confirm), `candidate_application_ids` (JSON array of candidate ids), `status` (`pending` / `confirmed` / `rejected`), and `resolved_at`. There is no `identity_proposal` or `proposed_merge_into_id` column on `Application`.
- **Proposal creation**: `ApplicationIdentityMatcher::match()` only returns candidate applications (and the single match, if any). When the matcher returns multiple candidates, `StorageDiscoveryService::discover()` creates the new `Application` row and creates or refreshes a pending `ApplicationIdentityProposal` for it carrying the `candidate_application_ids`.
- **Confirm** (`ApplicationIdentityMerger::confirm($proposal, $candidateId)`) validates that the proposal is `pending`, that `$candidateId` is in `candidate_application_ids`, and that the candidate and the new application belong to the same server. It copies the new application's container facts onto the candidate (never writing `name_override`), repoints or merges the new application's `storage_items` to the candidate by `mount_path` (merging discovery fields when a candidate item at that path already exists), deletes the new application, nulls the proposal's `application_id`, and sets `status = confirmed` and `resolved_at`. The candidate's primary key and its `name_override` are preserved.
- **Reject** (`ApplicationIdentityMerger::reject($proposal)`) sets `status = rejected` and `resolved_at`; it does not clear proposal flags. Both applications and their storage items remain, and the new application stays as a standalone application.
- The Applications table lists applications that have at least one non-stale storage item, or have a pending identity proposal.

### Compose stack naming (Phase 2.5 follow-up)

- The Applications table groups applications by compose stack. The **stack header** defaults to the `ApplicationNaming` computed stack label (base + stable word, e.g. `babble-sunshine`), derived from the applications' `compose_project` and `compose_working_dir`. The raw `(compose_project, compose_working_dir)` pair is a **technical key** shown only as a detail, never as the primary display.
- **`ComposeStack.name_override`** stores an explicit user rename for the stack. It is validated as `[A-Za-z0-9-]+`, max 64 characters, unique per `server_id`. The override does **not** cascade to service names — applications keep their own `ApplicationNaming`-derived names (and their own `Application.name_override` if set).
- When the operator edits the stack header, the change is audited as `stack.rename` with the old and new display label. A reset action clears `name_override` (sets it to `null`), so the header falls back to the computed `ApplicationNaming` stack label.
- The stack rename is stored on the `ComposeStack` record (one per `server_id`, `compose_project`, `compose_working_dir`). That record also carries `excluded_at` for backup exclusion (see `backup-model.md` §1), making `ComposeStack` the single backup-layer stack record.

## Data flow summary

```
Discovery → Classification → Backup Planner → Backup Engine (restic) → Schedules/Retention
                   │
                   └──► Disk Layout Advisor (if host.is_proxmox_guest && path has CACHE on included disk)

Backup Engine → Restore (selective, into fresh location) → Verified Restore → Recovery Score
```

## Non-goals for v1 (see roadmap "Deliberately deferred")

- No agent.
- No live Proxmox API integration — Disk Layout Advisor outputs a reviewable script, not an automated action.
- No ML in classification — deterministic rules only.
- No externalized knowledge base (separate repo, YAML schema, community PR pipeline) — the curated rule table ships as versioned config inside the Laravel app. Same "defer until forced" standard as the agent decision above; see `classification-model.md` §6.
- No standalone `BackupRecommendation` entity — the recommendation is a pure function of `(data_nature, tier)` computed at plan-build time and stored only as the `reason`/`policy` fields on `BackupPlanItem`. Promote it to a real model only if recommendation history needs to be tracked independent of a plan run.

## Domain model (frozen for Phase 0)

```
CORE           User, UserSshKey, Server, HostFact, Application, StorageItem
INTELLIGENCE   Classification (data_nature + tier fields)
BACKUP         BackupPlan, BackupPlanItem, BackupDestination, BackupRepository, Backup
RECOVERY       Restore, VerificationRun, RecoveryScore
OPTIMIZATION   DiskLayoutAdvisory (carries proxmox_guest_type — see below)
CROSS-CUTTING   AuditLog (user, action, resource, timestamp, IP, result)
```

Implementation: `app/Models/` — one Eloquent model per entity (`User`, `Server`, `HostFact`, `StorageItem`, `Classification`, `BackupPlanItem`, `DiskLayoutAdvisory`, …). Enums in `app/Enums/` (`DataNature`, `Tier`, `Policy`, …).

Three hard boundaries, each with its own model layer and its own question — no layer answers a question that belongs to another:

```
StorageItem            "What actually exists on this server?"        (discovery — never judges)
     │
     ▼
Classification         "What kind of data is this, and how sure       (data_nature + tier —
                        are we?"                                       the core IP)
     │
     ▼
BackupPlanItem          "What should we actually do with it, and       (policy + reason —
                        why?"                                          computed, not a separate model)
```

`Classification.data_nature` (`PERSISTENT` / `REGENERATABLE` / `DERIVED` / `NOT_BACKABLE` / `UNRESOLVED`) is orthogonal to `Classification.tier` (`EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN`) — see `classification-model.md` §0 for why both fields are needed, why neither collapses into the other, and why the two enums intentionally don't share a name for their "no signal" value. `DiskLayoutAdvisory` keeps `proxmox_guest_type` (`vm` | `lxc`) as its own field rather than folding Proxmox specifics into a generic `type`/`severity` shape, because `verification-model.md` §3's restore-safety check branches on exactly that field.

### `DiskLayoutAdvisory` fields

The Recovery Score's restore-safety component (`verification-model.md` §3) needs two things from this model at scoring time: whether an escalated advisory exists for the host at all (gates whether that scoring row applies), and the pass/fail of the most recent restore-safety check run against it. Both need persisted state, not just the generated script:

```
DiskLayoutAdvisory
├── storage_item_id
├── proxmox_guest_type                    (vm | lxc — mirrors the host fact, kept on the
│                                           advisory itself so historical advisories remain
│                                           correct even if a host's guest type is ever re-scanned)
├── status                                 (DETECTED | SCRIPT_GENERATED | USER_CONFIRMED_RUN
│                                           | RESTORE_VERIFIED | STALE)
├── script_content                         (legacy — no longer written by new generations)
├── host_script_content                    (Step 1: run on the Proxmox host / PVE)
├── guest_script_content                   (Step 2: run inside the VM/LXC)
├── generated_at
├── host_confirmed_at                      (host script confirmed run; gates guest step)
├── confirmed_run_at                       (guest script confirmed run)
└── last_restore_safety_result_id          (FK → VerificationRun outcome)
```

`status` tracks the advisory through its lifecycle: flagged by the classification escalation check (§4 in `classification-model.md`) → script generated → user has told the product they ran it → a subsequent verified restore has actually exercised and confirmed the restore-safety procedure against it. `STALE` is set on a re-scan when the item no longer meets the escalation condition — its classification changed, the host is no longer a Proxmox guest, or the path no longer sits on the included disk — and the advisory needs re-review before it can be trusted again. A later re-scan that finds the item escalated again reopens the advisory at `DETECTED` (stored scripts and confirmation timestamps are kept). `last_restore_safety_result_id` is what `verification-model.md` §3 reads directly rather than re-deriving pass/fail from a raw verification log.