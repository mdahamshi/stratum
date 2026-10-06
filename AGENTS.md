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

**For codebase questions, the knowledge graph is the first stop** — `graphify query "<question>"`
returns a scoped subgraph instead of a raw grep (see §graphify at the end of this file).
Prefer it over reading files blindly.

**Read the relevant doc before touching code in that area.** If a task seems to require
a design decision not covered in `docs/`, stop and ask rather than inventing one — these
docs are the product's actual IP and inconsistency between code and spec is the main risk
on a solo project like this.

## Orchestration

This repo is driven by foreman; run state lives in `.foreman/state.json`. Quality gates
(pint, phpstan, pest) are defined in `.foreman/gates.json` and executed by the foreman
worker runner. Task specs live in `.foreman/specs/`. The master protocol canon is
`~/git/foreman-2/agent/master.md`; no agent in this repo improvises the orchestration protocol.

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

## Testing & quality gates

The three gates (pint, phpstan, pest) are defined in `.foreman/gates.json` and executed
by the foreman worker runner. Machine-specific gate-binary rules and the domain-testing
requirements live in `.ai/rules/general.md`; per-path code conventions (Livewire, Form
Requests, enums, services, queues, factories) live in `.ai/rules/laravel.md`, loaded by
glob.

## Agent skills

### Issue tracker

Gitea issues at `https://git.l` (repo `mdahamshi/stratum`), via REST API token or `tea` CLI; new tickets fall back to `.scratch/` while the git.l API returns 503. See `docs/agents/issue-tracker.md`.

### Triage labels

Default five canonical `mattpocock/skills` labels, names unchanged. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context; `CONTEXT.md` + `docs/adr/` created lazily. Stratum's frozen spec lives in `docs/` (architecture, classification-model, backup-model, verification-model); read the relevant one before touching code. See `docs/agents/domain.md`.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, use the installed graphify skill or instructions before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- **Committed vs. ignored.** Cache keys can embed absolute paths or local machine state, so
  they are non-portable and only bloat the repo:
  - **Commit** — `graph.json`, `GRAPH_REPORT.md`, `graph.html`, `.graphify_labels.json`: the
    shared source of truth other contributors and CI read without regenerating LLM output.
  - **Ignore** (`.gitignore`d) — `graphify-out/cache/` (content-hash AST + semantic caches),
    `manifest.json` (incremental-detection cache), `cost.json` (local cost logs),
    `.graphify_python` / `.graphify_root` (machine paths), `.graphify_labels.json.sig`,
    `.graphify_chunklist_*.json`, and date-stamped backup dirs.
- The regenerated committed artifacts ship in their **own `chore(graphify)` commit** —
  never mixed into a code change, so code diffs stay reviewable.
