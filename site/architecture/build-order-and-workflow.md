# Build-order task log & agent workflow

`docs/build-order.md` is Storvanta's accepted-work ledger. It has two parts:

1. **Phase index** (`docs/build-order.md:16-40`) — a table of the numbered phases, their
   files, and their statuses (done / in progress / pending).
2. **Task log** (`docs/build-order.md:52+`) — dated entries of accepted work, each with
   date, task id, title, and commit hash.

This page links to the ledger; it does not copy its per-task detail.

## Phase index (verified against `docs/build-order.md` at the time of writing)

The table lists 21 numbered phases — -1 (repo analysis) through 19, with 7.5 as the
gap-fill half-step — plus an "Explicitly not a session" row (`docs/build-order.md:16-40`).

| Phase range | Status |
|---|---|
| -1 through 8 | done |
| 9 — Demo asset | in progress |
| 10 through 14 | done |
| 15 — CI/CD & deployment | pending, blocked by 14 |
| 16 through 18 | done |
| 19 — Restore file browser + selective restore | in progress |
| Explicitly not a session | — (not a session) |

Phase 14's done status carries the note that audits 14a/14b/14c landed with P14C-5/P14C-3
and C2/C5 abandoned by user decision 2026-10-09 (`docs/build-order.md:34`).

Legacy `§N.M` references in frozen prose resolve through this table — section N now lives
in the correspondingly numbered phase file (`docs/build-order.md:45-48`).

## Session workflow

Every session starts the same way: read `AGENTS.md`, then `docs/README.md`, then
whichever docs the task points to (`docs/build-order.md:7-8`). One phase (or sub-item)
per session — a session must not run past its scope. When work lands,
`docs/build-order.md` is updated in the same commit as the code, same as any other doc in
`docs/` (`docs/build-order.md:8`).

## Agent mechanics

- **Report-first.** `.foreman-report.md` is written immediately with `## Red-first`,
  `## Claims`, `## Build`, `## Worktree status`; no section may stay a placeholder, and a
  session ending with an unwritten or placeholder-filled report is a failed run.
- **Gates before done.** Pint, PHPStan, and Pest run on every task
  (`.ai/rules/general.md:21`); the documentation gate
  (`cd site && npm ci --no-audit --no-fund && npm run docs:build`, `.foreman/gates.json:2`) runs when a change touches
  anything the site documents.
- **Worktree freeze.** Foreman worker worktrees are created at the first run's commit and
  reused by retries; commits on main after that do not reach a retrying worker — merge
  main into the task worktree before retrying (`.ai/rules/general.md:87`).
- **Gate names must pre-exist.** Gate names referenced in a task spec must exist in
  `.foreman/gates.json` before dispatch (`.ai/rules/general.md:88`). The file currently
  defines `pint`, `phpstan`, `pest`, `docs_build`, `build`, `blade`, and the
  compose/image gates `docker_build`, `image_runtime_deps`, `compose_config`,
  `compose_config_prod`, `compose_config_local`, `restic_binary`, `compose_config_docs`,
  `docs_image` (`.foreman/gates.json:1-19`).

## Related

- Issue tracker: `docs/agents/issue-tracker.md` (Gitea REST API or `tea` CLI, `.scratch/`
  fallback while the Gitea API returns 503) — pointer recorded in `AGENTS.md`,
  "Agent skills".
- Deploy runbook: `docs/agents/deploy-runbook.md` (human-gate promote, migrate, rollback,
  operator secrets, what-runs-where) — pointer recorded in `AGENTS.md`, "Agent skills".
