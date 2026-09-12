---
paths:
  - 'app/Services/Restore/**'
---

# Restore

## Restore is never in-place; component includes from snapshot paths
Restores always land in a fresh dir under restore.base_dir (RESTORE_BASE_DIR, default /var/tmp/stratum/restores) at {base}/{server_id}/{backup_id}/{restore_id}. ResticWrapper::restore() must only ever receive that --target. The snapshot stores each absolute mount path + the db-dump staging dir; Database-only restores --include the dump dir, Persistent-only restores all snapshot paths minus the dump dir, both restores the whole snapshot (empty include list). Only a COMPLETED backup with a non-empty snapshot_id is restorable (R7). Cache is never a restore option — the wizard shows it greyed out/disabled, never checkable.
