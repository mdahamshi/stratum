## 17 — Engineering review remediation (2026-10-02)

Source: hostile engineering review at `docs/engineering-review-2026-10-02.md`
(verified against commit `c4616df`; the two P0s and the dead verification queue were
re-verified in source on 2026-10-02 before this phase was written — all confirmed, one
review detail corrected: the dump-timeout path *does* kill the container via `finally`,
it only misreports the timeout as "exit code -1"). Read the review for full file:line
evidence per finding; this file is the execution index, not the evidence.

Decisions recorded during decomposition (2026-10-02 grilling session):

- **17e shape** — VerificationRun rows stay as the record; scheduled creation *also
  dispatches a runner job per run* (QUEUED-before-dispatch, ADR 0001 precedent); a new
  `verification` supervisor consumes the queue.
- **17d shape** — universal dump networking: `--network container:<db_id>` +
  `-h 127.0.0.1` (one code path for all three network modes; skip branch removed).
- **17f shape** — dispatch-time latest-plan filter **plus** build-time
  `schedule_enabled = false` on the superseded plan, so the UI never shows a live
  schedule that will never fire.
- **P2-16** (hostname SSRF/probing) is deferred to the pre-launch checklist — the
  product is pre-production; P2-11 is fixed now anyway (17g).

### Batch 1 — P0s + surgical P1s

- [x] **17a — Whitelist `$field` in `updatePlanSchedule` (P0-1).** (str-163, c91537e)
      `resources/views/pages/plans/⚡index.blade.php:413-441` passes the
      client-controlled `$field` straight into `$plan->update([$field => $value])`;
      `BackupPlan::$fillable` includes `finalized_at`, `blocked_reason`, `server_id` —
      a crafted call finalizes a blocked plan and defeats the UNKNOWN-finalization
      invariant (rule 7). Fix: reject any `$field` not in
      `['schedule_enabled', 'schedule_cron', 'schedule_timezone']` before the
      validation branches. Test required: `finalized_at` and `blocked_reason` fields
      are rejected (current `PlanScheduleCardTest` only passes legitimate fields).
- [x] **17b — Fix `detectDatabases()` parsing (P0-2).** (str-164, 952b0a8)
      `BackupRunner.php:352-368` runs `docker ps --format '{{json .}}'` then splits
      stdout on `\s+` — JSON fragments, not IDs; inspect fails; detection returns
      `[]`; backups complete with zero DB dumps. Fix: `docker ps -q` (delegate to the
      `StorageDiscoveryService.php:187` pattern). Test required: stub realistic
      per-line `{{json .}}` output (and a `-q` ID list) — current fixture
      (`BackupRunnerTest.php:283`) encodes plain names and asserts the broken
      inspect command shape. **Blocks 17d.**
- [x] **17c — Null SSH exit status is a failure (P1-3).** (str-165, 7e2e3ba)
      `SshConnection.php:170` coerces `getExitStatus() ?? 0` — a signal-killed remote
      command (OOM, pkill) records as success. Fix: `null` → failure (distinct
      reason, not silent success). Test required: null-exit-status stub →
      `CommandResult::failed()`.
- [x] **17d — Dump engine: networking, unique slugs, quoting (P1-4/5/6 + P3 timeout).** (str-166, 9aee257)
      One commit, three bugs that compound: (1) dump container launches with no
      `--network` (default bridge — no embedded DNS) while the detector *skips*
      user-defined networks (where DNS works) —
      `DatabaseDumpEngine.php:163-178/:206`, `DatabaseContainerDetector.php:175-179`;
      fix per the recorded decision above, remove the skip branch. (2) container name
      and dump file use the *image* slug — two same-image containers collide, second
      dump overwrites first, `docker rm -f` pre-clean kills the first container;
      include the container name/id (`DatabaseDumpEngine.php:72-74`). (3)
      `host`/`user`/`database` interpolated unquoted into the `sh -c` payload while
      the password *is* quoted (`:176/:204`) — `shellQuote` all three (both pg and
      mysql paths). Also: report timeout distinctly instead of `exit code -1`
      (`pollContainer` `:222-224`). Tests: collision (two postgres containers → two
      dumps), injection payload in env values, per-network-mode command shape.
      **Depends on 17b.**
- [x] **17e — Make verification actually run (P1-1/P1-2).** (str-167, 128baa1)
      `RunVerificationNowJob.php:43-44` dispatches to queue `verification`, which no
      Horizon supervisor consumes (`config/horizon.php:199-265`); scheduled
      `CreateRestoreTestVerificationRunsJob` creates QUEUED rows nothing executes,
      then `isDue()` self-blocks on them forever and the staleness cap pins every
      score at 50. Fix per the recorded decision: add a `verification` supervisor
      (redis-long); scheduled jobs dispatch a runner job per created run (rows stay
      as the record); the in-flight guard then reflects reality. Re-stubbed
      `RunVerificationNowJobTest:243` to assert a queue a supervisor consumes.
      Test: a QUEUED VerificationRun reaches PASSED through the real queue stack;
      `isDue()` un-blocks (time-travel test). Scope note: the worker pulled the
      verification-domain reaper (`StaleInFlightVerificationReaper`) forward from
      17k — the isDue self-block cannot be un-poisoned for a lost job without it;
      17k still owns the restore reaper, restore-tree sweeper, `$timeout` sweep and
      wizard staging-row expiry.
- [x] **17f — Scheduler dispatches each server's latest plan only (P1-8).** (str-168, 9672528)
      `CreateBackupJob.php:71-79` fires for *every* finalized plan; superseded plans
      keep `schedule_enabled = true`; N rebuilt plans = N nightly restic runs of
      progressively staler sets. Fix per the recorded decision: dispatch-time filter
      to the most recent finalized plan per server (`generated_at` desc) **plus**
      build-time `schedule_enabled = false` on the superseded plan
      (`BackupPlanBuilder`). Test required: two finalized plans → only the newer
      dispatches; older plan's schedule_enabled is false.
- [x] **17g — Scope the audit log per tenant (P2-11).** (str-169, b2e4c0d)
      `⚡audit-log.blade.php:19-55` is globally unscoped and `User::isOwner()`
      (`User.php:91-99`, `min('id')`) means the first-registered user of the SaaS
      reads every tenant's audit entries. Fix: scope the page to the owner's
      tenant/users the way the other 16 policies do. Test required: non-owner tenant
      rows invisible; cross-tenant server names never rendered.
      Delivered: `entries()`/`users()` scope `where('user_id'|'id', Auth::id())`
      (policy `owns()` pattern); forged `filterUserId` narrows inside the tenant
      scope, never widens; the old unscoped test was replaced. Recorded decision:
      system entries (`user_id = null` — failed logins, lockouts) belong to no
      tenant and are invisible on every tenant's page (pinned by test).
      `User::isOwner()`'s SaaS-wide `min('id')` itself remains as-is (out of 17g
      scope; the scoped queries cap the blast radius).

### Batch 2 — structural

- [x] **17h — Kill the seeded `classification_rules` DB table (arch rec 3 / rule 8).** (str-170, e5c9fa4)
      `ClassificationRuleSeeder` writes a table nothing reads; two homes for the core
      IP is the drift hazard rule 8 exists to prevent. Fix: drop table + seeder +
      `ClassificationRule` model/factory (already flagged as dead in 16's
      "Can defer"). Done when: no model/table/seeder remain, gates green.
      Delivered: drop migration (`down()` deliberately empty — documented; note the
      rollback chain now ends there since the shipped harden migration's `down()`
      still rebuilds the table); seeder/model/factory deleted;
      `DatabaseSeeder` queue trimmed; `SchemaHygieneTest` re-scoped from the harden
      rollback to the drop migration's round-trip (hasTable false × 3, surviving
      CHECK constraints + rows undisturbed, re-migrate idempotent) — mutation-proven
      non-vacuous. `EnumCheckConstraints` helper stays byte-identical to the shipped
      migration (superseded by task #74: the shipped migration now calls
      `EnumCheckConstraints::add()`/`drop()` and keeps no private copy). Full deck green: pest 1673/1673, phpstan, pint.
- [x] **17i — One-in-flight as a DB constraint (arch rec 1 / P2-6).** (str-171, 3f06e6c)
      Four check-then-act guards (`BackupRunner.php:84-96`,
      `⚡index.blade.php:297-306`, `CreateBackupJob.php:116-137`,
      `ServerDiscoveryJob.php:96-106`) plus a non-unique index
      (`harden_domain_schema.php:91-94`). Fix: partial unique index
      `on (server_id, destination_id) where status in ('queued','running')`
      (analogous for restores/discovery as applicable, SQLite-compatible per the
      16m pattern), catch the unique violation at the producer sites and surface a
      friendly "already running" instead of a 500. Test required: two racing
      dispatches → one run, one clean rejection.
      Delivered: partial unique indexes mirroring each guard — backups
      `(server_id, destination_id)`, verification_runs `(server_id, kind)`, restores
      on `executingOn()`'s two cases (`target_server_id` set / null-target
      `server_id`) — SQLite-compatible via the table-rebuild pattern; every producer
      catches `UniqueConstraintViolationException` and takes the existing
      "already in flight" branch. `CreateBackupJob` now reaps the pair before the
      guarded create (the index had made a stranded row permanently unhealable —
      D6's "a lost job must never strand the plan behind the guard"). Discovery:
      no index — its guard is the `servers.connection_status` state machine, no
      in-flight table row exists (documented in backup-engine.md D6). Coverage:
      DB-layer race + partial-index-semantics tests, producer-path racing-dispatch
      test (toast, no 500), restored the reap-threshold null-follows-budget test the
      index had invalidated, three RunBackupPlanJobTest scenarios reworked onto
      reachable equivalents. Full deck green: pest 1679, phpstan, pint. Known deploy
      caveat: pre-existing duplicate in-flight rows in prod would fail index creation
      and need manual resolution (no data surgery in the migration).
- [x] **17j — Reap backups on heartbeat, not `started_at` age (P1-7).** (str-172, 6ce5aff)
- [x] **17k — ADR-0001 treatment for restore/verification (P1-9 / arch rec 2).** (str-173)
      No reaper exists for `Restore`/`VerificationRun`; worker death leaves RUNNING
      rows blocking forever, leaked partial restore trees (no sweeper walks
      `base_dir/{server}`), and the restore wizard stages a QUEUED row in
      `openConfirm()` that a closed tab orphans permanently
      (`⚡create.blade.php:243-251`). Also: no `$timeout` on any job in `app/Jobs/`
      (P2-3). Fix: reaper (heartbeat-based per 17j) for both pipelines + sweeper for
      restore-target trees + `$timeout`/`$tries` on all jobs; wizard staging row gets
      an expiry or is created at dispatch. Test required: zombie RUNNING/QUEUED rows
      reaped; re-dispatch unblocked; no `$timeout`-less jobs remain.
      Delivered: `StaleInFlightRestoreReaper` (heartbeat RUNNING arm / `created_at`
      QUEUED arm, `executingOn()` scope, `??` threshold idiom) wired before the guard
      at `RunRestoreJob`, `RunMigrationJob` guard 7, and both wizard sites;
      `RestoreTreeSweeper` + scheduled `SweepRestoreTreesJob` (daily 03:45,
      ServerExecutor-only `find`+`rm -rf`, direct-children-of-`base_dir/{server}`
      only, skips in-flight-owned trees, log-and-continue per server); explicit
      `$timeout`/`$tries` on all 13 job classes; wizard switched to
      create-at-dispatch (abandoned modal leaves zero rows; guard re-checked at
      dispatch). Verification reaper left as 17e shipped (started_at arm, safe under
      the new hard `$timeout`s). Zombie-reaped → re-dispatch-admitted wizard tests,
      sweeper log-and-continue test, migration reaper pin — each mutation-proven
      (red state demonstrated per test). Full deck green: pest 1702/1702 (6589
      assertions), phpstan, pint. **Residual (user decision, code-only round): ADR-0001
      amendment covering the restore/verification extension deliberately not written —
      the ADR's "all backup paths" title now understates shipped behavior until a
      follow-up doc task amends it.**
- [x] **17l — Once-per-day guard timezone math (P2-4).** (str-174, 596bc83)
      `CreateBackupJob.php:120-133` compares UTC-stored `started_at` against
      plan-timezone wall-clock boundaries — east of UTC double-dispatches, west of
      UTC skips a whole day. Fix: UTC-normalized window. Test required: non-UTC
      timezone matrix (east + west of UTC).
      Delivered: window boundaries derived in the plan tz then converted to UTC
      before the DB comparison, both arms (`started_at` + `created_at`);
      `Asia/Jerusalem` east + `America/Los_Angeles` west matrix tests, each pinned
      to the discriminating band (previous-UTC-day early-local run / yesterday-evening
      local run) with red state demonstrated against the unfixed guard — the first
      round's green-but-unfalsifiable tests were caught master-side and re-briefed
      (gaps.md r2). Full deck green: pest 1704, phpstan, pint.
- [x] **17m — Catch cron overflow in the scheduler loop (P2-5).** (str-175, 079d6e5)
      `CronSchedule::nextRun()` (`:45`) doesn't catch `getNextRunDate()`'s overflow
      throw; `CreateBackupJob.php:92-101` only handles `null` — one bad cron crashes
      the per-user loop every minute and every user after the offender is silently
      never scheduled. Fix: catch at the loop, skip that plan, log + surface. Test
      required: never-matching cron → other users still scheduled.
      Delivered: `getNextRunDate()` wrapped in the same `\Throwable` catch as the
      factory call (null contract unchanged, comments truthed up); warning log
      asserted; the review caught that the spec's `0 31 2 * *` example is an
      invalid hour rejected by the factory (dead test) and the real overflow case
      is `0 0 30 2 *` (factory-valid, unresolvable — reachable through the UI's
      factory-only save-time gate). Full deck green: pest, phpstan, pint.

### Can defer (remaining review findings — round 3 decision after batch 1)

- P2-1 (null `host_path` REQUIRED items silently dropped), P2-2 (daemon restart read
  as container exit → live container killed), P2-9 (unbounded measurement fan-out on
  the default queue — partially picked up by 17k's `$timeout` sweep), P2-10 (no
  `withoutOverlapping`/`onOneServer`), P2-12 (UI-only restore guard, wrong scope),
  P2-13 (`target_path` no `base_dir` assertion), P2-14 (nondeterministic advisory
  selection), P2-15 (ConnectionProbe trusts failed `lsblk`/`df`), P2-16 (hostname
  validation — pre-launch checklist), P2-17 (server-delete FK ordering), P2-18
  (notification failure flips COMPLETED→FAILED), P2-19 (prune loop aborts on first
  locked repo), and the P3/P4 tail.
