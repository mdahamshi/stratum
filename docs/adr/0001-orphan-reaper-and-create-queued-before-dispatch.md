# ADR 0001: Orphan-run reaper and create-QUEUED-before-dispatch on all backup paths

Date: 2026-09-29
Status: Accepted
Amends: `docs/backup-model.md` §2 D6, §3.1 (frozen doc, deliberately unfrozen for this reconciliation)

## Context

D6 (str-013) specified a one-in-flight guard and a split row lifecycle: manual triggers
created the `Backup` row QUEUED before dispatch, but the scheduled path created its row
inside `BackupRunner` (RUNNING at run start). The frozen doc had no answer for two failure
modes that shipped code has since addressed, and the doc had drifted from behavior:

1. **Stranded rows block plans forever.** The guard refuses to start while a `QUEUED` or
   `RUNNING` row exists for the same `(server_id, destination_id)`. If a process died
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
   same `(server_id, destination_id)` with `started_at` older than
   `config('backup.max_run_seconds')` is force-failed: `completed_at=now`,
   `manifest.error = 'orphaned run — process died mid-poll; auto-reaped'`.
3. **Orphan reaper for QUEUED rows (shipped).** Same sweep, same threshold: a QUEUED row
   older than `max_run_seconds` is force-failed with a distinct manifest error
   (`queued run never picked up — reaped`). A queued row is never adopted, so it has no
   `started_at`: the sweep keys its age on `created_at`, i.e. how long the row has sat
   unpicked. Rationale: the same stranding argument applies — a row whose job was lost
   (Horizon restart, queue flush) must not block the plan forever. The threshold rides the
   same config knob the poll budget uses, so raising the budget never reaps a live slow run.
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
