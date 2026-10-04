# Phase 18 — Full backup-pipeline review (design / bugs / gaps / holes) + end-to-end verification

Out-of-band review phase (2026-10-03), user-approved in chat. Produces **one written
report** (`docs/reviews/backup-pipeline-review-2026-10-03.md`) and **end-to-end tests**
(`tests/Feature/E2E/`). Changes **no application code** — findings are documented and
proven by tests, never fixed in this phase. Remediation is a separate, later phase.

The full mission brief is reproduced **verbatim in the appendix at the bottom of this
file** (recovered 2026-10-04 after the original 10/3 chat session was lost — it had
existed only in that transcript); taskwarrior annotations carry the per-task contract.

## Checklist

- [x] Backup pipeline review Part A — prior-finding reconciliation + seam hunt; draft report sections 1–4, 7–10 (p18a, task 4) (str-176, f02c05b)
- [x] Tier A e2e scenario suite — realistic-wire canned ServerExecutor + scenarios 1–20 (p18b, task 5) (str-179, 8fcb245)
- [x] Tier B live docker run (or documented runbook) + report assembly + verification block (p18c, task 6) (str-180, 8f3f1db)

## Task registry

| Tag | taskwarrior uuid | depends on |
|---|---|---|
| p18a | `6cdd5f97-ad72-48fd-8244-d4c5ac4198d5` | — |
| p18b | `9aa42822-2a9a-43b9-84b4-980d81f135c8` | p18a |
| p18c | `69b4c6de-499a-4eba-91b9-da9d6b3318f3` | p18b |

## Deliberately out of scope (per mission)

- Fixing any finding, however small — remediation is a separate session/phase.
- Creating taskwarrior remediation tasks or editing other build-order phase files.
- Editing frozen docs (`docs/architecture.md`, `CONTEXT.md`, `docs/adr/`) — a finding
  that needs a spec/ADR change is stated in the report and stops there.
- Tier B results may never be fabricated: Docker unusable ⇒ runbook only.

---

## Appendix — mission brief, verbatim (2026-10-03)

> Recovered 2026-10-04 from the original planning chat. This appendix is the canonical
> contract for p18a/p18b/p18c; worker `prompt.md` files are cut from it.

# Session: Full backup-pipeline review (design / bugs / gaps / holes) + end-to-end verification — REPORT + TESTS ONLY

## Scope boundary (read first)

This session produces **one written report** and **end-to-end tests**. It changes **no application code**.

You MUST NOT:
- Edit anything under `app/`, `config/`, `database/`, `resources/`, `routes/`, or `docs/*.md` spec files. If you find a bug, you document it and write a test that proves it. A fix is a separate session.
- Start fixing "while you're in there", however small. A one-line whitelist fix is still out of scope.
- Re-report findings that are already fixed. Verify each against the LIVE code first (see Required reading #5).
- Check off or edit any `docs/build-order/*.md` item.
- Commit.

You MAY add:
- `docs/reviews/backup-pipeline-review-2026-10-03.md` (the report).
- Test files under `tests/Feature/E2E/` and, only if needed, test-only helpers under `tests/Support/`. Test-only code may NOT live in `app/` (AGENTS.md: no executor stubs in production paths).

## Required reading (in this order)

1. `AGENTS.md` in full. These are the non-negotiable rules. Every finding that violates one must cite the rule number.
2. `docs/README.md`, then these exact spec sections:
   - `docs/backup-model.md` §1 (policy matrix, UNKNOWN blocks finalization, §1.1 provenance, §1.2 diffing) and §2 including **D1–D7** and the "Tracked gap" paragraph. This is the contract you are testing the code against.
   - `docs/backup-model.md` §3 (schedules, once-per-day guard, retention, preferred destination), and §4 (restore).
   - `docs/verification-model.md` §1–§4 (what the Recovery Score claims about a backup, and the staleness cap).
   - `docs/architecture.md` "Execution abstraction" (all host interaction through `ServerExecutor`).
   - `docs/adr/0001-orphan-reaper-and-create-queued-before-dispatch.md` including BOTH amendments (GF-34a, P1-7), and `docs/adr/0002-account-deletion-policy.md`.
3. `docs/engineering-review-2026-10-02.md` in full. **Warning: this file has been partially edited with "FIXED" annotations and some of that prose is inconsistent** (e.g. P1-1/P1-2 text). Treat it as a list of leads, not as ground truth about current state.
4. `docs/build-order/phase-17-engineering-review-remediation.md` (what was claimed fixed in 17a–17m, plus the "Can defer" list), `phase-16-post-audit-improvements.md`, and the backup-related rounds of `phase-7.5-gap-fill.md` (GF-6, GF-15, GF-17, GF-23, GF-25, GF-27, GF-32, GF-34, GF-35).
5. **The CURRENT state of every file you will judge. Do not trust any summary: not the review doc, not phase-file "Delivered" notes, not this prompt.** Read the live code for at least:
   - `app/Services/Backup/*` (BackupRunner, ResticWrapper, ResticJsonParser, ResticRepository, DatabaseDumpEngine, DatabaseContainerDetector, StaleInFlightBackupReaper) and `config/backup.php`
   - `app/Jobs/*` (RunBackupPlanJob, CreateBackupJob, CleanupOldBackupsJob, the Restore/Verification jobs, CollectStorageMeasurementsJob) and `config/horizon.php`, `bootstrap/app.php` schedule block
   - `app/Services/SshConnection.php`, `SshServerExecutor.php`, `app/Contracts/*`
   - `app/Services/BackupPlanBuilder.php`, `PlanFinalization.php`, `BackupPolicyResolver.php`
   - `app/Services/Restore/*`, `app/Services/Verification/*` (RecoveryScoreCalculator, RestoreTestRunner, reapers, sweepers)
   - `resources/views/pages/plans/⚡index.blade.php`, `pages/backups/⚡destinations.blade.php`, `pages/restores/⚡create.blade.php`
   - All migrations touching `backups`, `backup_plans`, `restores`, `verification_runs` (partial unique indexes, CHECK constraints)
   - Models' `$fillable` / `Fillable` attributes and policies for every model reachable from the above.
6. Precedent for report shape: `docs/engineering-review-2026-10-02.md`. Reuse its severity scale (P0 data loss / false recoverability claim / invariant defeat; P1 critical before production; P2 important; P3 improvement; P4 optional) and its "file:line evidence" discipline.
7. Precedent for test conventions: `tests/Feature/BackupRunnerTest.php` (canned executor helpers), `tests/Feature/RestoreRunnerTest.php` (`makeCrossHostRestoreRunner`), `PlanLatestBackupOrderingTest` and `RecoveryScoreNullsLastOrderingTest` (database-abstract ordering convention in `.ai/rules/general.md`), `CredentialLeakRegressionTest` (secret-sink pattern).

## The task

### Part A — Review (read-only analysis)

Trace the backup process end to end and hunt for bugs, gaps, holes, and design weaknesses at each seam:

    classification -> plan build -> finalize -> trigger (manual / scheduled / migration)
    -> QUEUED row -> dispatch -> adopt -> DB detection -> dumps -> restic init/backup
    -> snapshot verification -> manifest/notification/audit -> retention (forget --prune)
    -> restore of that snapshot -> verified restore -> Recovery Score

At minimum, examine these (each is a concrete tripwire, not an abstract topic):

1. **Wire contracts.** For every remote command the pipeline issues, compare what the code parses with what Docker / restic / GNU tools actually emit. The previous review's two worst bugs (P0-2 and the dead verification queue) shipped because fixtures encoded the wrong contract. List each command, the output shape the parser assumes, and whether a test uses a realistic sample.
2. **Silent success.** Anywhere a failure can be read as success or as an empty result: null exit status, failed `docker inspect` read as "container exited", empty detection lists, empty `snapshot_id`, paths silently filtered out (null `host_path`), partial dump sets, notification/audit exceptions after the row is already COMPLETED.
3. **Invariant enforcement.** For each of AGENTS.md rules 4–7 and backup-model §1/D6/D7, state where it is enforced (PHP only, or DB constraint) and whether any client-reachable path (Livewire public methods and properties, `update([$field => ...])`, `$fillable`) can bypass it.
4. **Concurrency and lifecycle.** One-in-flight guard vs. partial unique indexes, reaper vs. heartbeat, adoption fail-closed behaviour, worker death at every phase boundary, Horizon `timeout` / `tries` vs. the sum of per-phase poll budgets, scheduler overlap, the timezone window, `forget --prune` lock contention with running backups.
5. **Secrets.** Trace `RESTIC_PASSWORD`, `PGPASSWORD`, `MYSQL_*`, `AWS_*`, `B2_*` through every sink: exception messages, `manifest`, `Restore.error`, `VerificationRun.results`, audit context, `failed_jobs.exception`, logs, notifications. Staging-dir permissions on the target host.
6. **Injection and quoting.** Every place target-host-derived or user-derived strings reach a remote shell or `docker run` argv (`shellQuote` coverage, `:` in `-v`, spaces in paths, `sh -c` payloads).
7. **Truthfulness of the product's claims.** Does the Recovery Score or the UI ever say "protected / verified" when the snapshot content was not actually checked? (Cross-check `RecoveryScoreCalculator` against `verification-model.md` §2.)
8. **Tenant isolation.** Ownership scoping on every page and job that touches backups, destinations, restores, plans, audit entries.
9. **Operational visibility.** At 03:17 when a scheduled backup fails, stalls, or never starts, what does the user see? What does the operator see? Name every case where the answer is "nothing".
10. **Design.** Shallow modules, duplicated logic (e.g. multiple pollers, multiple "is this in flight" implementations), seams that make bugs likely, and abstractions that don't earn their complexity. Concrete candidates only, with the file paths involved. Do NOT propose an agent, RBAC, K8s, Proxmox API, or crowdsourced rules (AGENTS.md "not a session" list).

Also audit the **test suite** as a finding source: list tests whose fixtures or mocks would still pass if the code under test were wrong (mock-land), and which seams have no failure-path coverage.

### Part B — End-to-end verification (executable evidence)

Write e2e tests that drive the REAL production classes (`BackupRunner`, `ResticWrapper`, `DatabaseDumpEngine`, `DatabaseContainerDetector`, `CreateBackupJob`, `RunBackupPlanJob`, `CleanupOldBackupsJob`, `RestoreRunner`, `RestoreTestRunner`, `RecoveryScoreCalculator`). Never mock `BackupRunner` or the parsers. Mocking a layer is exactly how GF-25b shipped dead.

**Tier A (mandatory): realistic-wire canned executor.** A test-only `ServerExecutor` that answers by command pattern with output captured in the REAL formats (real `docker ps -q` ID lines, real `docker inspect --format '{{json .}}'` JSON, real `restic backup --json` line streams including the `summary` line, real `docker inspect ... .State` JSON for Running / exited / OOMKilled). It must record every command in order so tests can assert exact command shapes, and must fail loudly on any unexpected command. Run it through the real queue stack where the scenario is about dispatch/adoption (not `Queue::fake()` unless the scenario is purely about what gets dispatched).

**Tier B (conditional): live local run.** First check whether Docker is usable in this environment (`docker info`). If yes, build a test-only `ServerExecutor` that runs commands against the LOCAL docker daemon, with a throwaway MinIO container as the S3 destination and a throwaway Postgres container seeded with rows. Put these tests in a Pest group `e2e-live`, excluded from the default suite run. Then run the full real flow: init, dump, backup, snapshot listing, restore into a fresh dir, and compare restored bytes plus a `pg_restore --list` or row-count check on the restored dump. If Docker is NOT available, say so in the report, leave Tier B as a documented runbook (exact commands), and do NOT fabricate results.

Scenarios (each must be named and reported pass/fail; add scenarios if your review in Part A surfaces new risks):

1. Happy path: server with a Postgres container plus a bind-mounted volume; finalized plan; backup COMPLETED; manifest contains `snapshot`, `db_dumps` with status `ok`, and the dump file is actually among the snapshot's paths.
2. Detection with realistic output of 2+ running containers, one non-DB.
3. Two same-image DB containers: two distinct dump files, container names, and manifest entries; neither overwrites the other.
4. All detected DB dumps fail or are skipped: the run is FAILED (D4), never COMPLETED.
5. Dump env values containing spaces / `;` / `$(...)`: nothing executes; command is quoted.
6. Fresh repo: `restic cat config` non-zero then `restic init`. Existing repo: no init.
7. Remote command killed by signal (null exit status): treated as failure, row FAILED.
8. Container exits non-zero / exceeds budget: `docker kill` issued, FAILED with a distinct timeout reason, cleanup `rm -f` executed.
9. `docker inspect` transient failure mid-poll: the live container is NOT killed and the run is not marked FAILED prematurely.
10. Worker death: leave a RUNNING row with a stale heartbeat, then start a new run; the reaper clears it and the new run proceeds. Also a live row with a fresh heartbeat is NOT reaped even when `started_at` is older than the threshold. Stale QUEUED row is reaped; young QUEUED row blocks.
11. Racing dispatch for the same `(server, destination)`: exactly one run proceeds, the other gets a clean rejection (no 500).
12. Scheduler: two finalized plans on one server, so only the latest dispatches; once-per-day guard under an east-of-UTC and a west-of-UTC plan timezone; FAILED retries same day; COMPLETED and RUNNING block.
13. Plan with an unresolved/ASK item: cannot finalize; runner refuses a non-finalized plan; a crafted client call to the plans-page schedule action cannot set `finalized_at` / `blocked_reason`.
14. REQUIRED item with null `host_path`: must not be silently dropped (document actual behaviour whichever way it falls).
15. Nested / identical included paths: `LogicException` naming both paths.
16. Secret-leak sweep: after a FAILED run whose failure message embeds the command, assert none of `RESTIC_PASSWORD`, `PGPASSWORD`, `AWS_SECRET_ACCESS_KEY`, `B2_ACCOUNT_KEY` values appear in `manifest`, `Restore.error`, `VerificationRun.results`, audit rows, log output, or notification mail body.
17. Notification failure after success: a mailer exception on the success path must not flip a COMPLETED row to FAILED (document actual behaviour).
18. Retention: `forget --prune` command shape per server (`--host stratum-<serverId>`), and one locked repo does not abort retention for the other servers.
19. Restore of the snapshot from scenario 1 into a fresh directory (never in place), including FAILED-restore partial-tree teardown on the correct host.
20. Verified restore + Recovery Score: after scenario 1, the score's "persistent volumes" and "DB dump integrity" components are derived from snapshot content, not only plan state. Prove it by removing a path from the canned snapshot listing and showing the component drops. An in-flight (NULL `completed_at`) verification run must not be selected as "latest".

Where a scenario exposes a real bug: write the test asserting the CORRECT behaviour, run it, capture the failing output in the report as red-state evidence, then mark the test `->todo('FINDING-ID: <short reason>')` so the default suite stays green. Never weaken an assertion to make it pass.
Where a scenario passes: say so, and prove the test is falsifiable by naming one deliberate mutation that would turn it red (do not leave the mutation in the tree).

## Constraints (direct consequences of existing project rules)

- Every finding needs **file:line evidence from the live tree**. A claim you cannot confirm in source is dropped, not hedged. List dropped claims in a short "Considered and dropped" section.
- Do not infer; cite. Where the spec is silent or ambiguous, say which two readings are plausible, state which you chose and why, and label the finding "spec ambiguity" rather than "bug".
- Confidence numbers never gate behaviour (rule 5); UNKNOWN always asks (rule 7); policy is a pure function of `(data_nature, tier)` (rule 4); curated rules live in config only (rule 8); never restore in place (rule 9); generated scripts are review-only (rule 10). Any test or finding that implies the opposite is wrong.
- Fail loudly: do not write tests that swallow exceptions or default silently.
- Database-abstract tests: follow `.ai/rules/general.md`. SQLite cannot prove FK RESTRICT or NULLS FIRST/LAST ordering; assert the generated SQL text or use the pre-check pattern. Do not claim Postgres behaviour from a SQLite run.
- Pest `--filter` is a single regex: use alternation `--filter='A|B|C'`, never chained flags. Reconcile the reported test count with what you intended to run.
- Top-level helper functions in Pest files are process-global: grep sibling test files for an existing declaration before declaring one, and reuse existing helpers.
- Direct pest/phpstan invocations go through `timeout 100 php -d memory_limit=1G ./vendor/bin/pest --filter=<Name>`. The full suite is slow; do not run parallel suites.
- Do not touch the frozen docs (`docs/architecture.md`, `CONTEXT.md`, `docs/adr/`). If a finding needs a spec or ADR change, say so in the report and stop there.

## Report format (`docs/reviews/backup-pipeline-review-2026-10-03.md`)

1. **Executive summary**: strongest areas, the 3 to 5 findings that matter most, and what remains unknown (things you could not exercise: real SSH, real Horizon SIGKILL, Postgres-specific behaviour).
2. **Method and environment**: exact PHP binary path and version, Docker availability (Tier B ran / did not run and why), commit SHA reviewed (`git rev-parse HEAD`), working-tree cleanliness at start.
3. **Prior-finding reconciliation table**: every P0/P1/P2 from `engineering-review-2026-10-02.md` and every 17a–17m item, with status **VERIFIED-FIXED / PARTIALLY-FIXED / STILL-OPEN / REGRESSED / COULD-NOT-VERIFY**, each with file:line evidence from the live tree.
4. **New findings**, severity-ordered, each with: ID (`B2E-n`), severity, location, what happens, invariant or spec line violated, repro (test name or command), suggested fix sketch, test required. Then bucket every finding **must-fix / should-fix / idea** per the phase-14 convention.
5. **Scenario results table** (the 20 scenarios plus any you added): PASS / FAIL(finding ID) / NOT-RUN(reason), the test name, and the falsifiability mutation for passes.
6. **Failure matrix** for the backup process (failure, current behaviour, detected?, recoverable?, user impact), covering at least: worker dies at each phase, SSH drops after remote start, Docker daemon restarts, destination unreachable, disk full on the staging dir, repo locked, clock/timezone edge, Redis down at dispatch.
7. **Test-suite quality**: mock-land list and coverage holes.
8. **Design improvement candidates**: concrete modules/seams, the problem each solves, tradeoff, rough size. Say explicitly which are justified by a finding versus taste.
9. **Suggested remediation batching**: propose how the must-fix and should-fix items could be grouped into worker-sized tasks (names and dependencies only; do NOT create tasks or edit build-order).
10. **Considered and dropped**.

## Testing requirements

- All new tests live under `tests/Feature/E2E/`; names describe the scenario, e.g. `BackupE2eHappyPathTest`, `BackupE2eReaperHeartbeatTest`.
- Include for each: exact-command-shape assertions from the recorded command log (not just final status), a failure/fall-through case, and at least one edge a naive implementation would get wrong (e.g. container named like a DB but image is not; path that looks nested but isn't, such as `/data` vs `/database`).
- Report **before and after** counts: Pest passed / failed / skipped / todo / errors for the full default suite, plus the Tier B group separately if it ran. Name which previously-red or previously-unknown behaviours are now covered. Default suite must be green; new `->todo()` tests are counted separately.

## Verification block

Run and report exact output counts, not "tests pass":

    which php && php -v
    ./vendor/bin/pint --dirty --format agent
    ./vendor/bin/phpstan analyse --memory-limit=1G
    ./vendor/bin/pest

State the exact PHP binary path used every time (known environment-inconsistency risk across binaries). Report counts before your first change and after your last. If the baseline suite is already red before you touch anything, stop and report that instead of proceeding.

## Docs update instructions

- The only doc you create is the report file above. Do NOT edit `docs/build-order.md` or any phase file, and do not tick or add checklist items.
- If you establish a durable testing convention (e.g. the realistic-wire executor helper), document it in the relevant `.ai/rules/*.md` file in this session, since decisions must not live only in chat. If you are unsure which rules file, put it in `.ai/rules/general.md` under a short new heading.

## Commit instructions

Do not commit. Leave the report and new tests in the working tree for human review.
*(Planner note, 2026-10-04: superseded by the user's in-chat decision 2(b) — the master commits the report + tests at phase close; workers still never commit.)*

## Ending

End the session after delivering the report and the final verification numbers. Do not start fixing any finding, do not create taskwarrior tasks, and do not begin a remediation phase.
