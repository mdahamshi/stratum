# Docs index

Read the relevant doc *before* touching code in that area — these six files are the
product's actual IP, namely the six frozen spec docs (`architecture.md`, `classification-model.md`, `backup-model.md`, `verification-model.md`, `roadmap.md`, `ui-foundations.md`), and code drifting from spec is the main risk on a solo build. The remaining index entries are derived or brand material.

| Doc | One-line purpose | Read before touching... |
|---|---|---|
| [`architecture.md`](./architecture.md) | Frozen domain model, `ServerExecutor` execution abstraction, host connection/discovery flow, non-goals | Anything crossing model boundaries, host connection code, `ServerExecutor`/`SshServerExecutor`, adding or renaming a top-level model |
| [`classification-model.md`](./classification-model.md) | The core IP — `data_nature`/`tier` split, rule resolution order, curated rule table, user corrections | The classification engine, `config/classification_rules.php`, `UserClassificationCorrection`, anything that reads or sets `data_nature` or `tier` |
| [`backup-model.md`](./backup-model.md) | Policy resolution as a pure function of `(data_nature, tier)`, `BackupPlanItem` provenance, plan diffing | Backup planner, `BackupPlan`/`BackupPlanItem`, restic wrapping, Disk Layout Advisor's relationship to backup |
| [`verification-model.md`](./verification-model.md) | Recovery Score formula, staleness cap, unknown-data penalty, Proxmox restore-safety check | Verified restore, `RecoveryScoreCalculator`, `DiskLayoutAdvisory` scoring, anything touching `VerificationRun` |
| [`roadmap.md`](./roadmap.md) | Phase-by-phase build order, deliberately-deferred backlog, pricing/GTM | Deciding what to build next, or whether something (agent, RBAC, K8s, live Proxmox API) is in scope yet |
| [`ui-foundations.md`](./ui-foundations.md) | Component library choice (Flux), color/enum badge conventions, layout patterns, reusable domain components | Any Livewire component, any screen/view, any UI-related checklist item in any phase |
| [`storvanta-site-identity.md`](./storvanta-site-identity.md) | Brand identity: palette, logo, voice, product tokens — NON-FROZEN, marketing-facing | any UI/theme/brand-color work or website/doc-site work |
| [`storvanta-website-copy.md`](./storvanta-website-copy.md) | Launch-scoped website copy — not identity, not spec | any guest-facing landing/site copy work |
| [`reference/models-and-relations.md`](./reference/models-and-relations.md) | Model-layer reference: 28 models + 1 concern trait, 32 enums with exact cases, every migration-level FK with ON DELETE, CHECK-constrained columns, lifecycle state machines, invariants with file:line enforcers, open spec drift | Models, migrations, enums, policies, FK/plan/restore behavior |

- **User-facing docs site:** `site/` - VitePress; run `npm run docs:dev` inside `site/` (production build: `npm run docs:build`).

If a task needs a design decision none of these cover, stop and ask rather than inventing
one — see `AGENTS.md` at the repo root for the coding rules derived from these docs.