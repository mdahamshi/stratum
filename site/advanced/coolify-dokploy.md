# Coolify / Dokploy notes

> This page documents **only what the repo currently supports**. Phase 15 (`docs/roadmap.md:284-291`) adds *detection* of Coolify/Dokploy on a host for better classification signals — it is explicitly **"nothing about deployment itself."** The repo ships Docker Compose, not a Coolify marketplace install or a managed control plane (both are out of scope, `AGENTS.md` lines 96–97).

## What Storvanta knows about Coolify/Dokploy today

**Nothing.** As of this codebase state, there is **no detector class** for Coolify or Dokploy in `app/`. Searching the codebase for `Coolify` or `Dokploy` returns only documentation references and one verification-side remark — no discovery, classification, or integration code exists.

Verification-side reference (`app/Services/Verification/RestoreTestRunner.php:446`):
> The compose source is not on disk at backup time (for example Coolify Docker-Compose resource deployments keep it in Coolify's database) — verify this unit by deploying it with its compose files present on disk, or exclude it from verification.

This is a **restore-time observation**, not a detection capability. It reflects that Coolify Docker-Compose resources store their compose definition in Coolify's database, not on the host filesystem, so Storvanta's compose-file capture (via `docker inspect` labels) finds nothing to stage.

## What Phase 15 (Month 4) intends

Per `docs/roadmap.md:284-291`:

```
Detect Coolify/Dokploy on the host
→ read its application/container metadata for better classification signals
→ nothing about deployment itself
```

Positioning: "backup intelligence for Docker, however you deploy it" — bigger market than "switch off Coolify."

The detector would:
- Identify that a host runs Coolify or Dokploy (likely via process list, listening ports, or known container labels).
- Read the orchestrator's metadata (API or database) to enrich classification — e.g., map Coolify "resources" to Storvanta `Application`/`StorageItem` with better app identity.
- **Not** manage deployments, migrations, or stack lifecycle. Orchestrator-managed stacks default to data-only migration delivery and can opt in to deploy (`docs/backup-model.md` §6.1, `docs/adr/0005-one-click-migration-deploy.md:12`).

## Current behavior for Coolify/Dokploy-deployed stacks

| Aspect | Current Storvanta behavior |
|---|---|
| **Discovery** | Sees containers/volumes normally via `docker inspect`. Compose labels (`com.docker.compose.project`, etc.) may be absent or minimal — Coolify often uses its own labels. |
| **Classification** | Falls back to generic heuristics (LIKELY/UNKNOWN) unless the app is in the curated rule table (Jellyfin, Immich, Postgres, etc. — `classification-model.md` §2.2). |
| **Compose file capture** | **Fails** for Coolify Docker-Compose resources (compose source lives in Coolify's DB, not on disk). `Backup.manifest.compose_files` entry status = `failed` with reason. |
| **Verified restore** | Unit recorded `unverifiable` when compose capture failed (`verification-model.md` §1, lines 61–62; `RestoreTestRunner.php:446`). Remedy: provide compose files on disk, or exclude from verification. |
| **Migration helper** | Data-only delivery by default for orchestrator-managed stacks (`backup-model.md` §6, `adr/0005`). Opt-in deploy available but requires compose files on disk at backup time. |

## What "detection" would change (when implemented)

| Without detection | With detection (Phase 15) |
|---|---|
| Containers classified by image slug + heuristic patterns only. | Orchestrator metadata (resource name, type, environment) enriches `Application` identity → more CONFIDENT matches. |
| Compose files missing → unverifiable restores. | Compose source read from orchestrator API/DB → staged at backup → verifiable restores. |
| No link between Storvanta `Application` and Coolify resource. | Cross-reference for UI: "This StorageItem belongs to Coolify resource `jellyfin`." |
| Migration deploy requires manual compose files. | Migration can pull compose from orchestrator at backup time (opt-in). |

## What will NOT be in v1 (even after detection)

Per `AGENTS.md` "Things explicitly out of scope" and `docs/roadmap.md` "Deliberately deferred":

- **No Coolify marketplace install** — the repo ships Docker Compose.
- **No managed/hosted control plane** — Storvanta is self-hosted.
- **No deployment management** — Coolify/Dokploy manage their own deployments (`adr/0005` M1–M5, alternatives table row 1).
- **No live Proxmox API integration** — Disk Layout Advisor remains generate + document only.
- **No agent** — SSH-only until latency is a proven bottleneck.

## Verification

Before claiming "Coolify detection works," confirm against live code:

```bash
grep -r "Coolify\|Dokploy" app/ --include="*.php"
# Should return zero detector classes (only the RestoreTestRunner.php remark)
```

See also: [`docs/roadmap.md`](https://github.com/mdahamshi/stratum/blob/main/docs/roadmap.md) Phase 15 (lines 284–291); [`docs/backup-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/backup-model.md) §6; [`docs/verification-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/verification-model.md) §1; [`docs/adr/0005-one-click-migration-deploy.md`](https://github.com/mdahamshi/stratum/blob/main/docs/adr/0005-one-click-migration-deploy.md); [`site/start/install.md`](../start/install.md#what-is-not-finished-here).