# Architecture

## Stack

PHP 8.4 / Laravel 12 / Livewire 3 / Tailwind / PostgreSQL / Redis / Horizon / Pest / Larastan / Pint.

## Execution abstraction

All host interaction goes through one interface so SSH can be swapped for an agent later without touching any calling code:

```php
interface ServerExecutor {
    public function execute(Server $server, string $command): CommandResult;
}
```

- v1 implementation: `SshServerExecutor`.
- `AgentServerExecutor` only gets built once continuous monitoring or SSH latency is a proven, not hypothetical, problem (deferred — see roadmap Phase 13 note).
- Every phase below (discovery, classification signal-gathering, backup, restore, verification) calls `ServerExecutor::execute()` — none of them know or care whether it's SSH or an agent underneath.

## Host connection & discovery flow (Phases 2–3)

```
Add Server (name, hostname, port, user, key)
        │
        ▼
Connection probe:  uname, docker version, docker info, df, lsblk, findmnt
        │
        ▼
Host fact table:  OS, kernel, Docker version, disk layout
        │
        ▼
Storage discovery:  docker inspect (mounts) → du (sizes) → find/stat (signals)
        │
        ▼
Classification engine (see classification-model.md)
```

### Where Proxmox detection fits (Phase 4.5 dependency)

Proxmox-guest detection is a **host-level fact**, gathered once during the initial connection probe alongside `uname`/`docker version` — not a per-classification-run check. It belongs in the same fact table as OS and kernel version:

```
Connection probe adds:
  dmidecode -s system-manufacturer  (or /proc/... signature)
  → host.is_proxmox_guest: bool
  → host.proxmox_guest_type: vm | lxc | null
```

This runs once per host (cached, re-checked only on manual re-scan), because it doesn't change between backups. The classification engine reads this fact — it never re-derives it — when deciding whether a CACHE-classified path needs to be escalated to the Disk Layout Advisor (see `classification-model.md` §4.3).

`proxmox_guest_type` is stored separately from the boolean because VM vs. LXC diverge later: the excluded-disk restore procedure is not the same for both (LXC mount points can be wiped on restore in a way plain VM disks aren't), and `verification-model.md`'s restore-safety check branches on this field.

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
