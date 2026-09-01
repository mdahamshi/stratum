# AGENTS.md

Instructions for AI coding agents (opencode, Claude Code, etc.) working on this repo.

## What this is

A storage-aware backup and recovery SaaS. It classifies Docker volumes and Proxmox VM/LXC
disks *before* backup (so restic/vzdump/PBS never see disposable data), and verifies
restores with a Recovery Score. Full spec lives in `docs/`:

```
docs/architecture.md            frozen domain model, execution abstraction, non-goals
docs/classification-model.md    the core IP — tiers, data_nature, rule resolution order
docs/backup-model.md            policy resolution, plan diffing
docs/verification-model.md      Recovery Score formula
docs/roadmap.md                 phase-by-phase build order
```

**Read the relevant doc before touching code in that area.** If a task seems to require
a design decision not covered in `docs/`, stop and ask rather than inventing one — these
docs are the product's actual IP and inconsistency between code and spec is the main risk
on a solo project like this.

## Stack

PHP 8.5 / Laravel 13 / Livewire 4 / Tailwind / PostgreSQL / Redis / Horizon / Pest /
Larastan / Pint. No frontend framework beyond Livewire + Tailwind — don't introduce Vue,
React, Inertia, or a JS build step unless explicitly asked.

## Non-negotiable architectural rules

These come directly from `docs/architecture.md` and `docs/classification-model.md`.
Violating them isn't a style issue — it breaks the domain model.

1. **All host interaction goes through `ServerExecutor`.** Never shell out to SSH
   directly from a controller, job, or service. Every discovery/classification/backup/
   restore/verification code path calls `ServerExecutor::execute()`. `SshServerExecutor`
   is the only v1 implementation — do not scaffold an agent-based executor speculatively.

2. **Parse on the Laravel side, never on the remote host.** Remote commands return raw
   plain-text POSIX/coreutils output (or `--format '{{json .}}'` for Docker). Never write
   or ship a script that requires `jq`, Python, or Go on the target host — availability
   isn't guaranteed there.

3. **Never SSH as root by default.** Connections use a dedicated non-root user with
   `docker` group membership. Any command needing elevated privilege (`lsblk`,
   `dmidecode` variants) goes through a narrowly scoped sudoers rule, never a blanket
   root session.

4. **`data_nature` and `tier` are separate fields, never merged.** `data_nature`
   (`PERSISTENT` / `REGENERATABLE` / `DERIVED` / `UNRESOLVED`) answers *what* the data is.
   `tier` (`EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN`) answers *how sure* the engine
   is. Don't add a shortcut enum that collapses these, and don't rename either back to a
   shared "UNKNOWN" — that collision was deliberately resolved (see `classification-model.md` §0.1).

5. **A confidence number never changes behavior.** It's a display detail inside a tier.
   Only an actual rule match promotes a tier. Don't write logic that branches on the raw
   confidence percentage instead of the tier enum.

6. **Backup policy is a pure function, not a persisted entity.** `policy` on
   `BackupPlanItem` is computed from `(data_nature, tier)` at plan-build time
   (`backup-model.md` §1). Do not create a standalone `BackupRecommendation` model or
   cache the policy anywhere it could drift from the classification it was derived from.

7. **UNKNOWN paths block plan finalization. REGENERATABLE paths don't.** A scheduled
   backup must never silently start excluding or including data no rule has confirmed.
   Don't "fix" a blocked plan by defaulting UNKNOWN to include or exclude.

8. **Curated classification rules live in `config/classification_rules.php`, in-repo,
   version-controlled.** Never build an external rules repo, YAML schema, or community
   PR pipeline for this — explicitly deferred. User-specific corrections are a *separate*
   model, `UserClassificationCorrection`, not an extension of the curated rule table
   (`classification-model.md` §3.1) — don't merge these two concepts.

9. **Restores are never in-place.** Restore always lands in a fresh location alongside
   the original. Don't write a restore path that overwrites live data, even behind a
   confirmation flag.

10. **Disk Layout Advisor output is a reviewable script, never an auto-executed action.**
    Don't wire up live Proxmox API execution — v1 scope is generate + document only.

## Things explicitly out of scope — don't build these unprompted

From `roadmap.md` "Deliberately deferred":

- A Go agent (`AgentServerExecutor`) — SSH only until latency is a *proven* bottleneck
- Community/crowdsourced classification rules
- Teams / RBAC / SSO
- Kubernetes support
- Live Proxmox API integration for disk creation/migration
- A managed/hosted control plane

If a task seems to require one of these, flag it instead of implementing it.

## Laravel/Livewire conventions

- **Livewire 4 syntax only** (`#[Computed]`, `wire:model.live`, etc.) — not Livewire 2 patterns.
- **Form Requests for validation**, not inline `$request->validate()` in controllers, for
  anything beyond a trivial single-field check.
- **Enums for `data_nature`, `tier`, `policy`, `status` fields** — native PHP 8.1+ backed
  enums, not string constants or magic strings.
- **Services over fat models.** Classification, backup planning, and verification logic
  belong in dedicated service classes (`ClassificationEngine`, `BackupPolicyResolver`,
  `RecoveryScoreCalculator`, etc.), not piled into Eloquent model methods.
- **Jobs go through Horizon queues**, not `dispatchSync` outside of tests — backup,
  discovery, and verification runs are inherently long-running.
- **Factories + seeders for every model** added to the domain, so classification/backup
  scenarios are testable without a live SSH connection.

## Testing & quality gates

Run before considering any task done:

```bash
./vendor/bin/pint              # code style — fix, don't just report
./vendor/bin/phpstan analyse   # Larastan — must pass at configured level, no baseline growth
./vendor/bin/pest              # tests — new logic needs new tests, not just green CI
```

- **Classification and policy-resolution logic needs unit tests with concrete fixtures**
  (e.g. "Jellyfin `/cache/transcodes` path → `DERIVED` + `CONFIDENT` → `EXCLUDE`"), not
  just happy-path integration tests. The tier/data_nature matrix in
  `classification-model.md` and `backup-model.md` should be directly testable table-by-table.
- **Recovery Score math needs a test for each component and each modifier** (staleness
  cap, unknown-data penalty) independently, plus the two worked examples in
  `verification-model.md` §5 as regression tests.
- Don't mock `ServerExecutor` responses with made-up output — base fixtures on real
  `docker inspect` / `lsblk` / `findmnt` output shapes.

## Commit / PR hygiene

- Small, single-concern commits. This is a solo project but history is how design
  decisions get traced back later.
- If a change touches something documented in `docs/`, update the doc in the same PR —
  don't let code and spec drift.
- Flag (don't silently resolve) any place where implementation reveals the domain model
  in `docs/architecture.md` needs to change. That file is described as "frozen for Phase 0"
  for a reason — changes there should be deliberate, not incidental.
