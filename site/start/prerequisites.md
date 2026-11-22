# Prerequisites

Everything below is verified against the live code or `docs/roadmap.md`'s Deployment topology section — nothing here is aspirational.

## Control plane (the machine Storvanta runs on)

| Prerequisite | What it's for | Where it's verified |
|---|---|---|
| PHP 8.5 + Composer dependencies | The application itself | `docs/architecture.md:3` stack; `composer.json` |
| PostgreSQL | Main database (sessions, cache, queue, all models) | `.env.example:27` (`DB_CONNECTION=pgsql`); roadmap Deployment topology: "PostgreSQL — PaaS-managed service; `DB_CONNECTION` points at it" (`docs/roadmap.md:321`) |
| Redis | Horizon metadata, queue backing, sessions | `.env.example:46` (`QUEUE_CONNECTION=redis`), `REDIS_HOST`/`REDIS_PORT` (:60-62); roadmap: "Redis — PaaS-managed service … Backs Horizon, sessions, and the queue" (`docs/roadmap.md:322-324`) |
| Horizon worker (`php artisan horizon`) | Consumes every queue: default, discovery, backup, restore, cleanup, verification | `config/horizon.php:197-275`; roadmap: "It is the only process that consumes the queue" (`docs/roadmap.md:327`) |
| Scheduler (`php artisan schedule:work`, or cron `schedule:run`) | Nightly backup schedules (`CreateBackupJob`, daily) and retention cleanup (`CleanupOldBackupsJob`, 03:30) | `docs/backup-model.md:3.1-3.2`; roadmap Deployment topology (`docs/roadmap.md:328-329`) |
| restic binary | Backup/restore engine runs as an ephemeral container | `Dockerfile:41` (`restic/restic:0.19.1` copied into the runtime image); `.env.example:89` (`BACKUP_RESTIC_IMAGE`) |

**Dev shape:** local Redis container on `:6379`, a manual `php artisan horizon` terminal, and the scheduler — same topology as prod minus the PaaS (`docs/roadmap.md:331-332`). A local `.env` mirrors `.env.example` with `REDIS_HOST=127.0.0.1`, `DB_HOST=127.0.0.1`.

::: warning
No worker, no scan. Discovery and backup jobs sit in Redis until a Horizon worker picks them up, so a fresh checkout with `php artisan horizon` not running will show servers stuck in `CONNECTING`. That is expected, not a bug (`docs/roadmap.md:333-334`; `.env.example:58-59`).
:::

## Target host (each server you add)

| Prerequisite | Why | Where it's verified |
|---|---|---|
| Non-root SSH user with `docker` group membership | Connections never use root by default; docker group gives daemon-socket access (`docker ps`, `inspect`) | `AGENTS.md` rule 3 (`AGENTS.md:49-52`) |
| Your public key in `~/.ssh/authorized_keys` | The app authenticates with the user's keypair (Ed25519, generated on the Settings → SSH Keys page) | `resources/views/pages/settings/⚡ssh-keys.blade.php:200-201` |
| `uname`, `docker version`, `docker info`, `df`, `lsblk`, `findmnt` available over SSH | The connection probe gathers OS, kernel, Docker version, and disk layout in one session | `docs/architecture.md:37-38` |
| Read-only access to `/sys/class/dmi/id/sys_vendor` and `/run/systemd/container` | Proxmox guest detection (VM vs LXC), no sudo required | `docs/architecture.md:60-61` |
| A narrowly scoped sudoers rule (optional) | Only for commands that need elevation (e.g. `lsblk` variants); never a blanket root session | `AGENTS.md:50-52` |

**What the probe does not need:** root login, `jq`, Python, or Go on the target. Remote commands return raw POSIX/coreutils output, parsed on the Laravel side (`AGENTS.md:44-47`, `docs/architecture.md:29`).

## Out of scope (deliberately deferred)

- Teams / RBAC / SSO — not in v1 (`AGENTS.md:93`)
- Go agent — SSH only until latency is proven (`AGENTS.md:92`)
- Kubernetes support — a different domain (`AGENTS.md:95`)
- Managed/hosted control plane — deferred (`AGENTS.md:97`)

::: tip Next
[Install →](/start/install)
:::
