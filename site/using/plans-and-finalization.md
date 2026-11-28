# Plans & finalization

A backup plan is a manifest built from classification output. Policy for each path is a pure function of its `data_nature` and `tier` (see [classification model](../concepts/why-unknown-blocks-finalization.md)); nothing is stored as a separate recommendation. See `docs/backup-model.md` §1.

## Plan review

Each `BackupPlanItem` carries its own reasoning (`policy`, `included`, `size_bytes`, `reason`), so "why wasn't this backed up?" is answerable from the plan itself (`docs/backup-model.md` §1.1). Plan diffing against the predecessor uses `PlanDiffService::diff()` (`docs/backup-model.md` §1.2).

UNKNOWN paths block finalization by default; `REGENERATABLE` paths default to included but flagged, and do not block. A plan with blocking ASK items keeps `blocked_reason` null at build time; the finalization attempt writes the ASK reasons into `blocked_reason` and refuses (`app/Services/PlanFinalization.php:55-62`).

## Finalize

Finalization is gated by `PlanFinalization::finalize()` (`app/Services/PlanFinalization.php:45-68`): throws `PlanBlockedException` on ASK items or a non-null `blocked_reason`; already-finalized plans throw `LogicException`. On success sets `finalized_at = now()` and clears `blocked_reason`. While the latest plan is review-pending (`finalized_at` null), scheduled backups pause and the user is mailed once per day until finalization (`app/Services/DuePlanScheduler.php:59-81`).

## Exclude subpaths

Classification rules may declare `exclude_subpaths` (e.g. Immich `thumbs`); resolved to host paths on the plan item's `excludes` at build time and passed to restic as `--exclude` (`docs/backup-model.md` §1.3). Re-run classification for new excludes to appear.

## Links

- `docs/backup-model.md` §1
- `app/Services/PlanFinalization.php`
- `app/Services/PlanDiffService.php` (referenced in `docs/backup-model.md` §1.2)
