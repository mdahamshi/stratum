# Domain Docs

How the engineering skills should consume this repo's domain documentation when exploring the codebase.

## Before exploring, read these

- **`CONTEXT.md`** at the repo root, or
- **`CONTEXT-MAP.md`** at the repo root if it exists: it points at one `CONTEXT.md` per context. Read each one relevant to the topic.
- **`docs/adr/`**: read ADRs that touch the area you're about to work in. In multi-context repos, also check `src/<context>/docs/adr/` for context-scoped decisions.

If any of these files don't exist, **proceed silently**. Don't flag their absence; don't suggest creating them upfront. The `/domain-modeling` skill (reached via `/grill-with-docs` and `/improve-codebase-architecture`) creates them lazily when terms or decisions actually get resolved.

## This repo's frozen spec

Stratum's domain is specified (not derived) in these files at `docs/` — read the relevant one
before touching code in that area (AGENTS.md rule):

- `docs/architecture.md` — frozen domain model, execution abstraction, non-goals
- `docs/classification-model.md` — tiers, `data_nature`, rule resolution order
- `docs/backup-model.md` — policy resolution, plan diffing
- `docs/verification-model.md` — Recovery Score formula
- `docs/roadmap.md` — phased build order
- `docs/build-order/phase-7.5-gap-fill.md` — gap-fill round history (live index: `docs/build-order.md`)

`CONTEXT.md` / `docs/adr/` will be created lazily by `/domain-modeling` when terms or
decisions actually get resolved; don't create them upfront.

## File structure

Single-context repo (most repos):

```
/
├── CONTEXT.md
├── docs/adr/
│   ├── 0001-event-sourced-orders.md
│   └── 0002-postgres-for-write-model.md
└── src/
```

Multi-context repo (presence of `CONTEXT-MAP.md` at the root):

```
/
├── CONTEXT-MAP.md
├── docs/adr/                          ← system-wide decisions
└── src/
    ├── ordering/
    │   ├── CONTEXT.md
    │   └── docs/adr/                  ← context-specific decisions
    └── billing/
        ├── CONTEXT.md
        └── docs/adr/
```

## Use the glossary's vocabulary

When your output names a domain concept (in an issue title, a refactor proposal, a hypothesis, a test name), use the term as defined in `CONTEXT.md`. Don't drift to synonyms the glossary explicitly avoids.

If the concept you need isn't in the glossary yet, that's a signal: either you're inventing language the project doesn't use (reconsider) or there's a real gap (note it for `/domain-modeling`).

## Flag ADR conflicts

If your output contradicts an existing ADR, surface it explicitly rather than silently overriding:

> _Contradicts ADR-0007 (event-sourced orders), but worth reopening because…_

## Check AGENTS.md rules before proposing changes

`AGENTS.md` carries non-negotiable architectural rules (ServerExecutor abstraction, parse-on-Laravel,
no root SSH, `data_nature`/`tier` separation, pure-function policy, UNKNOWN-blocks-plan, curated rules
in `config/classification_rules.php`, no in-place restores, advisor-output-is-reviewable). Anything
you propose that collides with those is a spec change, not a code change — flag it explicitly.