# ADR 0005: Backup run deletion forgets the remote snapshot

Date: 2026-10-31
Status: Accepted

## Context

ADR 0004 made per-run deletion record-only: zero restic calls, remote snapshot
untouched. That left orphaned snapshots in the repository after a run was
deleted, and users reasonably expect "delete run" to remove its remote data too.

## Decision

1. **Per-run delete forgets the snapshot.** `BackupRunDeleter::delete(Backup $backup)`
   calls `ResticWrapper::forgetSnapshot()` for the run's `snapshot_id` before the
   DB transaction, using the destination-built env. No `--prune` is passed; space
   is reclaimed by the daily 03:30 `CleanupOldBackupsJob` prune.

2. **Fail closed.** Forget must succeed before the DB delete. A forget failure
   keeps the run (and its restores) for retry; an already-gone snapshot
   (`no matching snapshot` / `snapshot ... not found`) counts as success.

3. **QUEUED/RUNNING restores block deletion.** A run cannot be deleted while one
   of its restores is QUEUED or RUNNING (`RuntimeException`).

4. **Destination deletion stays record-only.** `BackupRunDeleter::deleteRecordOnly()`
   performs the in-flight guard, transaction, and audit with
   `snapshot_forgotten: false` and makes zero restic calls. The destination-delete
   loop uses this path.

5. **Account deletion stays record-only.** Account deletion (ADR 0002) is
   unaffected; it continues to refuse when restore history exists.

## Consequences

- Deleting a run removes its snapshot from the repository's index (pruned later).
- A forget failure leaves the run intact for retry; no partial DB state.
- Destination and account deletion never touch the remote repository.
- No schema changes.

## Alternatives Considered

| Alternative | Rejected Because |
|-------------|------------------|
| Synchronous prune on delete | Blocks the request on repository-wide prune; out of scope for a synchronous action |
| Record-only per-run delete | Leaves orphaned snapshots; contradicts user expectation |