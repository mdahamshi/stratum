# ADR 0001: Orphan-run reaper and create-QUEUED-before-dispatch on all backup paths

Date: 2026-09-29
Status: Accepted
Amends: `docs/backup-model.md` §2 D6, §3.1 (frozen doc, deliberately unfrozen for this reconciliation)
Amended: 2026-10-01 (GF-34a) — decisions 2 and 3, see [Amendment](#amendment-2026-10-01-gf-34a)
Amended: 2026-10-03 (P1-7) — decision 2, see [Amendment](#amendment-2026-10-03-p1-7)

## Context

D6 (str-013) specified a one-in-flight guard and a split row lifecycle: manual triggers
created the `Backup` row QUEUED before dispatch, but the scheduled path created its row
inside `BackupRunner` (RUNNING at run start). The frozen doc had no answer for two failure
modes that shipped code has since addressed, and the doc had drifted from behavior:

1. **Stranded rows block plans forever.** The guard refuses to start while a `QUEUED` or
   `RUNNING` row exists for the same `(server_id, repository_id)`. If a process died
   mid-poll (RUNNING row left behind) or a worker never picked up a dispatched job
   (QUEUED row left behind), nothing ever cleared the row — the plan was stranded with no
   escape hatch.
2. **A run invisible in history is a support hazard.** A scheduled run that died between
   dispatch and adoption left no row at all until the runner created one.

Shipped behavior (GF-25c and later) moved both paths to create-QUEUED-before-dispatch and
added an orphan reaper for RUNNING rows. A line-by-line audit (2026-09-29) confirmed the
doc was the stale side of the drift.

## Decision

1. **Create-QUEUED-before-dispatch on all paths.** Both the manual trigger
   (`runBackupNow`) and the scheduled path (`CreateBackupJob`) create the `Backup` row
   `QUEUED` (`started_at` null) before dispatching `RunBackupPlanJob(planId,
   destinationId, queuedBackupId)`. The runner adopts the handed-off row (flip to RUNNING,
   fail-closed on mismatch); the create-in-runner path survives only as a legacy fallback
   when no id is handed. A run is visible in history even when no worker picks it up.
2. **Orphan reaper for RUNNING rows (shipped).** Before the guard, a RUNNING row for the
   same `(server_id, repository_id)` whose **heartbeat** (`updated_at`) is older than
   `config('backup.reap_threshold_seconds')` is force-failed: `completed_at=now`,
   `manifest.error = 'orphaned run — process died mid-poll; auto-reaped'`.
   (Amended 2026-10-01: the threshold is read from `backup.reap_threshold_seconds`, which
   follows `backup.max_run_seconds` when unset — see Amendment.)
   (Amended 2026-10-03: the RUNNING arm keys on heartbeat age (`updated_at`), not
   `started_at` wall-clock age, because a legitimate ceiling is the sum of the per-phase
   budgets — see Amendment.)
3. **Orphan reaper for QUEUED rows (shipped).**    Same sweep, same threshold: a QUEUED row older than
   `config('backup.reap_threshold_seconds')` is force-failed with a distinct manifest error
   (`queued run never picked up — reaped`). A queued row is never adopted, so it has no
   `started_at`: the sweep keys its age on `created_at`, i.e. how long the row has sat
   unpicked. Rationale: the same stranding argument applies — a row whose job was lost
   (Horizon restart, queue flush) must not block the plan forever. The threshold rides the
   same config knob the poll budget uses, so raising the budget never reaps a live slow run.
   (Amended 2026-10-01: "rides the same config knob" is now the *default*, not the mechanism —
   the sweep reads `backup.reap_threshold_seconds` and only falls back to the poll budget when
   that key is unset. See Amendment.)
4. **Redact credentials at the source seam (adjacent D3 rule).** `SshConnection`'s
   failure exception messages embed the full remote command, including `-e KEY=value`
   credential assignments; that message flows into `manifest.error` (persisted) and the
   app log, violating D3's "never logged" clause. Standing rule: exception messages that
   may embed commands must redact every `-e KEY=value` to `-e KEY=***` at the source —
   no secondary scrubber at manifest-write time (it cannot know which messages embed
   secrets and only manufactures false confidence).

## Consequences

- `docs/backup-model.md` D6 and §3.1 (guard wording, dispatch signature) rewritten to
  match shipped + specified behavior; `.ai/rules/backup-engine.md` D3/D4/D6/D8 amended
  in the same pass.
- The SshConnection redaction (decision 4) and the QUEUED-reap arm (decision 3) both
  shipped as follow-up tasks; the doc no longer describes an unimplemented target state.
- `--rm` is dropped from the D4 dump-container wording: shipped sidecar containers rely
  on the run's best-effort `docker rm -f` cleanup, not auto-removal.

## Amendment (2026-10-01, GF-34a)

Decisions 2 and 3 stay as decided, with one thing split off: the threshold is no longer
the poll budget's own knob.

- Decisions 2 and 3 read `backup.reap_threshold_seconds` (new config key, env
  `BACKUP_REAP_THRESHOLD_SECONDS`) instead of `backup.max_run_seconds`. `backup.max_run_seconds`
  keeps its sole meaning: the wall-clock ceiling `ResticWrapper` / `DatabaseDumpEngine` give a
  live run before `docker kill`.
- **Left unset, the threshold follows `backup.max_run_seconds` at read time** — the coupling
  decisions 2/3 described is preserved as the default, so behavior is unchanged for anyone who
  sets neither key. What changes is that the knob can now be moved on its own: raising the poll
  budget no longer widens what gets reaped, and a tighter reap threshold no longer eats a live
  run's budget (which is what forced the reap tests to age their stale rows 15s and left them
  gambling on deck load).
- The read must be `config('backup.reap_threshold_seconds') ?? config('backup.max_run_seconds', 7200)`,
  **not** the two-argument `config(key, default)`: `config/backup.php` always defines the key, with
  a `null` value when the env var is absent, and Laravel's `Arr::get` falls back to a default only
  for an ABSENT key — so the two-argument form reads `null`, which Carbon coerces to 0 and turns
  the threshold into `now()`, reaping every in-flight row (a live run's own included).

## Amendment (2026-10-03, P1-7)

Decision 2 is amended: the RUNNING arm of the orphan reaper now reaps on **heartbeat age**
(`updated_at`) instead of `started_at` wall-clock age.

- **Rationale:** A legitimate backup's ceiling is the SUM of its per-phase budgets (database
  dumps + restic), so a live multi-hour initial backup that respects every phase budget would
  still outlive `max_run_seconds` on `started_at` — the reaper would force-fail it mid-run,
  and the guard would then admit a duplicate run against the same repository.
- **Mechanism:** The runner heartbeats the in-flight row during polling. Every poll
  iteration touches that row's `updated_at` — `DatabaseDumpEngine`'s dump poll, and
  `ResticWrapper`'s init probe, init, backup and snapshots polls (each of those takes an
  optional `?int $backupId`; `BackupRunner` passes `$backup->getKey()` into `initIfNeeded()`,
  `backup()` and `snapshotPaths()`). `restore()`/`forget()` deliberately pass no id — they run
  outside a backup run — and the heartbeat writes only `updated_at`, so the final
  COMPLETED/FAILED write still wins. A row whose heartbeat is older than
  `reap_threshold_seconds` is stalled and safe to reap — including one polling across a
  dropped SSH session, because both loops write the heartbeat BEFORE each `docker inspect`:
  a timed-out round trip is retried with the row already refreshed.
- **The threshold must exceed the heartbeat-free gap, not just the poll interval.** A live
  row's heartbeat age is bounded below by one poll interval (`poll_interval_ms / 1000`
  seconds) PLUS the longest heartbeat-free window a run takes — several sequential SSH
  round trips (worst: the stretch from the row flipping RUNNING to the first heartbeat
  write, four round trips — `docker ps`, `docker inspect`, the cleanup `rm -f` and
  `docker run -d`), each capped by the ~30s SSH read timeout — so the worst
  heartbeat-free window is ~2 minutes at the 5s poll default, and a
  `reap_threshold_seconds` at or below that gap reaps live rows. Unset (the shape
  `config/backup.php` ships) it follows `max_run_seconds` (7200s), ~60× that window.
- **QUEUED arm unchanged:** It keeps keying on `created_at` (a QUEUED row is never adopted,
  has no heartbeat; same treatment as ADR decision 3).
- **Threshold semantics and manifest error text unchanged:** The RUNNING arm still uses
  `backup.reap_threshold_seconds` (falling back to `max_run_seconds` per the existing
  `??` read idiom) and the same `orphaned run — process died mid-poll; auto-reaped`
  manifest error.

## Amendment (2026-11-02, task-483)

The guard, the partial unique index, and the orphan reaper are now repository-keyed
(`(server_id, repository_id)` instead of `(server_id, destination_id)`). The reaper
accepts a `BackupRepository` model (not a `BackupDestination`) as its scope argument.
This aligns the ADR with the shipped `BackupRepository` model introduced in Phase 7
and the `backup_repositories` table. The `Backup` row's `repository_id` FK replaces
the former `destination_id`; `destination_id` no longer exists on `backups`.

## Amendment (2026-11-17, task-1102)

The ADR's title and decision scope read "on all backup paths" — the orphan reaper
was originally specified for backup runs only. Phase 17 (engineering-review
remediation, see `docs/build-order/phase-17-engineering-review-remediation.md:164-167`)
unified the three near-identical reaper implementations (backup, restore,
verification) and the two sweeper implementations (restore-tree, scratch-tree)
into a single parameterized engine: `app/Services/Reaping/InFlightReaper.php`.
That engine now serves **backup, restore, verification, and deployment** reapers
and sweepers. The ADR's backup-only scope is extended to cover all four in-flight
pipelines. The engine accepts per-domain scope closures, status enum pairs,
heartbeat columns, error fields, threshold config keys, and completed-at-stamp
modes — the domain supplies only what genuinely differs. The QUEUED arm keys on
a liveness column (`created_at` by default, `updated_at` when a pipeline
heartbeats its queued row, e.g. migration's pre-created restore row during the
backup phase). The RUNNING arm keys on the caller's heartbeat column
(`updated_at` for all current callers). This amendment documents the extension;
no decision logic changes.
