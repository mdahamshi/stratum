## 5 — Backup engine
Read `docs/ui-foundations.md` first if this is a fresh session.
- [x] restic wrapper — manifest → destination (S3/B2/R2/Wasabi/MinIO/Hetzner) — **Completed 2026-09-10**: `app/Services/Backup/ResticWrapper.php`, `app/Services/Backup/ResticRepository.php`, `app/Services/Backup/ResticJsonParser.php`, `app/Enums/BackupDriver.php`, `app/Services/Backup/Drivers/BackupDriverDefinition.php`, `app/Services/Backup/Drivers/DriverRegistry.php`, `config/backup.php`, migration `2026_09_10_083104_add_repository_password_to_backup_destinations_table.php`
- [x] `pg_dump`/`mysqldump` before volume snapshot for detected DBs — **Completed 2026-09-10**: `app/Services/Backup/DatabaseDumpEngine.php`, `app/Services/Backup/DatabaseContainerDetector.php`, `app/Services/Backup/BackupRunner.php`, `app/Jobs/RunBackupPlanJob.php`
- [x] Backup destination configuration form — S3/B2/R2/Wasabi/MinIO/Hetzner
      credentials (per `backup-model.md` §2's supported destination list).
      **Completed 2026-09-11**: `resources/views/pages/backups/destinations.blade.php`,
      `app/Http/Requests/StoreBackupDestinationRequest.php`,
      `app/Http/Requests/UpdateBackupDestinationRequest.php`,
      `app/Policies/BackupDestinationPolicy.php`,
      `database/migrations/2026_09_10_222836_add_user_id_to_backup_destinations_table.php`.
      ⚠️ **Known gap**: credentials stored in plaintext (Phase 12 scope — flagged as
      requested: `app/Http/Requests/StoreBackupDestinationRequest.php`,
      `app/Http/Requests/UpdateBackupDestinationRequest.php`).
- [x] Backup run history/log view — per Server or per plan, list `Backup` records
      with status, size, timestamp, destination. **Completed 2026-09-11**:
      second tab ("Run History") in `pages::backups.destinations`, with expandable
      detail row and database-dump status badges.
- [x] Manual "run backup now" trigger, separate from the schedule (useful for
      testing a newly finalized plan without waiting for 02:00). **Completed
      2026-09-11**: finalized-plan gate + D6 running-guard + destination selection
      modal in `pages::plans.index`, dispatches `RunBackupPlanJob` via Horizon.
- [x] RustFS S3-compatible backup driver (task-375) — added `BackupDriver::RUSTFS` case and `S3CompatibleDriverDefinition` registration (requiresEndpoint true, defaultRegion us-east-1, label RustFS, badgeColor teal); no new restic options or path-style plumbing.

