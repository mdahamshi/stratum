# ADR 0004: Backup run deletion policy — explicit in-code cascade, record-only semantics

Date: 2026-10-18
Status: Superseded by ADR 0005 (per-run delete now forgets the snapshot; the record-only clause applies to destination/account deletion)

## Context

The `restores.backup_id` foreign key is `ON DELETE RESTRICT` (migration `2026_09_30_000001_harden_domain_schema.php`, ADR 0002). No delete path may lean on cascading through restores. However, users need the ability to explicitly delete individual backup runs from Stratum's record — for example, to clean up test runs or failed runs that clutter history.

This is distinct from account deletion (ADR 0002), which refuses when *any* restore history exists. Here the user is deleting a single run they own, with informed consent about what happens to the associated restore records.

## Decision

1. **Explicit in-code cascade behind informed consent.** The `BackupRunDeleter::delete(Backup $backup)` service:
   - Refuses with an exception if the run is in-flight (`QUEUED` or `RUNNING`).
   - Inside a single `DB::transaction`:
     - Deletes all `restores` referencing the backup (`restores.backup_id`).
     - Deletes the `backup` row itself.
   - Audits the deletion with `run_id`, `server_id`, `snapshot_id`, and `restore_count`.
   - Never uses database-level `ON DELETE CASCADE` — the cascade is intentional application logic, not implicit schema behavior.

2. **Record-only semantics (remote data untouched).** The service makes zero remote or restic calls. The snapshot in the remote repository is never touched. The confirmation modal states this explicitly: "Deleting a run removes Stratum's record only. The snapshot in the remote repository is untouched."

3. **ADR 0002 (account deletion) unchanged.** ADR 0002 governs *account deletion* — it refuses when the user has any restore history across all their servers/backups. This ADR governs *explicit run deletion* — a targeted, user-initiated action on a single run. The two policies operate at different scopes and do not conflict.

## Consequences

- Users can delete completed/failed runs; in-flight runs are blocked.
- Restore history for the deleted run is removed from Stratum (audit-logged).
- The remote restic snapshot remains intact — a subsequent backup run to the same destination will see it.
- No schema changes required; the RESTRICT constraint remains as a backstop against any code path that might bypass the service.

## Alternatives Considered

| Alternative | Rejected Because |
|-------------|------------------|
| Database-level `ON DELETE CASCADE` on `restores.backup_id` | Violates ADR 0002's "no delete path may lean on cascading through restores"; removes audit control; implicit behavior is dangerous |
| Soft-delete backup runs | Adds `deleted_at` to backups table; restores would still need explicit handling; scope creep for v1 |
| Allow in-flight run deletion | Would orphan running jobs; inconsistent state; the run owns no remote resources yet |
| Require manual restore cleanup first | Poor UX; the user expects "delete run" to clean up its children; the service does it atomically |