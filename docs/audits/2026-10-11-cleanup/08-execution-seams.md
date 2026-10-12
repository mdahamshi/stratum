## Method and searches

Scope: **execution seams — `ServerExecutor`, the queue jobs, the backup/restore/verify
runners, and the timeout chain that binds them.** The hunt is for places where host
work escapes the `ServerExecutor` contract, where a job outlives its queue reservation,
where a configured budget is not the budget actually enforced, where a failure reason is
dropped or persisted raw, and where a run's own heartbeat/reap contract is inconsistent
between the three pipelines.

Read-only: no production or test file was edited. `git status --porcelain` is clean
apart from this file.

Dedupe: `.scratch/phase-14a|14b|14c-findings.md`, `.scratch/test-audit-2026-10-08.md`,
`docs/audits/2026-10-11-cleanup/05-test-quality-vacuous-weak.md` and `06-…fixtures.md`,
`docs/build-order/phase-16-post-audit-improvements.md`, `phase-17-engineering-review-remediation.md`,
`phase-18-backup-pipeline-review.md`, `docs/engineering-review-2026-10-02.md`, and
`docs/reviews/backup-pipeline-review-2026-10-03.md` (the **B2E-\*** findings). The
following are *already reported* and are referenced, not re-litigated:
shipped **16a** (`SshConnection` throw-site secret redaction + tail scrubbing),
**16i/16i2** (scratch/restore-tree cleanup+isolation), **16j** (discovery-failure
surfacing), **16n** (orphan reaper for stale QUEUED rows); **B2E-2** (the verification
reaper force-fails live runs — `started_at` arm, no heartbeat, 7200s poll + 300s health
inside a 7200s job); **B2E-3** (stranded same-plan QUEUED row); **B2E-14**
(`RestoreTestRunner` persists raw exception text into `results.error`); **P2-3** (summed
phase budgets exceed the job timeout); **P2-7** (`SshServerExecutor` host-key check after
auth, `:62-70`); **P2-10** (no `withoutOverlapping`/`onOneServer` on the schedule);
**P2-12** (`RunMigrationJob` guard TOCTOU); the `CleanupOldBackupsJob` rethrow
(`phase-16-…:162-169`). The `restore()`-loses-heartbeat question is **dropped** in the
2026-10-03 review §10 and confirmed here as correct code (`RestoreRunner.php:89` omits
the id deliberately; `snapshotPaths` is SSH-read-bounded, not poll-bounded).

Searches run:

1. **Host-access sweep** — every `phpseclib` / `SSH2` / `->exec(` / `Process` /
   `proc_open` / `shell_exec` / `ssh ` reference across `app/`; each traced to whether
   it is inside `SshServerExecutor` (rule 1).
2. **Remote-parser sweep** — `jq`, `python`, `python3`, `perl`, `go run`, `ruby` across
   `app/Services` and `app/Jobs`, and every remote command string checked for a parser
   dependency (rule 2).
3. **Root-access sweep** — `root`, `sudo`, `whoami`, `id -u` across `app/`; every
   `ssh_user` validation rule and probe path checked (rule 3).
4. **Queue-reservation sweep** — every `ShouldQueue` class's `$timeout`/`$tries` and any
   `onConnection()`/`onQueue()`; each cross-checked against its connection's `retry_after`
   (`config/queue.php:67-83`).
5. **Budget-read sweep** — every `Config::get('*max_run_seconds'…)` call site, traced to
   the key's documented contract in `config/backup.php` / `config/restore.php`.
6. **Failure-persistence sweep** — every persistence sink that can receive a remote
   `->stderr` / `$e->getMessage()` (`backups.manifest`, `restores.error`,
   `verification_runs.results`, `audit_logs.details`) and whether `tailErrorOutput()` is
   applied on each path.
7. **Status-transition sweep** — every `status => …FAILED` write in the jobs and the
   `*Lifecycle` services, checked for whether the accompanying reason is written to the
   same row.

Negative results (recorded so the gaps are not re-audited): **P0-2 fixed** —
`BackupRunner::detectDatabases()` now lists containers with `docker ps -q` (hex ids), so
the container-id shape is no longer a bug; **P1-3 fixed** — `SshConnection` defaults a
missing exit status to `?? -1`; **the known-open dump-command quoting is now fixed** —
`DatabaseDumpEngine` composes the `sh -c` body through `shellQuote()` at every
interpolation, verified by building the composed `docker run` string
(`/tmp/opencode/cmd.txt`) and confirming every nested value is escaped (no new evidence to
add); **`servers.last_scan_error`** is populated only by the surfaced discovery-failure
path (16j) with `SshConnection`-redacted text, and **`failed_jobs.exception`** is the
framework serializer inheriting the same source-seam redaction — neither is a new sink;
`ResticWrapper` launch-failure messages are *not* a new sink because
`BackupRunner`/`RestoreRunner` wrap the caught `$e->getMessage()` in `tailErrorOutput()`
before persisting (`BackupRunner.php:199`, `RestoreRunner.php:176`); **no `jq`/`python`/
`perl`/`go`** appears in any remote command (`app/Services`, `app/Jobs`); the backup and
restore reapers already key their RUNNING arm on `updated_at` (heartbeat), unlike the
verification reaper (B2E-2).

---

### ID AUD-08-01 · bucket MUST-FIX · category: queue job outlives its `retry_after` reservation

· location: `config/queue.php:71` (`redis.retry_after` = `env('REDIS_QUEUE_RETRY_AFTER', 90)`),
`app/Jobs/CollectStorageMeasurementsJob.php:29` (`public int $timeout = 3600;`, no
`onConnection`/`onQueue`), `app/Jobs/RecordDailyMetricsJob.php:32` (`public int $timeout = 300;`,
no `onConnection`/`onQueue`), against `config/queue.php:80` (`redis-long.retry_after` = 7500).

· evidence: both jobs ride the default `redis` connection (`.env` sets
`QUEUE_CONNECTION=redis`; neither job overrides the connection), whose `retry_after` is
**90s**, while each job's own `$timeout` is larger (3600s and 300s). The codebase already
knows this exact hazard: `app/Jobs/ServerDiscoveryJob.php:86-88` comments that discovery
must route onto `redis-long` *"so a long discovery run is never re-reserved/duplicated by
the default 90s retry_after on the redis connection."* `CollectStorageMeasurementsJob` is
a **scheduled hourly** job that measures the entire fleet inline — `processUser()` loops
every `CONNECTED` server for every user (`:80-128`), no child dispatch — so a re-reserved
copy runs concurrently against the same hosts for up to an hour. `RecordDailyMetricsJob`
is idempotent per day (`:31` `"updateOrCreate is idempotent per day"`), so its duplicate
is lower-harm but still occurs.

· impact: the same logical run is executed by two workers at once; for the measurement
job that is duplicate SSH/`df`/`du` load across the whole fleet and a double
`AlertEvaluator::evaluate()` per server (the alert dedup window in `AlertEvaluator`
prevents a double alert, so the observable harm is concurrent host load and wasted
worker capacity, not a duplicate alert). The mechanism is deterministic and matches the
footgun the repo documents in `ServerDiscoveryJob`.

· proposed fix: route both jobs onto `redis-long` (or set `retry_after >
max($timeout)` for the connection they use), mirroring `ServerDiscoveryJob::onConnection`.

· size: S · depends-on: none · confidence: VERIFIED (mechanism + repo's own comment);
harm LIKELY.

---

### ID AUD-08-02 · bucket SHOULD-FIX · category: configured budget is not the budget enforced

· location: `config/restore.php:67-76` (`restore.max_run_seconds`, documented as the
restore poll budget), read only by `app/Services/Restore/StaleInFlightRestoreReaper.php:56`
(as the reap fallback); the actual restore/verify poll ceiling is
`config/backup.php` `max_run_seconds` via `app/Services/Backup/ResticWrapper.php:392`
and `app/Services/Backup/DatabaseDumpEngine.php:127,282`.

· evidence: `restore.max_run_seconds` is declared in the restore config with a docblock
describing it as the run budget, but `grep` across `app/` shows its only consumer is the
stale-run reaper's threshold fallback — no runner reads it. The restore and restore-test
poll loops both read `Config::get('backup.max_run_seconds', 7200)`. So the knob an
operator would set to bound restore duration instead only moves *when a live restore is
declared orphaned* — the budget arithmetic that makes this dangerous is **B2E-2**.

· impact: setting `RESTORE_MAX_RUN_SECONDS` below the real (backup) budget does not
shorten restores; it makes the reaper force-fail still-running restores earlier than the
runner will ever stop. The config surface is untruthful about what it controls.

· proposed fix: either wire `restore.max_run_seconds` into the restore/verify poll
budgets (`ResticWrapper::pollContainer` / `DatabaseDumpEngine::pollContainer`) or rename
it to `restore.reap_threshold_seconds` and document that the operational budget is
`backup.max_run_seconds`.

· size: S · depends-on: B2E-2 (budget arithmetic) · confidence: VERIFIED.

---

### ID AUD-08-03 · bucket SHOULD-FIX · category: raw remote stderr persisted into a user-visible sink (new sink in the B2E-14 class)

· location: `app/Services/Backup/DatabaseDumpEngine.php:117`
(`'reason' => "Failed to launch dump container: {$launchResult->stderr}"`) and `:355`
(`'reason' => 'Failed to launch pg_restore sidecar: '.$launchResult->stderr`). The reasons
propagate into `backups.manifest.db_dumps[].reason` (and the integrity-check result),
both persisted on the backup row.

· evidence: two launch-failure branches embed `$launchResult->stderr` verbatim with no
`tailErrorOutput()`. This is the same class as **B2E-14** (which covers
`RestoreTestRunner.php:186-193`), but a **different sink and a different runner**, and it
sits on the *backup* path — the one the 2026-10-03 review's §10 only dismissed for the
*log* sink, not for the manifest column persisted here. The composed `docker run` command
carries `-e KEY='…'` credential env vars, so a malformed/rejected launch can echo
command text into `stderr`.

· impact: raw remote stderr (possibly including a credential-bearing command fragment,
and regardless, unbounded remote noise) is retained on the backup row where the UI
renders it — the same defense-in-depth gap B2E-14 flags, at a second location.

· proposed fix: wrap both `$launchResult->stderr` values in
`ResticJsonParser::tailErrorOutput()` for parity with `BackupRunner`/`RestoreRunner`.

· size: S · depends-on: none (same class as B2E-14) · confidence: VERIFIED (code);
reachable secret SUSPECTED / LATENT.

---

### ID AUD-08-04 · bucket SHOULD-FIX · category: FAILED run row carries no failure reason

· location: `app/Services/Verification/VerificationRunLifecycle.php:112-129`
(`handleFailure` flips `status` to FAILED, writes `completed_at`, but never writes the
reason onto the run), versus the docblock at `:95` (*"flip to FAILED, write error tail"*)
and the inline comment at `:133` (*"keep error tail"*); the message survives only in the
audit row (`:157`) and the application log (`:138`).

· evidence: all three FAILED transition arms (RUNNING `:112`, QUEUED-with-`started_at`
`:118`, PASSED `:124`) update only `status` + `completed_at`. `VerificationRun.results`
is a JSON column and is not touched; the reaper, by contrast, writes
`results.error` directly. The one live PASSED→FAILED path is
`RunVerificationJob.php:97` — `RecoveryScoreCalculator::calculate()` throwing after the
runner reported success — so a user inspecting that row sees `status = FAILED` while
`results` still describes a successful restore.

· impact: a FAILED verification run has no operator-visible reason on the row, and in the
PASSED→FAILED case the details actively look successful; the reason is only discoverable
by joining `audit_logs`. `docs/verification-model.md` treats FAILED as a real
restore-tried-and-failed outcome, which requires the row to say why.

· proposed fix: in each FAILED arm of `handleFailure`, merge
`['error' => $e->getMessage()]` into `results` (or add an `error` column) alongside the
status flip.

· size: S · depends-on: none · confidence: VERIFIED (code fact); impact LIKELY.

---

### ID AUD-08-05 · bucket IDEA · category: unscrubbed exception fallback persisted to `restores.error`

· location: `app/Jobs/RunRestoreJob.php:89`
(`'error' => $restore->fresh()->error ?? $e->getMessage()`).

· evidence: the safety-net catch persists the throwable's raw message when the row has no
prior error, unlike `RestoreRunner.php:176`, which wraps the tail in
`tailErrorOutput()`. The 2026-10-03 review §10 dropped the *job-level log-line* variant of
this concern (source-seam redaction covers it), but this is a **row write**, not a log
line, so it is a parity gap rather than the dropped case.

· impact: defense-in-depth only; `SshConnection::exec()` already redacts at the source,
so no reachable secret vector today — but the fallback bypasses the tail-scrubbing pass
the runner applies.

· proposed fix: wrap the fallback in `ResticJsonParser::tailErrorOutput()` for parity
with `RestoreRunner`.

· size: S · depends-on: none · confidence: VERIFIED (code); secret reachability LATENT.

---

### ID AUD-08-06 · bucket IDEA · category: serializing a container-resolved collaborator into a job

· location: `app/Jobs/RunVerificationJob.php:46,53` (constructor `app(VerificationRunLifecycle::class)`
stored as a `protected` property on a `SerializesModels` job).

· evidence: the lifecycle is resolved from the container in the constructor and held as a
property, so it round-trips through queue serialization (`SerializesModels` serializes
non-public properties too). It is currently stateless
(no properties), so reconstruction is benign today; the smell is that a future injected
dependency or piece of state would be rehydrated stale on the worker, and the job also
cannot be constructed outside a Laravel container.

· impact: none today; a latent swap service into the lifecycle undetected later.

· proposed fix: resolve `VerificationRunLifecycle` as a `handle()` method parameter
(the pattern every other job in this slice uses) instead of a constructor property.

· size: S · depends-on: none · confidence: VERIFIED (code); impact IDEA.

---

### ID AUD-08-07 · bucket IDEA · category: invariant gap — dedicated non-root SSH user is not enforced

· location: `app/Http/Requests/StoreServerRequest.php:66`
(`'ssh_user' => ['required', 'string', 'max:255']`); no probe of `whoami`/`id -u` anywhere
in `app/`.

· evidence: AGENTS.md rule 3 requires "a dedicated non-root user with `docker` group
membership… never SSH as root". The validation accepts any non-empty string up to 255
chars, including `root`, and nothing in the connect path detects a root session. This is
the rule-3 gap recorded in the invariant sweep below; the rest of rule 3 (narrowly scoped
sudo, no blanket root session) is honored — commands run as the configured user and there
is no `sudo su`/root-shell anywhere in `app/`.

· impact: an operator can point Stratum at a root SSH user and the product will not warn
or refuse, violating the deployment posture the architecture doc fixes as non-negotiable.

· proposed fix: reject `root` in `serverRules()` (and/or fail the connection when a
`id -u` probe returns `0`), with the rule-3 rationale in the validation message.

· size: S · depends-on: none · confidence: VERIFIED (absence); impact LIKELY.

---

## AGENTS.md invariant sweep (rules 1–3)

- **Rule 1 — all host interaction through `ServerExecutor`.** **PASS.** Every remote
  command in `app/` goes through `ServerExecutor::execute()`; the only other `phpseclib`
  user is `app/Services/SshKeyGenerator.php`, which generates a local keypair and performs
  no host interaction. No controller/job/service opens its own SSH session.
- **Rule 2 — parse on the Laravel side, never on the host.** **PASS.** No command in
  `app/Services` or `app/Jobs` references `jq`, `python`, `python3`, `perl`, or `go`;
  Docker listings use `--format '{{json .}}'` and are parsed by `ResticJsonParser` /
  the `*Par`sers in PHP.
- **Rule 3 — never SSH as root by default.** **GAP (AUD-08-07).** Commands execute as
  the configured non-root `ssh_user` and there is no root shell or blanket `sudo`
  anywhere in `app/`; but `ssh_user` accepts and does not probe for `root`.

## Bucket-count summary

**MUST-FIX: 1** — `CollectStorageMeasurementsJob` (and, benignly, `RecordDailyMetricsJob`)
ride the default `redis` connection whose 90s `retry_after` is far below their own
`$timeout`, so a still-running job is re-reserved and executed a second time concurrently
across the whole fleet — the exact hazard the repo already routes around for
`ServerDiscoveryJob` (AUD-08-01). **SHOULD-FIX: 3** — `restore.max_run_seconds` is a
documented budget that no runner reads, so it only moves the reap threshold instead of
bounding restores (AUD-08-02); `DatabaseDumpEngine` persists raw remote `stderr` into the
manifest reason, the same class as B2E-14 with a new, backup-path sink (AUD-08-03); and
`VerificationRunLifecycle::handleFailure` flips a run to FAILED without writing the reason
onto the row, so a FAILED run can still read as a success (AUD-08-04). **IDEA: 3** — the
`RunRestoreJob` catch persists an unscrubbed throwable message into `restores.error`
(AUD-08-05); `RunVerificationJob` serializes a container-resolved collaborator into the
job (AUD-08-06); and the root-SSH invariant is unenforced at the validation layer
(AUD-08-07). Deliberately **not** reported: the shipped redaction/cleanup findings 16a and
16i/16i2, 16j and 16n; the verification heartbeat/`started_at` reap and budget arithmetic
(B2E-2/B2E-3/B2E-14/P2-3, referenced with AUD-08-03 as a genuinely new sink), P2-7,
P2-10, P2-12, and the deferred `CleanupOldBackupsJob` rethrow.
