# Build order

Checklist for opencode/agent sessions. One phase (or sub-item) per session — don't let a
session run past its scope. Check items off as they land; update this file in the same
PR/commit as the work, same as any other doc in `docs/`.

Start every session with: *"Read AGENTS.md, then docs/README.md, then whichever docs it
points you to for this task."* Then name the specific item below. Implement the item, then update this file in the same commit as the work.

---

---

## Phase index

| Section | File | Status |
|---|---|---|
| -1 — Repo analysis (do this first, every fresh build, read-only) | `docs/build-order/phase-neg1-repo-analysis.md` | done |
| 0 — Domain skeleton scaffold | `docs/build-order/phase-0-domain-skeleton.md` | done |
| 1 — Host connection & discovery | `docs/build-order/phase-1-host-connection-discovery.md` | done |
| 2 — Classification engine (the core IP) | `docs/build-order/phase-2-classification-engine.md` | done |
| 3 — Backup planner | `docs/build-order/phase-3-backup-planner.md` | done |
| 4 — Disk Layout Advisor (Proxmox wedge) | `docs/build-order/phase-4-disk-layout-advisor.md` | done |
| 5 — Backup engine | `docs/build-order/phase-5-backup-engine.md` | done |
| 6 — Schedules & retention | `docs/build-order/phase-6-schedules-retention.md` | done |
| 7 — Restore | `docs/build-order/phase-7-restore.md` | done |
| 7.5 — Gap-fill rounds (2026-09-12) | `docs/build-order/phase-7.5-gap-fill.md` | done (rounds 1–12) |
| 8 — Verified restore + Recovery Score | `docs/build-order/phase-8-verified-restore.md` | done |
| 9 — Demo asset | `docs/build-order/phase-9-demo-asset.md` | in progress |
| 10 — Alerts & disk protection | `docs/build-order/phase-10-alerts-disk-protection.md` | done |
| 11 — Migration helper | `docs/build-order/phase-11-migration-helper.md` | done |
| 12 — Security & hardening | `docs/build-order/phase-12-security-hardening.md` | done |
| 13 — Beta prep | `docs/build-order/phase-13-beta-prep.md` | done |
| 14 — Deep analysis & gap round | `docs/build-order/phase-14-analysis.md` | done (audits 14a/14b/14c; P14C-5/P14C-3 and C2/C5 abandoned by user decision 2026-10-09) |
| 15 — CI/CD & deployment | `docs/build-order/phase-15-cicd.md` | pending (blocked by 14) |
| 16 — Post-audit improvements (2026-09-28 audit) | `docs/build-order/phase-16-post-audit-improvements.md` | done |
| 17 — Engineering review remediation (2026-10-02 review) | `docs/build-order/phase-17-engineering-review-remediation.md` | done |
| 18 — Backup-pipeline review + e2e verification (2026-10-03, out-of-band) | `docs/build-order/phase-18-backup-pipeline-review.md` | done |
| 19 — Restore file browser + selective restore | `docs/build-order/phase-19-restore-file-browser.md` | in progress |
| Explicitly not a session on this list | `docs/build-order/not-a-session.md` | — |

> This file is the **index**. Completed phases are frozen narrative — resolve legacy
> `§N.M` references through this table.

> **Legacy references:** older prose (spec docs, rules, worker prompts) cites `build-order.md §N.M`
> — that section now lives in the phase file whose number matches N (`§1.7` →
> `phase-1-host-connection-discovery.md`, `§7.5` → `phase-7.5-gap-fill.md`). No need to edit
> frozen spec prose; resolve it through this table.

---

## Task log

- 2026-10-06 doc-001 AGENTS.md: replace retired ~/opencode protocol with foreman workflow (592b8fa)
- 2026-10-07 doc-002 Strip retired orchestration references from live repo docs; delete gates.sh deck (f2844f1)
- 2026-10-07 dash-001 Dashboard: replace starter-kit placeholder with a real 4-card Livewire dashboard (82096e0)
- 2026-10-07 task-001 Parse restic summary stats from restic's real JSON key names so run history no longer shows 0 B (e62690e)
- 2026-10-07 task-003 Plans screen: unmeasured item sizes render as unknown, never as a number (797fe30)
- 2026-10-08 task-002 Verify database dumps are loadable before recording them ok (d7dd7ab)
- 2026-10-08 task-004 Align restic summary parsing, fixture, and docs on restic's real JSON key names (8768112)
- 2026-10-08 task-005 Fix doubled prefix in integrity-check container names (ffd9aa7)
- 2026-10-08 task-006 Test-suite audit: 160 files bucketed — 6 duplicate, 4 weak, 0 obsolete, 0 wrong (c6e2166)
- 2026-10-08 task-007 Delete five redundant and starter-kit test files (1116c72)
- 2026-10-08 task-008 Fold the five Curated*RulesTest files into a shipped-config dataset (ee73f40)
- 2026-10-08 task-009 Phase 14a — spec-vs-code gap audit across frozen docs + C1-C7 decision pass (67ee743)
- 2026-10-08 task-010 Phase 14b — architecture / deep-modules pass: shallow-module, seam, and duplication report (b7017ae)
- 2026-10-08 task-011 Phase 14c — security hot-spots audit: credentials, SSH keys, Horizon auth, sudoers, audit coverage (5243051)
- 2026-10-09 task-012 Roadmap Phase 7 per-plan schedules + per-destination retention; fix global-schedule cross-ref (0287d34)
- 2026-10-09 task-013 C-decision pass: C1 confidence-0, C4 Classification naming, C6+C7 resolved (9b03c2d)
- 2026-10-09 task-014 RecoveryScoreCalculator: consolidate seven duplicated latest queries into two helpers (b259509)
- 2026-10-09 task-015 Pin the (data_nature, tier) -> policy -> included contract for every combination (1fae956)
- 2026-10-09 task-016 Extract DuePlanScheduler from CreateBackupJob; plan-tz notification day guard (87a1981)
- 2026-10-09 task-017 VerificationRunLifecycle owns run state transitions; jobs delegate (ddce0f2)
- 2026-10-09 task-018 Phase 15a — PostgreSQL full cutover: tests, config, sqlite-ism audit + ADR-0003 (08c10ab)
- 2026-10-10 task-019 Phase 15b — Docker image: chisel probe, multi-stage Dockerfile, .dockerignore, non-root runtime (cb56e04)
- 2026-10-10 task-020 Phase 15c — docker-compose.yml: app/horizon/scheduler/redis/postgres, healthchecks, ${VARS}-only config (fa557d9)
- 2026-10-10 task-021 Phase 15d — Prod env matrix completed in .env.example (Coolify-managed vars documented) (b70d494)
- 2026-10-10 task-022 Phase 15e1 — bin/ci scripts: lint, types, docker-build-push (Jenkins-delegable) (6071d64)
- 2026-10-10 task-023 Phase 15e2 — Jenkinsfile (thin, delegating to bin/ci) + remove the GitHub Actions workflow (d65c465)
- 2026-10-10 task-029 Deflake SweepRestoreTreesJobTest: order-free sweep contract with side-effect-free matchers (661ca64f16981e8d1ed3226b7b2a5dff0ee3d667)
- 2026-10-10 task-030 Sparkline: flat float series must render instead of dividing by zero (f2d80b8)
- 2026-10-10 task-024 Phase 15f+15g — Deploy runbook: human-gate promote, migrate hook, operator secrets (docs-only) (9965fc7020714b019080ab607e0c9677feb68e63)
- 2026-10-10 task-025 Relocate process-global Pest fixture helpers to tests/Pest.php (subset runs crash on undefined functions) (f4e7cdf) — CORRECTED by task-032: this commit also deleted the DestinationConnectionTester import that the unrelated bindProbeTester helper in the same file still used, breaking 6 destination-probe tests (Mockery silently mocked the undefined global class; the real SSH tester ran instead)
- 2026-10-10 task-032 Diagnose the 6 failing destination-probe tests — root cause f4e7cdf import removal in tests/Pest.php; Mockery undefined-class mock bound under wrong container key, real SSH probe ran (242s → 2s with import restored); fix lands as task-033 (no code change) (b4c1481)
- 2026-10-11 task-026 Harden bin/ci/test-postgres.sh: bounded pg_isready wait + deterministic container name with orphan sweep (5237ea2)
- 2026-10-11 task-027 Pin image runtime deps for healthchecks: image_runtime_deps gate, add procps to runtime stage if missing (c4203be)
- 2026-10-11 task-028 docker-compose.yml: give horizon and scheduler their own build: . so any service can come up first (3fc528e)
- 2026-10-11 task-031 Classification page: multi-select checkbox filters with clear-filters button (67147ed)
- 2026-10-11 task-034 Classification page: render filter checkboxes as two labeled groups (Data nature / Tier) with visible labels (aad97b3)
- 2026-10-11 task-035 Audit 01 — Dead code: domain and service layers (ed971cdeb76292f78790186a6ae8866dab32e691)
- 2026-10-11 task-036 Audit 02 — Dead code: UI and framework layers (d22901712c18b26401100086136672f3873ba37a)
- 2026-10-11 task-037 Audit 03 — Dead config and dependencies (a996032d3d7b626b0e5f6869eeafd4a3557f3980)
- 2026-10-11 task-038 Audit 04 — Duplicated logic (b8a3b9f1e8fe6590d7648f8097a97cc3e644f2ce)
- 2026-10-11 task-039 Audit 05 — Test quality A: vacuous, weak, duplicate, skipped, tautological tests (0ae5783ed9a2a7c591777dd032ed0f6b7232c854)
- 2026-10-11 task-040 Audit 06 — Test quality B: fixtures vs real wire formats; tests mocking the unit under test (362b744f4883dade7e5c8810684fb4cc2fd26afe)
- 2026-10-11 task-041 Audit 07 — Test quality C: behavior masked by the test database (826e34ba0b75aff7410b2b57c35284943df01c6d)
- 2026-10-12 task-042 Audit 08 — Execution seams: external commands, error swallowing, timeouts, secrets (f9434fc9b21c6d1a1dd40eb22a8632a4ac96b8ad)
- 2026-10-12 task-043 Audit 09 — Authorization and input handling (fc435d3ae8b4b4ab2d9c920edcbe89e916f780f5)
- 2026-10-12 task-044 Audit 10 — Docs and rules drift (ba5425a13023f97dc258f297ab8a56c7d533720c)
- 2026-10-12 task-045 Audit 11 — Quick-scan sweep: TODOs, debug leftovers, N+1, missing indexes, naming (691bbcbdb05d8550fd5d9e32d34c2667d7144d1a)
- 2026-10-12 task-046 Audit 12 — Consolidation: merge, dedupe, triage lists, proposed fix tasks, verification baseline (f0c497ac6f9e0db31ae2e599565cb749311af5b7)
- 2026-10-12 task-047 Fix #1 (MUST-FIX): extract shared DisposablePatternMatcher for the classification core (700b222)
- 2026-10-12 task-048 Fix #2 (MUST-FIX): route measurement and metrics jobs onto redis-long (912967c)
- 2026-10-12 task-049 Fix #3 (MUST-FIX): scope classifications bulk-resolve to the authorized server (af547f7)
- 2026-10-12 task-050 Fix #4: validate the Proxmox storage pool and quote script interpolations (df1438c)
- 2026-10-12 task-051 Fix #5: scrub persisted error tails (dump-engine stderr + restore-job fallback) (f9de4bc)
- 2026-10-12 task-052 Fix #6: write the failure reason onto FAILED verification runs (aeb2fb7)
- 2026-10-12 task-053 Fix #7: resolve VerificationRunLifecycle in handle(), not a serialized property (8257f71)
- 2026-10-12 task-054 Fix #8: rename restore.max_run_seconds to reap_threshold_seconds and document the real budget (2690293)
- 2026-10-12 task-055 Fix #9: refuse root as ssh_user at the validation boundary (349bbb3)
- 2026-10-12 task-056 Fix #10: delete the three dead inverse Eloquent relations (42c4990)
- 2026-10-12 task-057 Fix #11: delete BackupDestinationPolicy::viewAny() (b227a61)
- 2026-10-12 task-058 Fix #12: remove the dead SYSTEM_DISK_METHOD constant (a4b0a0a)
- 2026-10-12 task-059 Fix #13: delete the five dead starter-kit views/components (d72b0f7)
- 2026-10-12 task-060 Fix #14: delete the dead driverUpdated() method (6d1256a)
- 2026-10-12 task-061 Fix #15: remove the eleven dead imports (ff38e8e)
- 2026-10-12 task-062 Fix #16: remove dead config key, env var, and chokidar dependency (63a6b12)
- 2026-10-12 task-063 Fix #17: sweep residual scaffold comments (database TODO, Horizon routes, config examples) (cf4d35a)
- 2026-10-12 task-064 Fix #18: delete the unused HTTP Controller base class (69b8c1d)
- 2026-10-12 task-065 Fix #19: add App\Support\ShellQuote and delete the ten private copies (3f554a6)
- 2026-10-12 task-066 Fix #20: one BackupPlan::latestFinalizedFor(Server) query for the four 'latest plan' sites (ced8c45)
- 2026-10-12 task-067 Fix #21: route all latest-completed-backup reads through the task-014 helper (c745383)
- 2026-10-12 task-124 test-postgres.sh: keep-warm Postgres gate container (reuse instead of per-run create/destroy) (3b90105)
- 2026-10-12 task-068 Fix #22: extract a ClassificationResolution service (effective nature/tier + latest) (32ffdaa)
- 2026-10-12 task-069 Fix #23: one parameterized InFlightReaper for backup/restore/verification (dd1cc48)
- 2026-10-13 task-070 Fix #24: one RemoteContainerProbe owning the poll/inspect/rm lifecycle (a28199f)
- 2026-10-13 task-071 Fix #25: one shared RemoteTreeSweeper for restore-tree and scratch cleanup (813c470)
- 2026-10-13 task-072 Fix #26: fold the line trim/filter idiom into the shared sweeper/probe (b395b53)
- 2026-10-13 task-073 Fix #27: one generic longest-prefix grouper in StorageDiscoveryService (ba47d5b)
- 2026-10-13 task-074 Fix #28: move scattered config-default literals into config/*.php (f0c42ab)
- 2026-10-13 task-075 Fix #29: OwnsViaServer trait replacing the fifteen-policy ownership triad (2f0f569)
- 2026-10-13 task-076 Fix #30: merge the duplicate PlanDiffServiceTest into one file (2347557)
- 2026-10-13 task-077 Fix #31: delete the weaker duplicate alerts-tenancy test (27577f7)
- 2026-10-13 task-078 Fix #32: correct WireFixtures to restic's real summary/snapshot/forget shapes (b6b52bc)
- 2026-10-13 task-079 Fix #33: correct docker system df -v fixture headers (VOLUME NAME, real Build Cache header) (16e5b50)
- 2026-10-13 task-080 Fix #34: fix the live E2E manifest assertion (total_files, not total_files_processed) (6fe9fe0)
- 2026-10-13 task-081 Fix #35: build the dangling target_server_id state explicitly in RestoreRunnerTest (dc37906)
- 2026-10-13 task-082 Fix #36: make the nulls-last ordering test drive RestoreTestRunner::run() (266bc04)
- 2026-10-13 task-083 Fix #37: de-order the StorageDiscoveryServiceTest two-container assertion (ab3fd01)
- 2026-10-13 task-084 Fix #38: make the tiebreaker tests observe the winner, rename the mis-named one (a8e7a58)
- 2026-10-13 task-085 Fix #39: assert the real nullOnDelete FK rule in RestoreTargetServerTest (d7cd003)
- 2026-10-13 task-086 Fix #40: collapse the dead SQLite branch in AuditLogModelTest, fix the over-promising name (322d06d)
- 2026-10-13 task-087 Fix #41: strengthen the Sparkline placeholder assertion to the component contract (c8a3f7b)
- 2026-10-13 task-088 Fix #42: replace the six placeholder tautologies with real assertions (0c6fb35)
- 2026-10-13 task-089 Fix #43: hoist one shared serverMatches test helper (2e6f039)
- 2026-10-13 task-090 Fix #44: dedupe the byte-identical guest-redirect test (f735d95)
- 2026-10-13 task-091 Fix #45: use real restic message types in parser/runner samples (c1d35ee)
- 2026-10-13 task-092 Fix #46: delete the dead $dockerPs fixture property (c4a1db0)
- 2026-10-13 task-093 Fix #47: remove the duplicated roadmap row from docs/README.md (6cbed6a)
- 2026-10-13 task-097 Fix #51: correct the stale servers.ssh_key legacy-fallback claim in ui-foundations.md (ff6739c)
- 2026-10-13 task-098 Fix #52: drop the forbidden local-lvm fallback sentence from pages-servers.md (d3c35e6)
- 2026-10-13 task-099 Fix #53: add the verification queue to the Horizon queue lists in docs (afa7039)
- 2026-10-13 task-102 Fix #56: drop the write-only disk_layout_advisories.script_path column (eddcf2e)
- 2026-10-13 task-103 Fix #57: update .ai/rules to the Postgres reality (9f7cd62)
- 2026-10-13 task-104 Fix #58: reword the stale 'current gap-fill tracking' line in domain.md (fdb1d5a)
- 2026-10-13 task-105 Fix #59: fix the classifications-page N+1 (latestClassificationFor re-query) (c4b400a)
- 2026-10-13 task-106 Fix #60: eager-load backupPlans.server.preferredBackupDestination on the plans page (4a0f8ef)
- 2026-10-13 task-107 Fix #61: index backups (plan_id, started_at) for the per-plan/scheduler lookups (416197a)
- 2026-10-13 task-108 Fix #62: index verification_runs for the PASSED lookups (098f039)
- 2026-10-13 task-110 Fix #63: index classifications.storage_item_id (ideally (storage_item_id, id)) (6675066)
- 2026-10-13 task-111 Fix #64: replace the size-snapshot single-column index with (storage_item_id, recorded_at) (255bc17)
- 2026-10-13 task-112 Fix #65: index backup_plans.finalized_at (da134aa)
- 2026-10-13 task-113 Fix #66: record the boolean-column naming rule in .ai/rules (ae88a81)
- 2026-10-13 task-114 Fix #67: record the index-naming convention (b6efb67)
- 2026-10-13 task-115 Fix #68: render the named-cause data from alerts.context in the alerts table (0aceaa2)
- 2026-10-13 task-116 Fix #69: drop laravel/chisel and correct the phase-15 CI claim (53614d1)
- 2026-10-13 task-117 Fix #70: move concurrently to devDependencies (19d5f34)
- 2026-10-13 task-118 Fix #71: annotate audit_logs.resource_type/resource_id as deliberate provenance (7b58731)
- 2026-10-13 task-119 Fix #72: surface the source classification on plan items (make classification_id live) (59d605f)
- 2026-10-14 task-120 Fix #73: delete the five production-unused public methods (2694871)
- 2026-10-14 task-121 Fix #74: have the harden migration call EnumCheckConstraints (drop the private copy) (ff19c8e)
- 2026-10-14 task-122 Fix #75: delete the test-only UpdateBackupDestinationRequest (44ae757)
- 2026-10-14 task-123 Fix #76: record the unconsulted-policies tracking rule in .ai/rules (0a6d494)
- 2026-10-14 task-094 Fix #48 [RUN APPROVED 2026-10-14]: frozen spec must describe the six-step resolution order and NOT_BACKABLE (1bf4926)
- 2026-10-14 task-095 Fix #49 [RUN APPROVED 2026-10-14]: frozen ServerExecutor signature + services.md self-contradiction (bd702f6)
- 2026-10-14 task-096 Fix #50 [RUN APPROVED 2026-10-14]: remove the phantom ClassificationRule from the frozen domain model (b439887)
- 2026-10-14 task-100 Fix #54 [RUN APPROVED 2026-10-14]: extend the frozen DiskLayoutAdvisory field list for the host/guest script split (020a578)
- 2026-10-14 task-101 Fix #55 [RUN APPROVED 2026-10-14]: correct the verification-model 'deferred' claim (315f818)
- 2026-10-14 task-126 [sweep] classification.md matcher contract says steps 0-4 where all fall-through matchers are meant (de0a6cf)
- 2026-10-14 task-127 [sweep] classification-model.md §3.1 names the curated rule table, not the removed ClassificationRule (2b33f8e)
- 2026-10-14 task-128 [sweep] BackupQueueHealthTest qualifies RedisException usages; pest --parallel stops compile-failing (7ee77fc)
- 2026-10-14 task-129 Run-history details panel: 12-char snapshot ID + copy-full-ID instead of the overflowing 64-char ID (67ae525)
- 2026-10-14 task-130 Run-history details panel: dead Copy button replaced with the house copy-button pattern (x-data + x-on:click + @js) (d9c435d)
- 2026-10-14 task-131 Run-history Copy button: icon-only with a Click-to-copy tooltip (drop the text label) (5a45635)
- 2026-10-14 task-132 19a — ResticLsParser: parse restic ls --json into direct-children entries (b995cde)
- 2026-10-14 task-133 19b — ResticWrapper::listDirectory(): detached ls + browse caps + cache mount + busy mapping (b3ce8f8)
- 2026-10-14 task-134 19c — Migration + Restore model: nullable include_paths (approved 2026-10-14) (ab4a3e0)
- 2026-10-14 task-135 19d — RestoreRunner explicit-path mode: validation, glob-literal includes, audit count, docs (ba73fa4)
- 2026-10-14 task-136 19e — Browse UI: lazy nested directory list with selection, caps, and states (c5627d4)
- 2026-10-14 task-137 19f — Wizard integration: browse step, selection → include_paths, confirmation modal (dea2da7)
- 2026-10-15 task-138 19g — Adversarial + isolation sweep over the browse/restore surface (fe53c4b)
- 2026-10-15 task-139 Pin the restic image to the live-verified 0.19.1 tag across config, tests, rules, and env example (e70917f)
- 2026-10-15 task-140 RemoteContainerProbe checks container state before the first poll sleep (26b3e8677030c23d1cce77cda0af314b21d08cd5)
- 2026-10-15 task-141 Control-plane restic browse runtime behind RESTORE_BROWSE_RUNTIME (new SnapshotBrowser seam) (42bac691bb123b20eb5bc6ad211e849e47250269)
- 2026-10-15 task-142 Target-mode browse polish: browse PollOptions on the roots preflight, 300ms default interval, --no-lock on browse restic reads (87fe1d28977a14077996835f4f9f1a94fb390b01)
- 2026-10-15 task-143 Restore wizard: move the apply-selection listener from the bare template binding to #[On] so the paths array actually arrives (363a933de0fef1102686ae446b9ccdd94caed0a3)
- 2026-10-15 task-146 Diagnose-first repair: the seven failing tests + one error in RestoreFileBrowserTest are pre-existing main rot (ed8aa8e77ba75d313b1d6958ed26703b29ce7761)
- 2026-10-15 task-144 File browser: breadcrumb bar gains a loading state and its crumbs are unclickable while a directory listing runs (dc37317c5f182989f76c71db196ca40a885e0afc)
- 2026-10-15 task-145 File browser: replace the full-swap loading box with a frosted overlay over the still-visible content (f0bd6b9151ead0952acb6a6c748f0bc056b9d013)
- 2026-10-15 task-147 Extract PollOptions into its own PSR-4 file; drop the fixture preload workaround; guard the autoload contract (8403e5b66f037974c96ebd0cb737376bee911795)
- 2026-10-15 task-148 Log the redacted restic tail when browse listings fail (the diagnostic silence fix) (6e6ab4b07e53786b9c4d55d4fef1cc125a0c95ce)
- 2026-10-15 task-149 Control-plane browse passes an explicit RESTIC_CACHE_DIR - no ambient HOME dependence, warm-cache bonus (5e5350f1c2afad7fdd692417fb322efaf0d4699c)
- 2026-10-15 task-151 SQLite table-rebuild replay preserves partial index definitions (extract shared SqliteTableRebuild) (c4788bf)
- 2026-10-15 task-152 E2E rot repair: two stale restic command literals in E2E tests expect unquoted snapshot ids (db4723c)
- 2026-10-15 task-153 Browse modal: full-coverage scrim lock + viewport-centered loading indicator (adb3c15)
- 2026-10-16 task-154 Extract the shared in-flight ops indicator component and retrofit the two existing surfaces (f4facb5)
- 2026-10-16 task-155 Restore page keeps the server selected after Start restore, with a live in-flight history row (05e8a47)
- 2026-10-16 task-156 Plans page: live in-flight indicator after Run backup now (d98e341)
- 2026-10-16 task-157 ResticWrapper::check with a real-output parser and verbatim restic 0.19.1 fixtures (a9d17b3)
- 2026-10-16 task-158 IntegrityRunner: the real INTEGRITY verification kind behind RunVerificationJob (5ae132d)
- 2026-10-16 task-159 Execution alerts service with restore failure/completion alerts wired into RestoreRunner (da62c87)
- 2026-10-16 task-160 Wire backup and verification failure alerts into the runner/lifecycle terminalization sites (e4418ea)
- 2026-10-17 task-161 ResticCheckResult carries a bounded scrubbed error-line tail; IntegrityRunner persists it in results (fc81a5a)
- 2026-10-17 task-162 Verification cadence suppresses per kind on any terminal run inside the window; integrity default to weekly (542940b)
- 2026-10-18 task-163 On-demand integrity check: RunVerificationNowJob takes a kind; verification page gains a Run-integrity-check-now trigger (004ef39)
- 2026-10-18 task-164 Restore test boots the owning app's live runtime shape; still-running counts as pass; verification-model doc amended (1db89a0)
- 2026-10-18 task-165 Capture application runtime env at discovery; restore test boots with the captured env (afafe57)
- 2026-10-18 task-166 Backup runs refresh the captured runtime env (best-effort, never-throw) (2981d16)
- 2026-10-18 task-167 Per-run backup delete: BackupRunDeleter service + Run History delete action with informed confirm modal (5686f39)
- 2026-10-18 task-168 Destination delete cascades run history explicitly behind informed consent (b0c38af)
- 2026-10-18 task-169 Destination delete: consent checkbox commits live so the disabled submit actually re-enables (8ee220a)
- 2026-10-18 task-170 Destination delete re-validates at submit time and surfaces failure as a toast, never a 500 (2d16b33)
- 2026-10-19 task-174 ApplicationFactory gains a runtime_env default — unblocks the 6 red RestoreTestRunner tests (7830141)
- 2026-10-19 task-175 InFlightReaper::forceFail stamps the row's original start time, not now() — reaped rows stop self-blocking the cadence (6eaa9df)
- 2026-10-19 task-176 PlanLatestBackupOrderingTest: capture the nulls-last query, not the running-backup query (573855b)
- 2026-10-19 task-177 VerificationRunsJobsTest:177 fixture moves the seeded PASSED run outside the cadence window (b4af22d)
- 2026-10-19 task-178 Prod compose variant: GHCR image refs for Coolify promotes; dev compose stays build-based (cdc3ed8)
- 2026-10-19 task-179 Coolify zero-config env: SERVICE_* magic vars + baked defaults in both composes (2aac1a6019293c756433ad021f80b4dc00588aa6)
- 2026-10-19 task-180 Coolify compatibility: non-empty entrypoints, defaulted APP_PORT, runbook round-trip notes (0a45ea3f302ec92ed9ced1735ade90c96a3638dc)
- 2026-10-19 task-181 Remove published ports from Coolify path; local port mapping moves to docker-compose.override.yml (5fae2c8088fd8434d1a3f2a2fd08c6f37aecfc71)
- 2026-10-19 task-183 SSH keys table: add px-4 to table wrapper (match app-wide table padding) (da09d86)
- 2026-10-19 task-182 One-shot migrate service: migrations run on every deploy, all roles gated on completion (eeb06b3798a5598d11324bc84ab06fbec6f67ff2)
- 2026-10-19 task-184 Normalize settings table wrappers to the app's majority ring pair (a8e79f7)
- 2026-10-20 task-185 Shareable reports A — snapshot core: reports table, Report model + policy, config/stratum.php, ReportSnapshotBuilder (c1501ed)
- 2026-10-20 task-186 Shareable reports B — report preview page, generate action, latest-report link, delete (94fbee9)
- 2026-10-20 task-187 Shareable reports C — HTML/JSON/Markdown exports from the frozen payload (6de780c1b776521e77794351af0544bc376d8acd)
- 2026-10-21 task-188 Report redesign 1 — preview page: editorial layout, focal recovery score, one-row action buttons, print CSS (1e255e4)
- 2026-10-21 task-189 Report redesign 2 — exports: editorial standalone HTML, print rules, Markdown wording, attribution footer (d48c14e)
- 2026-10-21 task-190 Report polish — markdown sentence case, valid dl markup, snapshot-divergence limitations, stratum.io attribution default (92bcf8b)
- 2026-10-21 task-191 Backup Now 500 on Postgres: replace raw SAVEPOINT guard with DB::transaction in the plans-page action (d3b5b60)
- 2026-10-21 task-192 Storvanta brand doc: brand-core + token-mapping restructure; website copy split out; rules + index wired (65ae124)
- 2026-10-21 task-193 Storvanta brand assets into the app: logo seam swap + favicon trio (90ef4bb)
- 2026-10-21 task-196 Horizon: add the '*' wildcard environment so an unknown APP_ENV provisions the six supervisors (bc920bb)
- 2026-10-21 task-197 BackupStatus: add the CANCELED terminal status (enum, check constraint, docs) (2864cd0)
- 2026-10-21 task-198 Run History: cancel action for QUEUED backup rows (BackupRunCanceler + informed confirm modal) (79395aa)
- 2026-10-22 task-201 Fix EnumCheckConstraints: sqlite index replay must preserve partial-index WHERE predicates (35deb2c)
- 2026-10-22 task-199 Adopt blade-formatter: devDependency + minimal config + one normalization pass over all Blade templates (b5757e3)
- 2026-10-22 task-200 Enforce blade formatting: add the blade checker gate entry to .foreman/gates.json (3e0d659)
- 2026-10-22 task-204 SchemaHygieneTest: the two migration-replaying probe legs run on the default pg connection (a7216bb)
- 2026-10-22 task-205 Retire the SQLite rebuild machinery: delete SqliteTableRebuild, the watchdog, EnumCheckConstraints' sqlite branch, six migrations' sqlite branches; amend ADR-0003 (8453d6e)
- 2026-10-22 task-206 S8 flake fix: 5-second budget in the S8 test so the dump phase can never eat the restic kill budget (777cc391d8f36a07512109c8879f469d0b2e2f44)
- 2026-10-22 task-194 Guest landing: replace the Laravel starter welcome page with the Storvanta branded hero (0f5bffddaa866a6a83c7474877cc675f4623cbbc)
- 2026-10-22 task-207 Brand tokens: define the Storvanta palette with dark pairs in app.css (53c9f40853d7bce1ccd1fb8ad6947324fa39c992)
- 2026-10-22 task-208 Sidebar residue: remove the two Laravel starter-kit links (57fa08a11d347341991546c820b03626413e21ad)
- 2026-10-22 task-209 Brand name: app.name default Storvanta, drop the Laravel fallbacks (07f94a7b23a7d5ece92375fbf14af34e51eb0b4e)
- 2026-10-22 task-210 Copy: soften the absolute promise in the restore confirm modal (43fe6361c37d45788156d3d77f2ebde174284225)
- 2026-10-22 task-211 Copy: 'proves' to 'confirms' in the report evidence line (5cc7800d903d0f2a452dc0010f8fbdc7857af359)
- 2026-10-22 task-212 Welcome hero: migrate raw hex to brand token classes (8febee62eb8744a10a1451b78dce567b579b88e0)
- 2026-10-22 task-213 Success accents: green/emerald to Recovery Teal across pages (751125b7a870e9b8bbd34b4bc85ebc0f533267bb)
- 2026-10-22 task-214 Component accents: stat-card, recovery-score-card, app-logo-icon to brand tokens (d1850943964c7d6d2e0a9ec1bc017fd54f762989)
- 2026-10-22 task-215 Badge colors: enum badgeColor() maps verified to teal, interactive to access-blue (581c9de81b25e5a461e5dcbaa3a598d649067318)
- 2026-10-22 task-216 Sparkline: chart palette values from brand tokens (7d045c72909e21703e9a6fe1822b7e52f1e13542)
- 2026-10-22 task-217 Auth shell: Midnight Navy / Cloud Gray token surfaces (5cb015053048d2132097cb3e5ffa2a403385d54c)
- 2026-10-22 task-218 App shell: sidebar/header backgrounds and borders to Mist / Midnight Navy (861fbf8c7554ef6d4ccd4f2b6ba47b5d03727305)
- 2026-10-22 task-219 Dashboard: classification health summary card (counts by data_nature/tier) (504ca92d5ad4ccae21d8338212caeec5c5825813)
- 2026-10-22 task-220 Dashboard: last restore verification card (status + RTO + link) (042161c72b05e61c6b678b77004c19c32a1de744)
- 2026-10-22 task-221 Dashboard: estimated backup size saved card (plan-time excluded bytes) (4c302b54231207227602cc2b4dbe164882f9eb3f)
- 2026-10-23 task-225 Blade normalization pass over the five formatter-drifted files (a6ededf4dafd0411a566d7ec0f06b048c2d089fe)
- 2026-10-23 task-222 Sidebar: opaque dark background on the mobile overlay (da7ffc77b0b879f4e5f73b373d480765daf7a92f)
- 2026-10-23 task-223 Rebrand public report strings and attribution URL to Storvanta (15d2c16d1cb39251d757b67251f278d6c20e0460)
- 2026-10-23 task-224 .env.example: APP_NAME defaults to Storvanta (af27f3e0e11c69189cc23c143d3e92071730f28a)
- 2026-10-23 task-226 Report preview: normalize drifted dark: twins so the paper renders identically in both modes (74e3018eed45a93f551e556724acd5243ab190a4)
- 2026-10-23 task-227 Report export: coverage grid gap to the 1rem evidence rhythm (5d3a0fb8335d78b73642151bfddd854873d6a2d7)
- 2026-10-23 task-228 Page-header action rows: wrap on mobile (server show, report, servers index, backup destinations) (3e4a8c5b13783f10a7213fd96bc2094807d2e472)
- 2026-10-23 task-229 Primary action accent: bind --color-accent to Access Blue (Storvanta identity) (58e566a943f5b82cc69596462454b0ebe4b3b285)
- 2026-10-23 task-230 Docs: compose project files join the backup copy set (backup-model + roadmap) (156bb393ec7a2ab545c3773d86e8ae2797110db1)
- 2026-10-23 task-235 Restore view: relaunch docker run command with copy button (3f42bf6b4bfe807a5f434635faa396158d80bb4b)
- 2026-10-23 task-231 Discovery: persist compose labels into new Application columns (5c62430bd8d6cfb522238ae69a3a75515703a391)
- 2026-10-23 task-232 Backup: ComposeStagingEngine stages compose files into snapshot + manifest (d3e99135988b497f0758982c2f1e827b80db3e4b)
- 2026-10-23 task-233 Backup details: compose_files table (display-only) (bf226bffac6ee5c6abb886f78be5db4c72224a91)
- 2026-10-23 task-234 Restore view: restore-ready compose download with rewritten volume paths (0f80fc67238961ae13c5543537c88ce491db4eb4)
- 2026-10-24 task-239 BackupRunner pre-creates the staging tree before any container mounts it (2ff7831af785745b6264346588f4808ae1837b75)
- 2026-10-24 task-236 Hygiene: swap whereRaw JSONB not-empty idiom for whereJsonLength (774bacfd688802ff9f9439ab9a0110c60328f78b)
- 2026-10-24 task-237 Hygiene: remove ReflectionMethod::setAccessible() calls (PHP 8.5 deprecated) (c256e159a677b12430af1c7e0028be475fc86fd8)
- 2026-10-24 task-238 Hygiene: dedupe the runner-level compose canned executor stub in BackupRunnerTest (6053310c482b18569c5b1a821260f84b49f33275)
- 2026-10-24 task-240 ComposeStagingEngine stages unreadable files via a docker sidecar read (45c9fcad5436b38ca30b0b26bc02d4e5fd5f41d9)
- 2026-10-24 task-241 Plans page: sticky dismissible in-flight bar via a shared sticky variant
- 2026-10-24 task-242 Verification page: in-flight cards become the shared sticky bar
- 2026-10-24 task-243 Server show: scan-progress card becomes the shared sticky bar
- 2026-10-24 task-244 Restore page: live in-flight history row joined by the shared sticky bar
- 2026-10-24 task-246 Restore history: Download compose becomes a visible ghost button with a DOM test
- 2026-10-24 task-245 Run History details panel: dark-mode text twin so compose/db/manifest values render readable
- 2026-10-24 task-247 Restore history: wire:key on every row so poll morphs never replace completed-row elements
- 2026-10-24 task-248 Sticky in-flight bars actually stick: display:contents on the four poll wrappers
- 2026-10-24 task-249 ResticWrapper requests stored snapshot size via --summary
- 2026-10-24 task-251 Backups record their trigger: SCHEDULED vs MANUAL + triggered_by
- 2026-10-24 task-250 DF baseline: unique backed-up disks only (filesystem column + DiskFootprint service)
- 2026-10-24 task-252 BackupSavings: server savings math (baseline, scanned, stored, reduction, coverage, plan-excluded)
- 2026-10-25 task-253 Run history: Scanned/Stored relabel, Stored value, trigger pill + Trigger field
- 2026-10-25 task-254 Report: savings funnel (headline reduction, baseline/scanned/excluded/stored) + exports
- 2026-10-25 task-255 Dashboard: observed saving vs full disk joins the size-saved card
- 2026-10-25 task-256 Server show: savings card
- 2026-10-25 task-257 Metrics page: honest 0%, observed-saving card from BackupSavings
- 2026-10-25 task-258 Docs: run provenance + backup savings model in frozen docs (approved 2026-10-24)
- 2026-10-25 task-278 Reports: legacy storage payload renders backup/transfer bytes when savings is absent
- 2026-10-25 task-279 Report: move the savings headline out of the storage dl
- 2026-10-25 task-280 Metrics 0% test: assert the reduction card value, not a substring of 40%
- 2026-10-25 task-281 Trigger migration rollback preserves the backups status CHECK constraint
- 2026-10-25 task-282 BackupSavings: pin the null and blocked-plan truth
- 2026-10-25 task-283 DiskFootprintCalculatorTest: actually test newest-per-mount selection
- 2026-10-25 task-284 DiskFootprintCalculatorTest: count a mount hosting the staging root
- 2026-10-25 task-285 Run history: assert the legacy Stored and Trigger values are em dash
- 2026-10-25 task-286 Server show: assert the full normalized savings funnel line
- 2026-10-25 task-287 EnumCheckConstraints: pin idempotent add/drop and missing-column skip
- 2026-10-25 task-288 ResticWrapper: retry snapshots without --summary only on flag rejection
- 2026-10-25 task-289 DiskFootprintCalculator: resolve newest-per-mount in one query
- 2026-10-25 task-290 BackupSavings: select only the earliest qualifying first-run row
- 2026-10-25 task-291 Reports: omit the savings headline when the funnel is fully null
- 2026-10-25 task-292 Rules: list BackupTrigger and record EnumCheckConstraints idempotency
- 2026-10-25 task-293 Verify the live restic 0.19.1 snapshots --summary JSON shape
- 2026-10-25 task-298 Backup: capture the snapshot footprint via restic stats raw-data
- 2026-10-25 task-299 BackupSavings: use the measured footprint and drop the first-run fallback
- 2026-10-25 task-294 Server show: redesign the Backup savings card (hero percent, comparison bar, metric grid)
- 2026-10-25 task-300 Server show: disk layout usage reads the hourly measurements
- 2026-10-25 task-301 Backup savings card: show the baseline measurement age
- 2026-10-25 task-302 Backup savings card: wrap the static copy in __()
- 2026-10-25 task-303 Server show: compute the disk footprint once per render
- 2026-10-25 task-304 Backup savings card: neutral hero copy at zero reduction
- 2026-10-25 master ui-foundations: document the __() copy rule (master commit, no task)
- 2026-10-25 task-295 Dashboard: aggregate observed savings through the shared hero card
- 2026-10-25 task-296 Metrics: per-server savings through the shared hero card
- 2026-10-25 task-297 Report preview: render the savings hero card on the report paper
- 2026-10-25 task-305 Server show header: host key fingerprint scrolls instead of widening the page
- 2026-10-25 task-260 Compose bundle builder: describe() + build() with .env separated from compose
- 2026-10-26 task-259 initIfNeeded(): remove the probe/init containers it launches
- 2026-10-26 task-261 Restore page: per-file compose downloads + separate .env (no env inside compose)
- 2026-10-26 task-306 Compose staging tests: quoted .env match + staged-content assertions
- 2026-10-26 task-307 Compose staging: aggregate manifest entries per compose project
- 2026-10-26 task-308 Compose staging: sidecar on direct-read permission failure + missing task-240 cases
- 2026-10-26 task-309 Restore page: relaunch commands reflect the restored apps and paths
- 2026-10-26 task-310 Restore page: compose downloads only when the compose dir was restored
- 2026-10-26 task-311 Compose rewriter: accept custom YAML tags and never throw on parse
- 2026-10-26 task-312 Compose rewriter: rewrite bind sources under a restored host path
- 2026-10-26 task-313 Backup details: compose verified badge uses Recovery Teal and a real fixture
- 2026-10-26 task-314 Compose downloads: wrap the new strings in __()
- 2026-10-26 task-262 Migration job: migrate from a chosen existing backup (source may be down)
- 2026-10-26 task-263 Migrate page: migration rows get compose/.env downloads and relaunch commands
- 2026-10-26 task-264 Migrate wizard: source toggle (fresh backup vs existing backup) + backup picker
- 2026-10-26 task-265 Migrate wizard: existing-backup preview from the backup manifest
- 2026-10-26 task-266 Docs: backup-model §6 records the two migration source modes (frozen-doc amendment)
- 2026-10-26 task-316 Pint: normalize ComposeStagingEngineTest quotes to end the per-task churn
- 2026-10-26 task-317 Migration relaunch commands resolve the source server's applications
- 2026-10-26 task-318 Migration backup picker: pin the clear path against the typed backupId
- 2026-10-26 task-267 Deployments table: one row per restore+compose project, plus the deploy-request flag on restores
- 2026-10-26 task-268 Dump manifest entries carry container name, service, and compose project
- 2026-10-26 task-269 DeploymentPlanner: one pure plan from a completed restore (projects, binds, volumes, database imports)
- 2026-10-26 task-270 DeployBundleBuilder: stage compose + .env, move data into the deploy root, write the volume/dump override
- 2026-10-27 task-271 Compose helper command builder + database importer (readiness, empty-target guard, per-engine restore)
- 2026-10-27 task-272 ComposeStackLauncher: already-running guard, detached pull, detached up, down-on-failure, bounded log tail
- 2026-10-27 task-273 MigrationDeployer: per-project phase orchestration (volumes -> images -> dumps -> start) with Deployment rows
- 2026-10-27 task-274 Deploy trigger: RunDeploymentJob, post-restore dispatch, and the deploy flag through RunMigrationJob
- 2026-10-27 task-275 Migrate wizard: deploy-after-restore checkbox (default on) + orchestrator-managed warning
- 2026-10-27 task-276 Migrate page: per-project deployment status rows and a retry action
- 2026-10-27 task-277 Docs: ADR-0005 one-click migration deploy + backup-model section 6 redeploy amendment
- 2026-10-27 task-319 Migration deploy: isolate per-project planning failures and persist a durable failure record
- 2026-10-27 task-322 Migration deploy: normalize relative bind sources including dot-dot segments
- 2026-10-27 task-325 Migrate page: complete deployment state model (mixed rows, no-rows, in-flight)
- 2026-10-27 task-330 ComposeStackLauncher tests: assert the detached pull and up commands
- 2026-10-27 task-332 DeploymentModelTest: rely on the migration constraints and pin the schema default
- 2026-10-27 task-328 Roadmap phase 12: record the shipped optional compose deploy
- 2026-10-27 task-320 Migration deploy: tear down containers started before a database-phase failure
- 2026-10-27 task-321 Migration deploy: retry resets the deployment's own database volumes
- 2026-10-27 task-323 Migration deploy: restore-scoped stack identity and retry ownership
- 2026-10-27 task-324 Migration deploy: redact bare MYSQL_PWD and PGPASSWORD assignments at the source seam
- 2026-10-27 task-326 Migrate page: post-deploy guidance shows the deploy path and stops claiming the old location
- 2026-10-27 task-327 Migrate page: retry feedback uses the working Flux toast channel
- 2026-10-27 task-329 RunDeploymentJob tests: assert the deploy delegation and guard contract
- 2026-10-27 task-331 Deploy exception tests: fail when no exception is thrown and prove password redaction
- 2026-10-27 task-333 Umbrella fix F1: retry preserves deployment ownership end-to-end
- 2026-10-27 task-341 Umbrella fix F11: make the deployer retry/down tests fail when the behavior is removed
- 2026-10-27 task-334 Umbrella fix F2: treat the staging engine's literal 'unknown' project as unlabelled
- 2026-10-27 task-335 Umbrella fix F7: fail a project with an unmatched relative bind source
- 2026-10-27 task-336 Umbrella fix F8: prove credential redaction at the SSH seam and in Deployment.error
- 2026-10-27 task-337 Umbrella fix F9: assert the pushed job's restore id instead of an ignored closure
- 2026-10-28 task-338 Umbrella fix F10: make the launcher tail test throw-mandatory
- 2026-10-28 task-340 Umbrella fix F3: only remove database volumes this deployment owns; mark unsafe rows non-retryable
- 2026-10-28 task-342 Umbrella fix F4: settle the __deployment__ sentinel and render it as a whole-run failure
- 2026-10-28 task-343 Umbrella fix F5: all-failed deploys show the deploy path, never the emptied target
- 2026-10-28 task-344 Umbrella fix F6: move every remaining migrate-page toast to toast-show
- 2026-10-28 task-345 Umbrella fix F12: legal in-flight row markup with one status and a named live region
- 2026-10-28 task-346 Umbrella fix F13: recovery-teal deploy path and deployment status badge
- 2026-10-28 task-347 Umbrella fix F14: relaunch and deploy-on hints follow the real deploy state
- 2026-10-28 task-339 Umbrella fix F15: amend ADR-0005 and backup-model section 6 to the shipped identity and retry semantics
- 2026-10-28 task-315 Report HTML export: port the backup savings hero card into the downloadable report
- 2026-10-28 task-348 Round-2 fix R1: planner resolves the data behind unlabelled compose entries
- 2026-10-28 task-349 Round-2 fix R2: rewriter classifies named volumes and slash-relative sources
- 2026-10-28 task-350 Round-2 fix R3: failure states show the data location that actually exists
- 2026-10-28 task-351 Round-2 fix R4: restore create page presents migration deploy truth
- 2026-10-28 task-352 Round-2 fix R6: deploy log carries no exception arguments
- 2026-10-28 task-353 Round-2 fix R7: retry teardown failures stay inside their project
- 2026-10-28 task-354 Round-2 fix R5: legal history-row markup and rendered-content tests
- 2026-10-28 task-355 Round-2 fix R8: one live deploy run per restore
- 2026-10-28 task-356 Round-2 fix R9: pin the retry phase gate
- 2026-10-28 task-360 Test-speed baseline: serial wall-clock, counts, profile, migration cost
- 2026-10-29 task-361 Parallel lane: pest --parallel green 3x with per-worker Postgres DBs
- 2026-10-29 task-362 Testing-env pins: 1ms poll intervals, effective bcrypt rounds, one guard test
- 2026-10-29 task-364 Test-speed proof: final serial/parallel numbers, fresh profile, rules section, and the conditional gate flip
- 2026-10-29 task-365 Deploy test speed: cut the DUMPS readiness-timeout test from 120 s to ~1 s
- 2026-10-29 task-366 Rules: align the Fast test runs section with the final numbers and the keep-warm runner
- 2026-10-29 task-357 Report HTML: move the Storage section directly below Recovery Status (preview + export)
- 2026-10-29 task-358 Report Markdown export: move the Storage section directly below Recovery Status
- 2026-10-29 task-359 Report HTML export: give Evidence Summary rows the 1rem gap the report page has
- 2026-10-29 task-367 Plans detail: new servers/{server}/plan page renders one server's latest plan
- 2026-10-29 task-368 Classifications detail: new servers/{server}/classifications page renders one server's results
- 2026-10-29 task-369 Plans list: the plans index becomes a server table linking to the plan detail page
- 2026-10-29 task-370 Classifications list: the classifications index becomes a server table linking to the detail page
- 2026-10-29 task-371 Backup destinations: preserve an explicit http or https endpoint scheme for restic
- 2026-10-29 task-372 Test connection: name the failing phase, measure elapsed time, and log a redacted failure
- 2026-10-29 task-373 Backup drivers: introduce a per-driver definition seam and remove duplicated driver rules
- 2026-10-29 task-374 Backup destinations: send the region to restic and show Region for every S3-backend driver
- 2026-10-29 task-375 Backup destinations: add the RustFS driver as an S3-compatible preset
- 2026-10-29 task-380 RestoreRunnerTest: scope the timeout budget to the restore poll only
- 2026-10-29 task-376 Docs: name RustFS in the D3 region defaults
- 2026-10-29 task-377 Live E2E: use the full restic env from ResticRepository::build()
- 2026-10-29 task-378 Docs: mark the 2026-10-03 review's E3 scheme decision as resolved
- 2026-10-29 task-379 Server inline destination modal: enforce the shared destination rules
- 2026-10-30 task-381 Backup progress: persist restic status lines and the run phase
- 2026-10-30 task-383 Restore progress: request restic --json and persist status lines
- 2026-10-30 task-382 Backup progress UI: live progress in Run History and the sticky bars
- 2026-10-30 task-384 Restore progress UI: progress in the in-flight row and sticky bar
- 2026-10-30 task-392 Progress persistence: one seam for the monotonic update
- 2026-10-30 task-394 Restore test fakes: match the exact --json command
- 2026-10-30 task-393 Progress UI: one partial for the bar and percent/bytes line
- 2026-10-30 task-395 Docs: record the progress telemetry contract in the backup model
- 2026-10-30 task-385 RestoreStatus: one label and badge-color mapping, teal for completed
- 2026-10-30 task-386 Backup Run History deep link: open the expanded row from a URL
- 2026-10-30 task-387 Restores recent-list deep link: select the server and highlight the run
- 2026-10-30 task-388 Verification-run deep link: scroll to and highlight the run row
- 2026-10-30 task-389 Deployment deep link: include its restore and highlight the deployment row
- 2026-10-30 task-390 RunFeed: a scoped, filtered, paginated read model over the four run tables
- 2026-10-30 task-391 Activity page: one live feed of every run type
- 2026-10-30 task-396 RunFeed: exclude the deployment sentinel and non-migration deployments
- 2026-10-30 task-397 Activity progress: render through the shared progress-line partial
- 2026-10-30 task-398 Activity filter tests: prove the type filter with a cross-type row
- 2026-10-30 task-399 Activity empty state: blank filters and the feed total
- 2026-10-30 task-400 i18n: wrap the feed's labels, titles and duration units
- 2026-10-30 task-401 RunFeed contract tests: ordering tie-breaks and per-type mapping
- 2026-10-30 task-402 Verification deep-link tests: drive the query string and assert the reset
- 2026-10-30 task-403 Deployment deep-link tests: drive the query string and assert the guard
- 2026-10-30 task-404 Restore deep-link negative test: state and policy
- 2026-10-30 task-405 Deep-link highlight tests: ring width, scroll hook, in-flight restore
- 2026-10-30 task-406 Activity to deep-link contract test: RunFeed URLs resolve to page markers
- 2026-10-30 task-407 Classification rules: declare subpath excludes and persist them
- 2026-10-30 task-408 Plan items: resolve classification subpath excludes to host paths
- 2026-10-30 task-409 Restic backup: pass plan-item excludes as --exclude
- 2026-10-30 task-410 Immich rule: auto-exclude the thumbs subpath and document it
- 2026-10-30 task-411 Plan page: show auto-excluded subpaths with their reason
- 2026-10-31 task-412 Curated rule excludes: validate the reason type
- 2026-10-31 task-413 Plan diff: include auto-excludes in the item snapshot
- 2026-10-31 task-414 Plan auto-excludes: one accessor for runner and page
- 2026-10-31 task-415 E2E: shipped Immich rule reaches restic --exclude
- 2026-10-31 task-416 Docs: auto-exclude reclassify prerequisite and claim sites
- 2026-10-31 task-417 Heuristic: match cache substrings in host and mount paths
- 2026-10-31 task-418 Classifications: keep Edit on correction-derived EXPLICIT rows
- 2026-10-31 task-420 Connection probe: fail the scan when findmnt is unreadable
- 2026-10-31 task-419 Shared mounts: exclude by default with a personal-correction opt-in
- 2026-10-31 task-421 Shared mounts: ASK by default instead of silent EXCLUDE
- 2026-10-31 task-422 Classifications: undo a personal correction
- 2026-10-31 task-423 Classifications: render sizes with ByteSize, not the intl-dependent Number helper
- 2026-10-31 task-424 Curated rules: match the real Immich image slug
- 2026-10-31 task-425 Classification: a personal correction keeps the curated rule's subpath excludes
- 2026-10-31 task-427 Plan skip policy: shared mounts are SKIP, not ASK
- 2026-10-31 task-428 Plan page: manual Skip/Unskip per item
- 2026-10-31 task-429 Compose staging errors: name the staging-tree remediation on permission denied
- 2026-10-31 task-430 Metrics page: backup savings card first in the per-server card grid
- 2026-10-31 task-431 Server show: mark shared remote mounts in the disk layout table
- 2026-10-31 task-432 Sidebar: show the deployed build version at the bottom of the side menu
- 2026-10-31 task-433 Discovery: ignore autofs triggers when resolving the mount backing filesystem
- 2026-10-31 task-434 Restore snapshot browser: scrollable listing pane on mobile
- 2026-10-31 task-426 Design: stable image to app slug mapping for curated rules
- 2026-10-31 task-436 Snapshot browser modal: cap the dialog to the viewport width
- 2026-10-31 task-435 Delete run: forget the restic snapshot before removing the record
- 2026-10-31 task-437 Migrate modal: separate the stack-start checkbox from the managed warning
- 2026-10-31 task-438 Version display: automatic deployed-commit fallback for the dev resource
- 2026-10-31 task-439 Sidebar version: label the deployed commit and use the brand-mandated mono value
- 2026-11-01 task-440 Design: per-server backup repositories (ADR 0006 + doc updates)
- 2026-11-01 task-441 Schema: backup repositories entity and nullable backup link
- 2026-11-01 task-442 Provision a repository when a server is assigned a storage account
- 2026-11-01 task-443 Backup runs use the server's own repository
- 2026-11-01 task-444 Restore and migration use the backup's pinned repository
- 2026-11-01 task-445 Prune each repository independently
- 2026-11-01 task-446 Record-only deletion with strong confirmation and remote-data warning
- 2026-11-01 task-447 Recovery kit download and audit event
- 2026-11-01 task-448 Purge remote snapshots for one repository
- 2026-11-01 task-449 Repositories tab: per-server repos, reveal, kit, purge, and record delete
- 2026-11-01 task-450 Contract: backups are repository-only and destinations are account-only
- 2026-11-01 task-451 Authorize the repository purge and bound its state
- 2026-11-01 task-452 Record purge guard refusals and surface them honestly
- 2026-11-01 task-453 Make the purge affordance match the destruction it causes
- 2026-11-01 task-454 Require consent for the record-only repository delete
