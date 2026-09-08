---
paths:
  - 'app/Services/BackupPlanBuilder.php'
---

# Backup Planning

## BackupPlanBuilder is the ONLY place plans/items are created

- `BackupPlanBuilder::build(Server): BackupPlan` is the single entry point.
- Policy is computed at build time via `BackupPolicyResolver` (pure function of
  `data_nature` + `tier`), never stored as a separate `BackupRecommendation`
  entity — architecture rule 6.
- `included` mapping: REQUIRED/REVIEW → true, EXCLUDE/ASK → false.
- `reason` template is derived purely from the `Classification` row:
  `<display-name> <mount_path> — <DATA_NATURE> / <TIER> — <classification.reason>`
  where `<display-name>` = `$item->application?->name ?? $item->mount_path`.
  Never fabricate a reason; it's data-output only, never re-parsed by logic.
- Unknown/unclassified items are skipped (never crash the build; plan builds
  must be idempotent).
- Plan linkage: `previous_plan_id` = server's most recent existing `BackupPlan`
  at build time, forming the diff chain (`backup-model.md` §1.2).
- Aggregate buckets (total/required/excluded/review/unknown) computed from
  created items and persisted on the plan row.
- Plan + items persisted in ONE `DB::transaction` (items reference `plan_id`).
- Returns the saved plan with items loaded.