---
paths:
  - 'app/Services/BackupPlanBuilder.php'
  - 'app/Services/PlanFinalization.php'
  - 'app/Exceptions/PlanBlockedException.php'
  - 'app/Services/PlanDiffService.php'
  - 'app/Services/PlanItemChange.php'
  - 'app/Services/PlanItemSnapshot.php'
---

# Backup Planning

## BackupPlanBuilder is the ONLY place plans/items are created

- `BackupPlanBuilder::build(Server): BackupPlan` is the single entry point.
- Policy is computed at build time via `BackupPolicyResolver` (pure function of
  `data_nature` + `tier`), never stored as a separate `BackupRecommendation`
  entity — architecture rule 6.
- `included` mapping: REQUIRED/REVIEW → true, EXCLUDE/ASK/SKIP → false.
- `reason` template is derived purely from the `Classification` row:
  `<display-name> <mount_path> — <DATA_NATURE> / <TIER> — <classification.reason>`
  where `<display-name>` = `$item->application?->name ?? $item->mount_path`.
  Never fabricate a reason; it's data-output only, never re-parsed by logic.
- Manual skip override (`StorageItem.plan_skip`): after the `NOT_BACKABLE` check, a
  true flag forces `Policy::SKIP` / `included = false` with reason suffix
  ` — skipped by you — not backed up; unskip in the plan to restore`. Precedence:
  `NOT_BACKABLE` first, then manual skip (wins over shared auto-skip and the
  `(data_nature, tier)` matrix), then shared mount gate, then matrix. The
  personal-correction note does not apply to a manually skipped item. Clearing
  the flag restores the matrix/shared policy.
- Unknown/unclassified items are skipped (never crash the build; plan builds
  must be idempotent).
- Plan linkage: `previous_plan_id` = server's most recent existing `BackupPlan`
  at build time, forming the diff chain (`backup-model.md` §1.2).
- Aggregate buckets (total/required/excluded/review/unknown) computed from
  created items and persisted on the plan row.
- Plan + items persisted in ONE `DB::transaction` (items reference `plan_id`).
- Returns the saved plan with items loaded.

## Plan Finalization Contract

- **Only `PlanFinalization::finalize()` may finalize a plan** — no other code
  path sets `finalized_at` directly.
- **Only ASK (policy = ASK) items or a non-null blocked_reason block finalization.** REQUIRED, REVIEW, EXCLUDE,
   and SKIP items never block.
- A plan with ASK items or a non-null blocked_reason is "review pending" — `finalized_at` stays null,
   `blocked_reason` is populated.
- A plan with no ASK items and null blocked_reason finalizes successfully — `finalized_at = now()`,
   `blocked_reason = null`.
- **Double-finalize is a bug** — attempting to finalize an already-finalized
  plan (`finalized_at` already set) throws `LogicException("plan already
  finalized")`.
- `blocked_reason` format (deterministic, testable): varies based on the reason for blocking.
  For ASK items: `"Blocked by N path(s): <mount>A, <mount>B"` — N = count of ASK items,
  mounts = item's `mount_path` ascending, capped at 5 (`… +N more`).
  For orphaned REQUIRED items: `"Blocked by N REQUIRED path(s) excluded without an included same-source ancestor: <path>A, <path>B"`.
  For unclassified items: `"Blocked by N unclassified path(s): <path>A, <path>B"`.
  In all formats, paths are capped at 5 with `… +N more` for overflow.
- When blocked, `PlanFinalization::finalize()` throws
  `PlanBlockedException($blockingItems, $message)` — the exception carries
  the blocking `Collection` (via `blockingItems()`) and count (via `count()`).
- `PlanFinalization::canFinalize(BackupPlan): bool` — true iff no ASK items.
- `PlanFinalization::blockingItems(BackupPlan): Collection` — ASK items ordered
  by `storage_item_id` asc for deterministic testability.

## Plan Diffing Contract

- **In-memory only** — `PlanDiffService::diff()` returns `PlanItemChange` collection,
  no diff table, no persistence, no snapshot duplication.
- **Join on `storage_item_id`** — compares `policy`, `included`, `reason` between
  current and previous plan items; unchanged items produce no entry.
- **Result sorted by `storage_item_id` asc** — deterministic ordering.
- **`unknownPileOverTime()` counts ASK only** — `REQUIRED`/`EXCLUDE`/`REVIEW`/`SKIP` never
  count; `size_bytes` nulls treated as 0; summed per plan.
- **Cycle guard** — hard cap of 100 linked plans + visited set; self-referencing
  `previous_plan_id` terminates, never loops.
- **Batched query** — single `whereIn` on collected plan IDs, then group in PHP;
  no N+1 queries.