# Servers & discovery

Adding a server saves its connection details, verifies SSH access, then scans the host in the background to discover storage and build an initial classification/plan. All host interaction runs through `ServerExecutor` and remote command output is parsed on the Laravel side — never by shipping `jq`, Python, or Go scripts to the host ([AGENTS.md:41-47](https://git.l/mdahamshi/stratum/src/branch/main/AGENTS.md#L41-L47), [docs/architecture.md:20-23,40-42](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md#L20-L23)).

## Add a server

Open **Servers → Add Server** (route `servers.create`, `routes/web.php:14`; UI label/button and page heading `resources/views/pages/servers/⚡index.blade.php:43-46,59-62`, `resources/views/pages/servers/⚡create.blade.php:243-249`).

Provide:

- **Name** and **Hostname** (`resources/views/pages/servers/⚡create.blade.php:252-254`)
- **SSH Port** (defaults to `22`) and **SSH User** (`resources/views/pages/servers/⚡create.blade.php:33,256-259`)
- **SSH Key** — one of your active keys; if you have only one active key it is preselected (`resources/views/pages/servers/⚡create.blade.php:73-79,261-269`)
- Optional **Preferred Backup Destination** for scheduled backups (`resources/views/pages/servers/⚡create.blade.php:284-297`)

Click **Connect & Save** (`resources/views/pages/servers/⚡create.blade.php:308-310`, action `save()` at `:190`).

## Pre-save connectivity check

Before a server row is persisted, Stratum builds a transient `Server` from the form values and runs a benign connectivity check: `HostConnectionTester::test()` executes `true` over `ServerExecutor` and maps connection, authentication, timeout, and host-key-mismatch failures to distinct messages (`resources/views/pages/servers/⚡create.blade.php:201-212`; `app/Services/HostConnectionTester.php:36-55`). If the check fails, nothing is saved and the error is shown (`resources/views/pages/servers/⚡create.blade.php:208-212`).

## Background scan and pipeline order

On a successful check, Stratum creates the server owned by the current user with status `CONNECTING`, dispatches `ServerDiscoveryJob`, records a `server.create` audit event, and redirects to the server page while the scan runs in the background (`resources/views/pages/servers/⚡create.blade.php:220-238`; `app/Enums/ServerConnectionStatus.php:7-8,16-18,35-41`).

`ServerDiscoveryJob` runs on the `redis-long` connection/`discovery` queue with a long scan window (`app/Jobs/ServerDiscoveryJob.php:71-96`). The scan progresses in this order:

1. Pin `CONNECTING` and clear `last_scan_error` (`app/Jobs/ServerDiscoveryJob.php:114-117`)
2. Run the connection probe (`app/Jobs/ServerDiscoveryJob.php:119`)
3. Pin `DISCOVERING` (`app/Jobs/ServerDiscoveryJob.php:121`)
4. Run storage discovery (`app/Jobs/ServerDiscoveryJob.php:123`)
5. Run classification (`app/Jobs/ServerDiscoveryJob.php:126`)
6. Build the backup plan when any items were classified (`app/Jobs/ServerDiscoveryJob.php:133-135`)

On success the server becomes `CONNECTED`; scan failures persist `FAILED` (or `HOST_KEY_MISMATCH` for a changed host key) with a human-readable `last_scan_error`, and the job always attempts to disconnect the executor session (`app/Jobs/ServerDiscoveryJob.php:145-180,244-256`; `app/Enums/ServerConnectionStatus.php:22-30`).

## What discovery collects

The connection probe runs host-fact commands (`uname -a`, `docker version --format '&#123;&#123;json .&#125;&#125;'`, `docker info --format '&#123;&#123;json .&#125;&#125;'`, `df -h`, `lsblk -J`, `findmnt -J`, plus Proxmox guest-detection signals) through `ServerExecutor` in one cached session, parses results in PHP, and upserts a `HostFact` for the server (`app/Services/ConnectionProbe.php:18-28,36,42,46-77`; [docs/architecture.md:31-38](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md#L31-L38)).

Storage discovery records what exists (containers, mounts, sizes/signals, backup-policy declarations, and file-type facts) without applying classification judgments; the classification engine and plan builder consume those facts in later pipeline steps (`app/Services/StorageDiscoveryService.php:35-87`; [docs/architecture.md:31-42,65-84](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md#L31-L42)). For the full command-level behavior and sizing rules, see the frozen spec docs below.

## Next step

Review what the engine found on [Classification review](./classification-review.md). Paths that remain unresolved must be addressed before a plan can be finalized (see [Why UNKNOWN blocks finalization](../concepts/why-unknown-blocks-finalization.md)).

## See also

- [SSH keys](./ssh-keys.md) — generate and deploy the key used by the server
- [Host connection & discovery flow](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md#L31) — architecture/spec (frozen)
- [Phase 1 — host connection & discovery](https://git.l/mdahamshi/stratum/src/branch/main/docs/build-order/phase-1-host-connection-discovery.md) — build-order details (frozen)
- [Classification review](./classification-review.md)
