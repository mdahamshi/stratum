# Audit — frozen docs vs code (2026-11-03)

Scope: the four frozen specs, read as one set against the implementation: `docs/architecture.md`,
`docs/classification-model.md`, `docs/backup-model.md`, `docs/verification-model.md`.
Read-only on code. Doc-stale findings were fixed inline by explicit user directive; every
code-divergence and ambiguous finding is recorded for a decision and was not edited.

Method: four parallel read-only sub-audits, one per doc — each enumerating every checkable claim
(entities, fields, enum values, signatures, numbers, ordered algorithms, flows, config keys,
migrations), verifying with graphify then direct reads, and reconciling the prior frozen-doc audit
(`docs/audits/2026-10-11-cleanup/10-docs-rules-drift.md`). The master re-verified every applied edit
by direct read of both sides. Evidence is `file:line` on the doc and the code.

Result: **41 findings — 29 doc-stale (fixed inline), 5 code-divergence (reported), 7 ambiguous
(reported).** All prior frozen-doc findings are closed.

## 1. Inline fixes applied (doc-stale)

| id | doc location | fix |
|---|---|---|
| ARCH-1 | `architecture.md:25` | Go-agent deferral pointer now names roadmap "Deliberately deferred" (Go agent); Phase 13 carries no such note (`roadmap.md:268-272,307`) |
| ARCH-3 | `architecture.md:48` | Discovery probe implementation adds `app/Services/ConnectionProbe.php`; `HostConnectionTester` is the pre-save check only (`ServerDiscoveryJob.php:95,115`; `HostConnectionTester.php:39`) |
| ARCH-4 | `architecture.md:56` | `dmidecode` replaced by `cat /sys/class/dmi/id/sys_vendor` + `cat /run/systemd/container` — world-readable, no sudo (`ConnectionProbe.php:36,42,95`) |
| ARCH-5 | `architecture.md:64` | Host-fact reader named as `EscalationResolver`, not the classification engine (`EscalationResolver.php:52,56`; `ClassificationEngine.php` has no `HostFact`) |
| ARCH-6 | `architecture.md:68` | Pool example/semantics: guest-visible VG/zpool names (e.g. `pve`, `rpool`); PVE-side names (`local-lvm`/`local-zfs`) are not exposed (`ProxmoxGuestDetector.php:29-33`) |
| CLASS-1 | `classification-model.md:27,33` | `UNRESOLVED` default policy is ASK, not REVIEW (`BackupPolicyResolver.php:80-82`; `backup-model.md:13`) |
| CLASS-2 | `classification-model.md:29` | `NOT_BACKABLE` probe is `stat -Lc '%F|%n'`, not `stat -c %F` (`StorageDiscoveryService.php:168`) |
| CLASS-4 | `classification-model.md:61` | Confidence example moved into the 50–75 LIKELY band (`WithinTierConfidenceAdjuster.php:18,64`; `HeuristicPatternMatcher.php:62-66`) |
| CLASS-5 | `classification-model.md:132` | App identity is matched on image name, never a process name (`ContainerMountParser.php:72,90`) |
| CLASS-8 | `classification-model.md:207-209` | Correction provenance FK describes the corrected row generally (UNKNOWN or LIKELY/CONFIDENT), not only the UNKNOWN resolution (`⚡classifications.blade.php:460-480`) |
| CLASS-9 | `classification-model.md:226` | Matchers are called by `ClassificationEngine`; `ClassificationRunner` persists (`ClassificationEngine.php:72-140`; `ClassificationRunner.php:46-48`) |
| BACKUP-1 | `backup-model.md:324` | Manual run-backup action lives on the server plan page, not the plans index (`⚡plan.blade.php:304,372`) |
| BACKUP-4 | `backup-model.md:114` | Dump container name uses the sanitized target container name, not an image slug (`DatabaseDumpEngine.php:108-109`) |
| BACKUP-5 | `backup-model.md:114` | Poll cadence is `backup.poll_interval_ms` (default 5s), not ~1s (`config/backup.php:28`; `RemoteContainerProbe.php:101`) |
| BACKUP-6 | `backup-model.md:120` | DB detection parses `docker ps -q` + `docker inspect --format '{{json .}}'` (`BackupRunner.php:483,492,516`) |
| BACKUP-7 | `backup-model.md:120` | Skip cases are non-derivable creds or a missing container ID; any network mode is supported by joining the target namespace (`DatabaseDumpEngine.php:49-81`) |
| BACKUP-8 | `backup-model.md:120,122` | Restic mounts each staging dir at its own absolute path (`-v <stagedir>:<stagedir>:ro`); `/dumps` and `/compose` are sidecar paths only (`ResticWrapper.php:144`) |
| BACKUP-9 | `backup-model.md:133` | Reaper stamps `completed_at` with the row's original start time, not `now()` (`InFlightReaper.php:129-137`) |
| BACKUP-10 | `backup-model.md:133` | Heartbeat-free window inventory updated: staging `mkdir -p` + two `docker ps`/`inspect` pairs + cleanup `rm -f` + `docker run -d` (`BackupRunner.php:132-145,483-529`) |
| BACKUP-11 | `backup-model.md:133` | Create-in-runner path is also used by migration fresh-backup mode (`RunMigrationJob.php:190`; `BackupRunner.php:122-124`) |
| BACKUP-12 | `backup-model.md:208` | Provisioning creates the row only; `restic cat config`/`init` happen at first backup run (`BackupRepositoryProvisioner.php:25-37`; `BackupRunner.php:164`) |
| BACKUP-13 | `backup-model.md:208` | Repository path derivation documented: `<path_prefix>/server-<id>` (or `server-<id>`) (`BackupRepositoryProvisioner.php:12-20`) |
| BACKUP-14 | `backup-model.md:206` | Form label and helper copy match the shipped Flux field (`⚡create.blade.php:284,296`; `⚡edit.blade.php:287,299`) |
| BACKUP-16 | `backup-model.md:235` | Explicit restore selection is capped at `restore.browse_max_selected` (default 50) (`RestoreRunner.php:180-184`) |
| VERIF-1 | `verification-model.md:34` | Persistent-volume condition is policy-scoped (`PERSISTENT` + `policy = required` at any tier) (`RecoveryScoreCalculator.php:121-126`; `BackupPolicyResolver.php:53-57`) |
| VERIF-2 | `verification-model.md:39` | DB integrity (20) folds into verified-restore alongside restore-safety (10) when N/A (`RecoveryScoreCalculator.php:350-356`) |
| VERIF-3 | `verification-model.md:32` | Backup-completed row reads the latest completed backup regardless of trigger (`RecoveryScoreCalculator.php:26-30`) |
| VERIF-5 | `verification-model.md:26` | Failure-reason capture and display documented (`RestoreTestRunner.php:160-162,430-449`; `⚡verification.blade.php:466-480`) |
| VERIF-6 | `verification-model.md:60` | §3 implementation pointer names `RestoreTestRunner` + `RestoreSafetyChecker` (`RestoreTestRunner.php:60,193,683`; `RestoreSafetyChecker.php:20`) |

## 2. Report-only findings

### Code-divergence — the code does not implement a normative doc claim

1. **ARCH-7 — advisory status lifecycle** (`architecture.md:142-153`): the doc specifies
   `RESTORE_VERIFIED` and `STALE` transitions; production writes only `DETECTED`,
   `SCRIPT_GENERATED`, `USER_CONFIRMED_RUN`. The verified-restore path records only the FK
   (`RestoreTestRunner.php:745`); nothing writes `RESTORE_VERIFIED` or `STALE`
   (`app/Enums/DiskLayoutAdvisoryStatus.php:10-11` has the cases; `⚡show.blade.php:80-81` leaves
   existing rows alone). Decision: implement the transitions, or amend the frozen lifecycle.
2. **CLASS-6 — wildcard confidence band** (`classification-model.md:144-145`): the doc requires
   pattern matches at 85–94; the config puts wildcard rules at 98–99 (`config/classification_rules.php:38-53,117-120`)
   and the matcher accepts 85–99 (`CuratedRuleMatcher.php:53-55`). `.ai/rules/classification.md:22`
   repeats the 85–94 band. Decision: re-band the rules, or amend the spec and rule file.
3. **CLASS-7 — anomaly flag** (`classification-model.md:194`): the doc requires a warning on the
   classification review screen when a CONFIDENT cache path shows zero growth over 30 days. No code
   path implements it; growth is consumed only by disk alerts
   (`StorageMeasurementStore::itemGrowthByMount`, `AlertEvaluator.php:59`). Decision: implement, or
   remove the claim.
4. **BACKUP-2 — pruned-backup migration guard** (`backup-model.md:313`): existing-backup mode is
   documented to require `pruned_at` null; the job boundary never reads it
   (`RunMigrationJob.php:138-168`; `RestoreRunner.php:335-353`), only the UI picker filters via
   `restorable()`. Decision: add the job-boundary guard.
5. **BACKUP-3 — cleared schedule timezone** (`backup-model.md:168`): clearing the field stores `''`
   (`⚡plan.blade.php:498-505`), while the scheduler uses `??` and then `setTimezone('')`
   (`DuePlanScheduler.php:68`; `CronSchedule.php:33-42`), which throws for an empty timezone.
   Decision: normalize `''` → `null` in the action, or treat `''` as inherit in the scheduler.

### Ambiguous — wording admits two readings; no edit made

1. **ARCH-2 — discovery ordering** (`architecture.md:41-42`): the arrow summary omits the
   once-per-run `docker system df -v` and runs `stat` after the `.backup-policy` read
   (`StorageDiscoveryService.php:255-260`). Summary vs. strict algorithm is unstated.
2. **CLASS-3 — EXPLICIT meaning** (`classification-model.md:41`): the tier table says EXPLICIT is
   user/app-declared intent, while §3.1 assigns EXPLICIT to the `NOT_BACKABLE` host fact
   (`NotBackablePathMatcher.php:46-50`). Internal spec tension, not a code violation.
3. **BACKUP-15 — review-pending persistence** (`backup-model.md:53`): "blocking ASK items recorded in
   `blocked_reason`" matches a finalization attempt (`PlanFinalization.php:55-61`), not the
   build-time row, where the field is null (`BackupPlanBuilder.php:399-425`;
   `PlanFinalizationTest.php:106`). Also omits unclassified/orphaned-REQUIRED blockers.
4. **VERIF-4 — "restic checksum verified"** (`verification-model.md:33`): the calculator proves the
   dump dir is in `snapshot_paths` (`RecoveryScoreCalculator.php:85-91`), from
   `restic snapshots --summary`, not a `restic check --read-data` result (`IntegrityRunner.php:87-88`).
5. **VERIF-7 — VM/LXC pass conditions** (`verification-model.md:50-56`): the doc describes direct
   operational evidence; the checker uses no-leak + health and a mount-outcome enum
   (`RestoreSafetyChecker.php:52-53,86`; `RestoreTestRunner.php:704-710`).
6. **VERIF-8 — "backed-up image"** (`verification-model.md:13`): the scratch container uses the
   current `Application.image` (`RestoreTestRunner.php:317`); no image is captured in the backup
   manifest, so the test is not pinned to the image version from backup time.
7. **VERIF-9 — "restore volumes + db"** (`verification-model.md:14`): the runner restores the
   snapshot and mounts volumes; it never imports `manifest.db_dumps`, so a logical dump is a
   restored file, not a loaded database (`RestoreTestRunner.php:137-146`; no `db_dumps` reference).

## 3. Prior-audit reconciliation

| prior finding | status | evidence |
|---|---|---|
| AUD-10-02 — `data_nature`/resolution order missing `NOT_BACKABLE` | CLOSED | `architecture.md:130` lists it; `classification-model.md:215-223` has step 0 + six matchers; `DataNature.php:10` |
| AUD-10-03 — `execute` signature missing `$timeoutSeconds` | CLOSED (frozen doc) | `architecture.md:13` matches `ServerExecutor.php:30`; residual `.ai/rules/services.md:23` is outside the frozen docs |
| AUD-10-04 — phantom `ClassificationRule` model | CLOSED | `architecture.md:107` lists `Classification`; no model exists; config table only (`classification-model.md:254`) |
| AUD-10-08 — `DiskLayoutAdvisory` field list | CLOSED | `architecture.md:144-148` matches `DiskLayoutAdvisory.php:19-25` + migrations |
| AUD-10-06 — `local-lvm` fallback rule vs backup-model | CLOSED | `.ai/rules/pages-servers.md:9` matches `backup-model.md` §5.2 and `ScriptGenerator.php:22-24` |
| AUD-10-09 — verification calculator "deferred" | CLOSED | `verification-model.md:41` says implemented; `RecoveryScoreCalculator.php:18` |
| AUD-08-04 — failed verification rows lacked a reason | CLOSED | `VerificationRunLifecycle.php:125-149`; task 539/540 extend capture + display |
| Prior "checked-clean `backup-model.md` §1/§5" | §5 clean; §1 partial | §1 now carries BACKUP-15 (ambiguous, review-pending wording) |

Adjacent drift found but **outside this audit's scope** (not fixed): `docs/roadmap.md:38` still says
"see Phase 13" for the Go agent while the note lives under "Deliberately deferred";
`.ai/rules/services.md:23` still shows the two-argument `execute`; `.ai/rules/classification.md:22`
repeats the 85–94 wildcard band (CLASS-6).

## 4. Checked-clean (condensed)

- **architecture** — stack versions; `ServerExecutor`/`CommandResult` signatures; per-server
  disconnect semantics; probe command list; host-fact fields and types; Proxmox detection location;
  storage sizing model (bind/volume/tmpfs, once-per-run `docker system df -v`, tmpfs unsized);
  data-flow classes; v1 non-goals; domain entities; enum members; three-layer boundaries;
  `DiskLayoutAdvisory` fields; `AuditLog` fields; no standalone `BackupRecommendation`.
- **classification** — `DataNature`/`Tier` members; policy matrix except the fixed UNRESOLVED row;
  six-step resolution order and matcher list; docker-label and `.backup-policy` mappings; LIKELY
  patterns/confidence constants; personal-correction scope and `path_signature`; escalation
  condition; correction logging fields; rule schema incl. `exclude_subpaths`; config-only rule table.
- **backup** — policy matrix; shared-mount and `plan_skip` early steps; UNKNOWN blocking; plan-item
  provenance; plan diffing; exclude subpaths; D1–D8 except the fixed items (transport, poll/kill,
  env contract, bootstrap, dump/compose staging, summary parsing, one-in-flight/reaper/cancel,
  scope, progress telemetry); scheduling/retention; permanent forget; restore presets and
  `include_paths` validation (except the added cap); purge cutoff; tree retention; migration
  M1–M5 (except BACKUP-2); run provenance (except the fixed file); savings model.
- **verification** — integrity vs verified-test split; scratch teardown/isolation/disk precheck;
  subject selection; runtime-env capture; mount mapping; verdict rules; component weights;
  modifiers (staleness cap, unknown penalty); worked examples 94/41; cadence and queues.

## 5. Record

- Date 2026-11-03, base `1e1e291`; docs-only diff (four files, 27 insertions / 25 deletions).
- No production, test, or config file changed; no gates run (docs-only change).
- Inline fixes were applied under the user's explicit "fix doc-stale inline" directive; every
  code-divergence and ambiguous finding above is untouched and awaits a decision.
- Audit passes were dispatched as four parallel read-only subagents; the master confirmed each
  applied edit by direct read of both the doc and the code.

## 6. Decisions and follow-ups (2026-11-03, user)

| finding | decision | artifact |
|---|---|---|
| CLASS-6 | Amend the confidence-band wording: a trailing glob over a known data dir counts as the 95–99 exact-path band; broader subpath patterns stay 85–94 | `classification-model.md` §2.2 + `.ai/rules/classification.md` |
| CLASS-7 | Remove the zero-growth anomaly claim; no roadmap entry | `classification-model.md` §3 |
| ARCH-7 | Implement both statuses | task-547 (`RESTORE_VERIFIED` from a passing safety run at `USER_CONFIRMED_RUN`), task-548 (`STALE` on a lost escalation condition) |
| ARCH-2, CLASS-3, BACKUP-15, VERIF-4, VERIF-7, VERIF-8, VERIF-9 | Clarified to shipped behavior | the four frozen docs |
| BACKUP-2 | Filed as a fix task | task-546 |
| BACKUP-3 | Filed as a fix task | task-545 |

The ARCH-7 `STALE` trigger is spelled out in `architecture.md`'s status paragraph (classification
changed, host no longer a Proxmox guest, or path no longer on the included disk).
