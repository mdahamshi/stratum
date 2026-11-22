# Why `UNKNOWN` blocks finalization

A scheduled backup must never silently start excluding or including data no rule has confirmed. Storvanta enforces this by blocking plan finalization when a path still needs a decision.

## Blocking rules

- **`ASK` blocks finalization.** Items with policy `ASK` prevent a plan from being finalized. `REQUIRED`, `REVIEW`, and `EXCLUDE` do not block (`docs/backup-model.md` §1, lines 51–54; `app/Services/PlanFinalization.php:13-19,26-69`).
- **`UNKNOWN` tier / `UNRESOLVED` nature map to `ASK`.** The policy matrix resolves `UNRESOLVED` (any non-impossible tier) and uncertain `DERIVED`/`REGENERATABLE` combinations to `ASK` (`docs/backup-model.md` §1 table; `app/Services/BackupPolicyResolver.php:86-97,77-84,67-75`).
- **`REGENERATABLE` paths do not block finalization (when confident/explicit).** `REGENERATABLE` + `CONFIDENT`/`EXPLICIT` resolves to `REVIEW` — included by default with rebuild-cost surfaced — so a safe default exists (`docs/backup-model.md` §1, lines 51, 44-45; `app/Services/BackupPolicyResolver.php:77-80`).

## How blocking is represented

- **At build time:** `BackupPlanBuilder` records blocking context in `blocked_reason` for (a) **unclassified** (non-stale items with no classification) and (b) **orphaned REQUIRED** items (REQUIRED but not included with no included same-source ancestor). These keep the plan review-pending (`docs/backup-model.md` §1, line 51; `app/Services/BackupPlanBuilder.php:415-466`). Unclassified/orphaned-REQUIRED messages are written into `blocked_reason` during build (`app/Services/BackupPlanBuilder.php:440-466`).
- **At finalization time:** `PlanFinalization::finalize` refuses if `blocked_reason` is already set, or if any `policy = ASK` items exist. On ASK, it formats and persists `blocked_reason` (`"Blocked by N path(s): …"`, deterministic, capped) and throws `PlanBlockedException` (`app/Services/PlanFinalization.php:40-69,71-89`). A plan with blocking ASK items is "review pending" (`finalized_at` null); successful finalization sets `finalized_at` and clears `blocked_reason` (`docs/backup-model.md` §1, line 51; `app/Services/PlanFinalization.php:64-68`).

::: info Verification pending — `finalized_at` null at build
`BackupPlanBuilder::build` creates plans without setting `finalized_at` and updates `blocked_reason` for unclassified/orphaned cases (`app/Services/BackupPlanBuilder.php:56-69,459-466`). No separate "finalize-on-build" path is documented on this page. Treat "review pending = `finalized_at` null" as the spec invariant (`docs/backup-model.md` §1) and confirm the exact lifecycle at the finalize entrypoint(s) before documenting UI flows.
:::

## Why "default UNKNOWN to include/exclude" is forbidden

Defaulting an `UNKNOWN`/`UNRESOLVED` path to include or exclude would silently act on data no rule confirmed, violating the core safety guarantee above (AGENTS.md rule 7; `docs/backup-model.md` §1, line 51). The resolver and planner therefore keep unresolved/uncertain cases at `ASK` (or build-time blocked reasons) rather than guessing (`app/Services/BackupPolicyResolver.php:86-97,67-75,82-84`; `app/Services/BackupPlanBuilder.php:440-466`).

## What does not block

- `REVIEW` items do not block finalization (safe default: keep, flagged) — `app/Services/PlanFinalization.php:16-19`.
- Backup-excluded UNKNOWN paths are explicitly non-blocking for finalization per spec/planner intent (`docs/backup-model.md` §1). The exclusion sets policy to `SKIP` in the builder (`app/Services/BackupPlanBuilder.php:120-127,162-163`), so excluded items are not `ASK` blockers.

## See also

- Spec source (summarized): [`docs/backup-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/backup-model.md) §1.
- [The policy matrix](./policy-matrix.md) · [data_nature vs tier](./data-nature-vs-tier.md)
