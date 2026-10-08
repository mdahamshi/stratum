# Phase 14b: Architecture / Deep-Modules Audit Findings

## Shallow Modules

### #1 CreateBackupJob
- **One-sentence job**: Scheduled job that finds due backup plans per server and dispatches RunBackupPlanJob with QUEUED row identities.
- **Proposed entry-point files**: `app/Jobs/CreateBackupJob.php` (the `handle()` method, lines 50–249)
- **What it would hide**: The complex orchestration of user-ID resolution (lines 68–75), plan filtering by schedule status (lines 79–107), cron due-gate evaluation against today in the plan's timezone (lines 115–129), once-per-day window guard checking for runs already started or queued today (lines 149–166), preferred destination resolution (lines 179–191), stale-in-flight reaper invocation (line 214), QUEUED row creation with partial unique index violation handling (lines 220–238), and dispatch to RunBackupPlanJob (line 241). The job's public interface (constructor `?int $userId` + `handle(): void`) is minimal, but the `handle()` method's implementation leaks every scheduling policy detail — a modifier to the cron due-gate, the window guard logic, or the reaper timing ripple‑effects requires changing the job and re‑educating any caller.
- **Concrete evidence (file:line) of today's shallowness**:
  - Cron due-gate: `CreateBackupJob.php:115-129` — `CronSchedule::nextRun()` compared against `$now` to determine if the plan is due
  - Once-per-day window guard: `CreateBackupJob.php:149-166` — DB query for runs started/queued within the current day window
  - Preferred destination: `CreateBackupJob.php:179-191` — `$server->resolvablePreferredDestination($user)` call
  - Stale reaper: `CreateBackupJob.php:214` — `app(StaleInFlightBackupReaper::class)->reap($server, $destination)`
  - QUEUED creation + dispatch: `CreateBackupJob.php:220-241` — `Backup::create()` + `RunBackupPlanJob::dispatch()`
- **Phase-14a linkage**: P14A-5 (Global vs Per-Plan Schedules — must-fix). The job's cron due-gate and once-per-day logic are the exact code points responsible for the drift between roadmap.md's global‑schedule depiction and the code's per‑plan schedule configuration. Refactoring this job into a service would make the per‑plan scheduling explicit and close the gap identified in P14A-5.
- **Effort estimate**: **M** (moderate) — extracting the orchestration logic into a dedicated service class is mechanical but requires careful preservation of the unique-violation guard, the once‑per‑day cache key, and the reaper timing. The job‑to‑service boundary is well‑understood in this codebase.

### #2 RecoveryScoreCalculator
- **One-sentence job**: Calculates a recovery score (0–100) for a server across six component scores and two modifiers.
- **Proposed entry-point files**: `app/Services/Verification/RecoveryScoreCalculator.php` (the `calculate()` method, lines 224–270)
- **What it would hide**: The six component scores (`backupCompletedScore`, `dbDumpIntegrityScore`, `persistentVolumesScore`, `derivedExcludedScore`, `restoreSafetyScore`, `verifiedRestoreScore`) and two modifier applications (`checkStalenessCap`, `calculateUnknownDataPenalty`) are each extracted as independent methods, but the `calculate()` orchestrator (lines 224–270) exposes their combined weighted sum, staleness cap at `min(total, 50)`, and unknown-data penalty at `min(15, floor(percent/5))` through the returned `RecoveryScore` object's fields. A caller who only knows the public `calculate(Server): RecoveryScore` interface must still understand each component's weighting, the null‑safety patterns, and the modifier logic to interpret the total — the implementation details leak through the scored object.
- **Concrete evidence (file:line) of today's shallowness**:
  - `backupCompletedScore()` / `dbDumpIntegrityScore()` / `persistentVolumesScore()` / `derivedExcludedScore()` — each uses the identical `orderByRaw('completed_at desc nulls last, id desc')` pattern (lines 29–33, 41–45, 89–92, 106–108) to find the latest completed backup, duplicating the staleness‑ordering concern
  - `checkStalenessCap()` (lines 292–313) repeats the same `orderByRaw` pattern for the latest restore test
  - `verifiedRestoreScore()` (lines 203–212) repeats it again for the latest restore test
  - `calculateFoldedWeight()` (lines 344–361) calls `dbDumpIntegrityScore()` and `restoreSafetyScore()` as folded‑weight modifiers, exposing the inter‑component dependency
- **Phase-14a linkage**: P14A-4 (Recovery Score components implementation — idea). The calculator already implements all six components per spec, but the duplicated `orderByRaw` patterns (identified in P14A-4's code evidence) are a maintenance liability. Consolidating the staleness‑ordering concern into a single protected method would reduce drift risk and make the staleness cap / unknown‑data penalty formulas easier to verify against the worked examples (94/100 and 41/100).
- **Effort estimate**: **S** (small) — extract the `orderByRaw('completed_at desc nulls last, id desc')` pattern into a protected `latestCompletedBackup(Server $server)` method and a `latestCompletedRestoreTest(Server $server, ?BackupPlan $plan)` method; update all call sites.

### #3 SshServerExecutor
- **One-sentence job**: SSH‑based implementation of ServerExecutor that runs commands, verifies host keys, and manages cached connections.
- **Proposed entry-point files**: `app/Services/SshServerExecutor.php` (the `execute()` method, lines 51–96)
- **What it would hide**: The `execute()` method's implementation (lines 51–96) directly uses phpseclib's `SshConnection` (line 26), handles TOFU host‑key verification inline (lines 68–70), caches connections per server (line 72), and throws connection/authentication/host‑key/timeout exceptions that are SSH‑specific. The `ServerExecutor` interface (defined in `app/Contracts/ServerExecutor.php`) declares `execute(Server, string, ?int): CommandResult`, but the concrete class reveals SSH‑details — the `verifyHostKey()` method (lines 107–125) stores fingerprints on the Server model, the `privateKey()` method (lines 197–206) reads from `UserSshKey` relation, and the `identity()` method (lines 177–184) constructs cache keys from `ssh_user|ssh_key_id`. A caller programming to the `ServerExecutor` interface still needs SSH‑domain knowledge (host‑key trust‑on‑first‑use, credential lookup paths, per‑server connection caching) that should be encapsulated.
- **Concrete evidence (file:line) of today's shallowness**:
  - `execute()` (lines 51–96) — directly calls `$this->ssh->connect()`, `$this->ssh->authPublicKey()`, `$this->ssh->exec()`, `$this->ssh->readStream()`, `$this->ssh->getExitStatus()` — the caller must know phpseclib's API
  - `verifyHostKey()` (lines 107–125) — stores fingerprint on `Server::host_key_fingerprint` (line 115), tying the executor to the Eloquent model layer
  - `privateKey()` (lines 197–206) — reads `$server->sshKey->private_key`, exposing the SSH key relation as part of the executor's implementation
  - `identity()` (lines 177–184) — caches based on `md5($server->ssh_user.'|'.($server->ssh_key_id ?? 'none'))`, leaking key‑management details into the cache key
- **Phase-14a linkage**: P14A-1 (ServerExecutor::disconnect() contract — idea). The disconnect() method was added to the interface so host code can release individual server connections through the abstraction. SshServerExecutor implements it correctly (line 134), but the `execute()` method's direct phpseclib calls and the `identity()`/`privateKey()` methods' reliance on Server model relations mean the SSH‑specific details are not fully hidden behind the interface. A deeper abstraction would encapsulate the connection lifecycle and credential resolution, making the concrete class a pure adapter.
- **Effort estimate**: **L** (large) — would require introducing a credential resolver abstraction and a connection manager abstraction; the SshServerExecutor would become a thinner adapter, but the SSH-specific details (host-key TOFU, key decryption) would need a new layer.

---

## Awkward Seams

### #1 BackupPlanBuilder bypasses ClassificationEngine
- **One-sentence job**: Builds a backup plan from a server's storage items, resolving policy and applying dedupe logic.
- **Proposed entry-point files**: `app/Services/BackupPlanBuilder.php` (the `build()` method, lines 36–359, specifically line 88)
- **What it would hide**: The plan builder currently resolves classification via `$item->classifications()->latest('id')->first()` (line 88) instead of delegating to `ClassificationEngine::resolve()`. This creates a parallel classification resolution path that exists entirely outside the engine's 5‑step (§3.1) ordering. If the classification resolution order or any matcher logic changes, the plan builder's independent query would drift out of sync, producing plans with incorrect policies, data_nature/tier assignments, or inclusion decisions.
- **Concrete evidence (file:line) of today's seam**:
  - `BackupPlanBuilder.php:88` — `$classification = $item->classifications()->latest('id')->first();`
  - `ClassificationEngine::resolve()` (lines 59–130) — the authoritative 6‑step resolution (NOT_BACKABLE → EXPLICIT metadata → UserCorrection → CuratedRule → HeuristicPattern → UNKNOWN)
- **Phase-14a linkage**: P14A-2 (Dual‑field model implementation — idea). The classification engine's resolution order operates on both `data_nature` and `tier` independently (classification-model.md §0.1). The plan builder's line-88 query only retrieves the latest Classification row without guaranteeing the same resolution order, potentially producing (data_nature, tier) pairs that the BackupPolicyResolver would reject or map incorrectly. Aligning the plan builder to use `ClassificationEngine::resolve()` would enforce the dual‑field model consistency that P14A-2 already validates at the spec level.
- **Effort estimate**: **M** (moderate) — replace the `$item->classifications()->latest('id')->first()` query with a call to `ClassificationEngine::resolve($item, $userCorrections)`, passing any user corrections available at the call site. The `BackupPlanBuilder` constructor would need a `ClassificationEngine` dependency injected, and the `build()` method signature would change to accept user corrections.

### #2 CreateBackupJob direct DB queries for user resolution
- **One-sentence job**: Finds due backup plans and dispatches RunBackupPlanJob.
- **Proposed entry-point files**: `app/Jobs/CreateBackupJob.php` (the `resolveUserIds()` method, lines 68–75)
- **What it would hide**: The `resolveUserIds()` method (lines 68–75) directly queries `User::query()->pluck('id')` to resolve all user IDs when no explicit `$userId` is given. This bypasses any user‑filtering logic that might belong in a user‑service or authorization layer. If the application later introduces tenant‑scoped user contexts, service‑level user resolution, or audit logging of who triggered a backup, the job's direct Eloquent query would be the seam that callers reach around rather than going through a proper boundary.
- **Concrete evidence (file:line) of today's seam**:
  - `CreateBackupJob.php:70-74` — `return array_values(User::query()->pluck('id')->map(fn ($id): int => (int) $id)->all());`
  - Compare with `App\Services\UserService` (not yet extracted) — the job reaches around any future user service layer.
- **Phase-14a linkage**: No direct 14a linkage — this is a proactive seam‑preservation finding. The job's current direct query works within the existing single‑tenant architecture, but extracting the user resolution into a service would future‑proof against potential RBAC or multi‑tenant changes flagged in later phases.
- **Effort estimate**: **S** (small) — move the user‑ID resolution logic into a small service or repository class; update the job to depend on that service instead of direct Eloquent queries.

### #3 Direct model manipulation in verification jobs
- **One-sentence job**: Executes verification runs (adoption of QUEUED rows, runner invocation, score calculation).
- **Proposed entry-point files**: `app/Jobs/RunVerificationJob.php` (lines 87–101, 98–101, 129–156) and `app/Jobs/RunVerificationNowJob.php` (lines 78–84, 79–83)
- **What it would hide**: Verification jobs directly update verification run status, `started_at`, `completed_at`, and `results` fields on the `VerificationRun` model (e.g., `RunVerificationJob.php:98-101` updates status to RUNNING with `started_at`, `RunVerificationJob.php:129-156` handles FAILED/RUNNING/QUEUED state transitions after runner throws, `RunVerificationNowJob.php:78-84` sets status to QUEUED). The runner services (`RestoreTestRunner`, etc.) own the semantic rules for these state transitions, but the jobs duplicate the transition logic — specifically the race‑guard + adoption pattern and the post‑run failure classification. If the runner's state‑transition semantics change (e.g., a new run kind or a modified failure path), the jobs would need symmetric updates, creating a seam where callers reach around the runner.
- **Concrete evidence (file:line) of today's seam**:
  - `RunVerificationJob.php:98-101` — `$verificationRun->update(['status' => VerificationRunStatus::RUNNING, 'started_at' => now()])`
  - `RunVerificationJob.php:129-156` — multi‑branch FAILED/RUNNING/QUEUED status determination after runner throws
  - `RunVerificationNowJob.php:78-84` — `VerificationRun::create([...'status' => VerificationRunStatus::QUEUED...])`
- **Phase-14a linkage**: P14A-4 (Recovery Score components implementation — idea). The verification run state transitions directly affect when and how RecoveryScoreCalculator.calculate() is called (RunVerificationJob.php:116). The duplicated state‑transition logic between the jobs and the runners creates a drift risk: if the cadence or staleness‑window logic in the calculator changes, the jobs' manual status checks might not align, leading to incorrect RecoveryScore calculations. Aligning the jobs to delegate all status transitions to the runner services would close this seam.
- **Effort estimate**: **M** (moderate) — refactor the jobs to let the runner services own all state transitions, introducing a small interface or protocol that the jobs call instead of writing directly to the model.

---

## Duplicated Logic

### #1 Staleness‑ordering pattern across RecoveryScoreCalculator
- **Same domain rule**: Finding the latest completed backup or restore test via `ORDER BY completed_at DESC NULLS LAST, id DESC`.
- **Site 1**: `backupCompletedScore()` — `Backup::query()->where('server_id', $server->id)->where('status', BackupStatus::COMPLETED)->orderByRaw('completed_at desc nulls last, id desc')->first()` (lines 29–33)
- **Site 2**: `dbDumpIntegrityScore()` — identical `orderByRaw` pattern (lines 41–45)
- **Site 3**: `persistentVolumesScore()` — identical pattern (lines 89–92)
- **Site 4**: `derivedExcludedScore()` — identical pattern (lines 106–108)
- **Site 5**: `checkStalenessCap()` — identical pattern for latest restore test (lines 295–300)
- **Site 6**: `verifiedRestoreScore()` — identical pattern again (lines 203–208)
- **What breaks when they diverge**: If the ordering intent changes (e.g., include RUNNING backups with a filter, or change the tie‑breaker from `id` to something else), all six sites must be updated consistently. A missed update would produce a stale "latest" backup, cascading into wrong component scores, an incorrect staleness cap, and a corrupted Recovery Score total — potentially off by 20–50 points on a 100‑point scale.
- **Concrete evidence (file:line)**:
  - `RecoveryScoreCalculator.php:29-33` (backupCompletedScore)
  - `RecoveryScoreCalculator.php:41-45` (dbDumpIntegrityScore)
  - `RecoveryScoreCalculator.php:89-92` (persistentVolumesScore)
  - `RecoveryScoreCalculator.php:106-108` (derivedExcludedScore)
  - `RecoveryScoreCalculator.php:295-300` (checkStalenessCap)
  - `RecoveryScoreCalculator.php:203-208` (verifiedRestoreScore)
- **Phase-14a linkage**: P14A-4 (Recovery Score components implementation — idea). The code evidence already notes that all six components are implemented per spec and the worked examples match, but the duplicated `orderByRaw` pattern is a latent maintenance risk. Consolidating this into a single protected method would make the staleness cap and unknown‑data penalty formulas easier to verify against the §5 worked examples and reduce the chance of drift between the staleness window and the "latest" query.
- **Effort estimate**: **S** (small) — extract `latestCompletedBackup(Server $server)` and `latestCompletedRestoreTest(Server $server, ?BackupPlan $plan)` protected methods; replace all six call sites.

### #2 Backup policy resolution: BackupPolicyResolver vs BackupPlanBuilder::includedFromPolicy
- **Same domain rule**: Mapping a (data_nature, tier) pair to a backup policy, and mapping a Policy to an included boolean.
- **Site 1**: `BackupPolicyResolver::resolve(DataNature, Tier): Policy` (app/Services/BackupPolicyResolver.php:42-91) — the complete (data_nature, tier) → policy matrix with 24 rows + guard clauses.
- **Site 2**: `BackupPlanBuilder::includedFromPolicy(Policy): bool` (app/Services/BackupPlanBuilder.php:456-462) — maps Policy to included boolean: REQUIRED/REVIEW → true, EXCLUDE/ASK → false.
- **What breaks when they diverge**: The `BackupPlanBuilder::build()` method (line 103) calls `$this->resolver->resolve($classification->data_nature, $classification->tier)` to get the policy, then calls `$this->includedFromPolicy($policy)` to get the included boolean. If the two mappings drift — e.g., someone adds a new (data_nature, tier) row to BackupPolicyResolver but forgets to update includedFromPolicy, or vice versa — the plan build will produce inconsistent (policy, included) pairs. This could silently include paths that should be excluded, or block REQUIRED paths behind ASK/EXCLUDE, triggering the "Blocked by REQUIRED path(s) excluded" blocked_reason (lines 333–337) incorrectly.
- **Concrete evidence (file:line)**:
  - `BackupPolicyResolver.php:42-91` — the match statement with 24 rows
  - `BackupPlanBuilder.php:456-462` — the `includedFromPolicy` match statement
  - `BackupPlanBuilder.php:103` — the call site: `$policy = $sharedMount !== null ? $sharedMount->policy : $this->resolver->resolve(...)` followed by `$included = $this->includedFromPolicy($policy)`
- **Phase-14a linkage**: P14A-3 (Policy matrix implementation — idea). The policy matrix is fully implemented in BackupPolicyResolver, and P14A-3 confirms the code evidence matches the spec. However, the mirroring mapping in BackupPlanBuilder::includedFromPolicy is a separate concern that, if out of sync, would violate architecture rule 6 (policy is a pure function computed at plan-build time, never persisted as a separate entity). Keeping the two mappings in sync is an explicit architectural responsibility.
- **Effort estimate**: **S** (small) — ensure both mappings stay in sync by design; optionally add a unit test that iterates all (data_nature, tier) combinations, calls BackupPolicyResolver::resolve(), verifies that includedFromPolicy($policy) yields the correct included boolean, and that the reverse round‑trip is consistent.

### #3 CreateBackupJob cron‑due‑gate duplication with roadmap.md depiction
- **Same domain rule**: Evaluating whether a backup plan's scheduled cron is due on the current date.
- **Site 1**: `CreateBackupJob::handle()` — checks `$nextRun = CronSchedule::nextRun($plan->schedule_cron, $tz, $now->copy()->startOfDay())` and compares `$nextRun->gt($now)` (lines 115–129).
- **Site 2**: `roadmap.md` Phase 5 example — depicts a global daily schedule at 02:00 with no per‑plan cron configuration, implying a single daily gate for all plans.
- **What breaks when they diverge**: If the roadmap example is used as informal documentation or guidance for new deployments, operators may expect a global 02:00 schedule and be surprised when individual plans have different crons (or no cron at all). Conversely, if the code were to silently default to a global cron, the per‑plan cron due‑gate would be bypassed, causing plans without explicit crons to run or not run in unexpected ways. The drift between the two sites leads to operator confusion and incorrect scheduling decisions.
- **Concrete evidence (file:line)**:
  - `CreateBackupJob.php:115-129` — `CronSchedule::nextRun($plan->schedule_cron, $tz, $now->copy()->startOfDay())` and `$nextRun->gt($now)`
  - `docs/roadmap.md:27-31` — "Phase 5 — Schedules & retention (Week 7): Every day, 02:00. Retention: 7 daily / 4 weekly / 12 monthly."
- **Phase-14a linkage**: P14A-5 (Global vs Per-Plan Schedules — must-fix). This is the exact finding — the code implements per‑plan schedule configuration (`schedule_enabled`, `schedule_cron`, `schedule_timezone` per BackupPlan) while the roadmap example depicts a global daily schedule. The duplication here isn't code‑vs‑code but spec‑vs‑code drift, and the resolution is exactly what P14A-5 proposes: update roadmap.md to describe per‑plan schedule configuration rather than global schedules.
- **Effort estimate**: **M** (moderate) — update roadmap.md Phase 5 to describe per‑plan schedule configuration with a note that the daily‑02:00 default applies to new plans unless overridden; add a cross‑reference in build-order.md mapping the §3.1 schedule configuration to the phase-5 discussion.

---

## Summary Table

| # | Category | Candidate | Phase-14a Linkage | Effort |
|---|----------|-----------|-------------------|--------|
| 1 | Shallow Module | CreateBackupJob | P14A-5 (must-fix) | M |
| 2 | Shallow Module | RecoveryScoreCalculator | P14A-4 (idea) | S |
| 3 | Shallow Module | SshServerExecutor | P14A-1 (idea) | L |
| 4 | Awkward Seam | BackupPlanBuilder bypasses ClassificationEngine | P14A-2 (idea) | M |
| 5 | Awkward Seam | CreateBackupJob direct DB queries | no 14a linkage | S |
| 6 | Awkward Seam | Direct model manipulation in verification jobs | P14A-4 (idea) | M |
| 7 | Duplicated Logic | Staleness‑ordering pattern (6 sites) | P14A-4 (idea) | S |
| 8 | Duplicated Logic | Policy resolution mirroring (BackupPolicyResolver vs includedFromPolicy) | P14A-3 (idea) | S |
| 9 | Duplicated Logic | Cron‑due‑gate vs roadmap.md global depiction | P14A-5 (must-fix) | M |