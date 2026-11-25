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
   (`PERSISTENT` / `REGENERATABLE` / `DERIVED` / `NOT_BACKABLE` / `UNRESOLVED`) answers *what* the data is.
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

11. **Root-written host trees: prepare boundaries, preserve data ownership, remove via a root container.** Any tree a root container writes (restic restores/backups) has SSH-user-writable boundary directories and snapshot-owned data. Prepare boundaries with the shared `RootTree` service (`mkdir -p` + non-recursive `chown` through a root container); never `chown` recursively, never run restic as the SSH user, and move or remove root-written trees through `RootTree`. The service owns the protocol. This covers backup, restore, and verification trees.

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

The three gates (pint, phpstan, pest) run on every task; machine-specific gate-binary rules and the domain-testing requirements live in `.ai/rules/general.md`; per-path code conventions (Livewire, Form Requests, enums, services, queues, factories) live in `.ai/rules/laravel.md`, loaded by glob.

## Documentation site

`site/` is the user-facing documentation (VitePress). Spec docs in `docs/` stay frozen -
they are summarized or linked there, never copied (duplicated docs drift).

- A task that changes anything the site documents (flows, buttons, defaults, schedules,
  queues, new user-visible features) updates the affected `site/` pages in the same task -
  behavior and its claim sites are one change.
- Every user-facing claim on a site page carries file:line evidence verified against live
  code; unsure -> TODO callout, never a guess.
- If an affected page is still a `Draft` stub, update its callout to name the new
  verification need - never force-write stub content.

In-app welcome tour claim site: resources/views/pages/onboarding/⚡welcome-tour.blade.php is a claim site like site/ - a task that changes any flow, section name, default, or docs-page path the tour describes updates the affected slide in the same task. The tour's five docs links are enforced by tests/Feature/Onboarding/WelcomeTourLinksTest.php: a renamed site page or heading fails the pest gate until the tour slide is updated.

## Site identity & UI branding
Brand decisions are settled - do not re-litigate. Interactive elements are Access Blue (#2563EB light / #60A5FA dark, dark variant always paired), teal is never interactive, Instrument Sans via Bunny, logo/favicon reused. Per-path rules live in `.ai/rules/branding.md`; recurring idioms are pinned by class-level pest tests.

## Agent skills

### Skill tree

`skills/` is the only tracked copy of the agent-skill tree. `.agents/skills` is a local gitignored symlink to it — restore after a fresh clone with `mkdir .agents && ln -s ../skills .agents/skills`. The `.pi/` and `.agents/` mirrors are tool-local state, ignored in `.gitignore`; they stay untracked.

### Issue tracker

GitHub Issues at `https://github.com/mdahamshi/stratum/issues` via the `gh` CLI. See `docs/agents/issue-tracker.md`.

### Triage labels

Default five canonical `mattpocock/skills` labels, names unchanged. See `docs/agents/triage-labels.md`.

### Agent skills pointer

- **Deploy runbook**: `docs/agents/deploy-runbook.md` — human-gate promote, migrate, rollback, operator secrets, what-runs-where.

### Domain docs

Single-context; `CONTEXT.md` + `docs/adr/` created lazily. Stratum's frozen spec lives in `docs/` (architecture, classification-model, backup-model, verification-model); read the relevant one before touching code. See `docs/agents/domain.md`.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, use the installed graphify skill or instructions before doing anything else.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.
