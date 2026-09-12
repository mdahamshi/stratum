## 7 — Restore
Read `docs/ui-foundations.md` first if this is a fresh session — the restore
wizard's disabled Cache option needs a visually distinct treatment, not just an
unchecked checkbox; check the foundations doc for the app's confirmation-modal
convention too, since restore destination confirmation is exactly that case.
- [x] Selective restore into fresh location — never in-place. `RestoreRunner`
      resolves include filters on the Laravel side from the snapshot's own paths
      (`restic snapshots <id> --json`), runs `restore --target` with host
      bind mounts into a fresh `{base_dir}/{server}/{backup}/{restore}` dir,
      and marks the row COMPLETED/FAILED. Default base
      `/var/tmp/stratum/restores`, configurable via `RESTORE_BASE_DIR`.
- [x] Cache explicitly unselectable in restore UI (not just unchecked)
- [x] Restore wizard — per `backup-model.md` §4's mockup: Database / Persistent
      files checkboxes, with Cache "greyed out / unavailable by design, not just
      unchecked" — implemented as a genuinely disabled, visually distinct
      `flux:checkbox disabled` option with caption "Never backed up — excluded
      data is not a restore option" (matches the doc's explicit reasoning).
      Database is auto-selected only when the snapshot's manifest has
      `db_dumps`; a backup without dumps keeps it disabled.
- [x] Restore destination confirmation — staged QUEUED Restore row + exact
      deterministic target path shown in the modal ("A fresh numbered folder
      ... originals untouched"), Cancel deletes the staged row, Start dispatches
      `RunRestoreJob`. One QUEUED/RUNNING restore per server (D6 guard).
- [x] Restore progress/status view — recent-restores list per server with
      QUEUED→RUNNING→COMPLETED/FAILED badges + live poll while a run is active.

### §7 completion notes (2026-09-12)
- Design decision: restore target root is **configurable** (`config/restore.php`
  → `RESTORE_BASE_DIR`, default `/var/tmp/stratum/restores`); per-run path is
  deterministic `{base}/{server_id}/{backup_id}/{restore_id}`.
- Component semantics: snapshot stores each absolute mount path plus the db-dump
  staging dir; Database-only → `--include` the dump dir, Persistent-only → all
  snapshot paths minus the dump dir, both → whole snapshot (empty includes).
- `ResticWrapper::restore()` never writes to the original — `--target` always
  points at the fresh base; `run()` refuses any non-COMPLETED backup or one
  without `snapshot_id` (R7).
- Verification phase (§8) builds on this: the fresh target is exactly what the
  scratch-container restore test exercises.

