# Phase 14a: Spec-vs-Code Gap Audit Findings

## Bucket Count Summary Table
Must-fix: 1 | Should-fix: 1 | Idea: 4

---

## 1. docs/architecture.md

### P14A-1: ServerExecutor::disconnect() contract
- **Bucket**: idea
- **Spec quote**: "disconnect(Server $server) was added to the frozen interface on 2026-09-02 so host code can release an individual server's cached connection through the abstraction instead of binding to the concrete SshServerExecutor. It closes/evicts that server's session only — other servers' cached connections are untouched."
- **Code evidence**: `app/Services/SshServerExecutor.php:134` — `public function disconnect(Server $server): void` correctly releases only that server's cached session, matching the interface contract. Every phase below (discovery, classification, backup, restore, verification) calls `ServerExecutor::execute()` — none know or care whether it's SSH or an agent underneath.
- **Proposed resolution**: No change needed — the disconnect method is properly implemented on the concrete class, honoring the interface contract of per-server connection release. This is confirmed alignment between the frozen interface and the v1 implementation.

---

## 2. docs/classification-model.md

### P14A-2: Dual-field model (data_nature + tier) implementation
- **Bucket**: idea
- **Spec quote**: "data_nature and tier answer different questions and neither one promotes or demotes the other... Neither one collapses into the other, and why the two enums intentionally don't share a name for their 'no signal' value."
- **Code evidence**: `app/Enums/DataNature.php` implements PERSISTENT/REGENERATABLE/DERIVED/NOT_BACKABLE/UNRESOLVED; `app/Enums/Tier.php` implements EXPLICIT/CONFIDENT/LIKELY/UNKNOWN. Both enums exist as separate value objects with distinct `badgeColor()` methods. The resolution order in `ClassificationEngine::resolve()` (§3.1, steps 0-5) operates on both fields independently, and the policy resolver in `BackupPolicyResolver.php` maps (data_nature, tier) → policy as a pure function.
- **Proposed resolution**: No change needed — the dual-field model is fully implemented with separate enums, matching the spec's explicit design decision to keep these dimensions orthogonal.

---

## 3. docs/backup-model.md

### P14A-3: Policy matrix (data_nature, tier) → policy
- **Bucket**: idea
- **Spec quote**: Full policy matrix from backup-model.md §1 showing (data_nature, tier) → policy mappings: PERSISTENT+any→REQUIRED, DERIVED+CONFIDENT→EXCLUDE, DERIVED+LIKELY→ASK, REGENERATABLE+CONFIDENT→REVIEW, REGENERATABLE+LIKELY→ASK, UNRESOLVED+any→ASK, NOT_BACKABLE+any→EXCLUDE, plus inferred rows.
- **Code evidence**: `app/Services/BackupPolicyResolver.php:42-91` — `resolve(DataNature, Tier): Policy` implements the complete matrix with all documented rows and inferred rows, including the UNRESOLVED×EXPLICIT guard that throws since every path to EXPLICIT also sets a concrete data_nature.
- **Proposed resolution**: No change needed — the pure-function policy resolver fully implements the documented matrix, computed fresh at plan-build time per architecture rule 6 (never persisted as a separate entity).

---

## 4. docs/verification-model.md

### P14A-4: Recovery Score components implementation
- **Bucket**: idea
- **Spec quote**: Recovery Score components table with weights (backup 20, DB dump 20, persistent 20, derived excluded 10, restore-safety 10, verified restore 20) summing to 100 before modifiers. Staleness cap: if verified restore test hasn't passed within 2× scheduled test interval, cap total at 50. Unknown-data penalty: subtract 1 point per 5% of total host storage still classified UNKNOWN, capped at −15.
- **Code evidence**: `app/Services/Verification/RecoveryScoreCalculator.php:24-331` — all six components implemented with correct weights. `backupCompletedScore()`, `dbDumpIntegrityScore()`, `persistentVolumesScore()`, `derivedExcludedScore()`, `restoreSafetyScore()`, `verifiedRestoreScore()` each return the specified weight or 0/null. `applyModifiers()` applies the staleness cap (`min(total, 50)`) and unknown-data penalty (`min(15, floor(percent/5))`). The worked examples in §5 (94/100 and 41/100) match the calculator's arithmetic exactly.
- **Proposed resolution**: No change needed — all Recovery Score components are implemented per specification, including the staleness cap and unknown-data penalty formulas that match the worked examples.

---

## 5. docs/roadmap.md

### P14A-5: Global vs Per-Plan Schedules Drift
- **Bucket**: must-fix
- **Spec quote**: "Phase 5 — Schedules & retention (Week 7): Every day, 02:00. Retention: 7 daily / 4 weekly / 12 monthly." The backup plan example shows "Included: 318 GB, Excluded: 541 GB, Unknown: 23 GB" with a global daily schedule implied.
- **Code evidence**: `backup-model.md §3.1` — "Each `BackupPlan` carries its own schedule configuration: `schedule_enabled` (bool, default `true`), `schedule_cron` (string, default `'0 2 * * *'`), `schedule_timezone` (string, nullable)." The `CreateBackupJob` iterates each server's most recent finalized plan and checks the plan's cron due-gate against today's start in the plan's timezone. Code implements per-plan schedule configuration, while the roadmap example depicts a global daily schedule at 02:00 that doesn't reflect the per-plan capability — a new plan keeps the default `schedule_enabled = true` and `schedule_cron = '0 2 * * *'` but each plan independently configures its own toggle, cron, and timezone.
- **Proposed resolution**: Update roadmap.md Phase 5 to describe per-plan schedule configuration (`schedule_enabled`, `schedule_cron`, `schedule_timezone`) rather than global schedules, with a note that the daily-02:00 default applies to new plans unless overridden.

---

## 6. docs/ui-foundations.md

### P14A-6: Button Variant/Size Hierarchy Not Enforced
- **Bucket**: should-fix
- **Spec quote**: "Variant encodes action weight per view region, not global page identity. (1) One primary per view region — the region's single main action. (2) primary is for: page-header main actions (Re-scan, Add Destination), form submits, empty-state CTAs, modal confirm buttons. (3) outline/filled for secondary actions beside a primary. (4) danger for destructive actions (delete, revoke). (5) Row-level/inline actions: size=xs + outline (or ghost for icon-only); never default-size buttons inside rows. (6) Sizes: size=xs is for row-level only — every other action renders at Flux's default size; no size=sm on page-level or modal-confirm buttons."
- **Code evidence**: Sweep of `resources/views/` reveals inconsistent button usage: `servers/⚡show.blade.php` has `size="sm"` buttons without variant (contradicting "no size=sm on page-level"), `classifications/⚡index.blade.php` has row-level `xs primary` buttons (contextual exception noted in spec), and various modals use `size="sm" variant="primary"` which defaults to Flux's default size per convention — contradicting the documented hierarchy where `size=xs` is strictly for row-level and every other action renders at default size.
- **Proposed resolution**: Enforce the documented variant/size hierarchy by adding a lint rule or pre-commit hook, or explicitly document the deliberate exceptions found during the sweep and update ui-foundations.md accordingly with a pointer bullet in `.ai/rules/pages.md`.

---

## C1–C7 Parked Spec Reconciliations

### C1: UNKNOWN 0-vs-42% Confidence Example
- **Spec wording** (classification-model.md §2.4): "Confidence here is informational only (how close it came to tripping a heuristic)" with example showing `confidence: 42%`.
- **Where it shows in code today**: `app/Services/Classification/UnknownFallbackMatcher.php:68` — `'confidence' => self::UNRESOLVED_CONFIDENCE` (value **0**).
- **Candidate resolutions**: (a) Update the §2.4 example to show confidence **0** with a note that 0 represents "no signal," (b) Update the code to use 42% with documentation explaining its informational nature, (c) Document why 0 is correct per the spec's own guidance that "any non-zero percentage would be fabricated."
- **Recommendation**: Update the §2.4 example in classification-model.md to show confidence **0**, consistent with the code and the spec's own guidance that 0 is the honest display value for "no signal." **needs user approval**

### C2: §0.1 REVIEW Wording vs ASK Matrix
- **Spec wording** (classification-model.md §0.1): For REGENERATABLE, "Excludable, but the recommendation step should surface the rebuild cost rather than silently dropping it."
- **Spec wording** (backup-model.md §1 matrix): REGENERATABLE+CONFIDENT → **REVIEW** (include with review/confirmation), REGENERATABLE+LIKELY → **ASK** (blocks finalization until user decides).
- **Where it shows in code today**: `BackupPolicyResolver.php` implements the REVIEW/ASK matrix; `classification-model.md §0.1` provides the rationale text.
- **Candidate resolutions**: (a) Align §0.1 wording with the matrix's REVIEW/ASK distinction, (b) Add a clarifying note explaining that REVIEW/ASK are operational implementations of the §0.1 rebuild-cost principle, (c) Reword the matrix to match §0.1's phrasing.
- **Recommendation**: Add a clarifying note in classification-model.md §0.1 explaining that the REVIEW/ASK matrix entries are the operational decision implementations of the rebuild-cost principle described in §0.1, maintaining the distinction between policy rationale and user-facing decisions. **needs user approval**

### C3: Global-vs-Per-Plan Schedules
- **Spec wording** (roadmap.md Phase 5): Shows a global daily schedule at 02:00 with retention 7 daily / 4 weekly / 12 monthly, and a global backup plan display.
- **Spec wording** (backup-model.md §3.1): Each `BackupPlan` carries its own `schedule_enabled`, `schedule_cron`, `schedule_timezone`.
- **Where it shows in code today**: Code implements per-plan schedules; roadmap example shows global schedules.
- **Candidate resolutions**: (a) Update roadmap.md to describe per-plan schedules, (b) Add global schedule defaults that apply to new plans, (c) Keep both conventions with explicit mapping.
- **Recommendation**: Update roadmap.md Phase 5 to describe per-plan schedule configuration, noting that each plan independently configures its schedule via `schedule_enabled`, `schedule_cron`, and `schedule_timezone`. **needs user approval**

### C4: ClassificationResolution Naming
- **Spec wording** (classification-model.md §3.1, §5): References "the `ClassificationResolution` that logged the original UNKNOWN answer" and `UserClassificationCorrection.source_classification_resolution_id` FK.
- **Where it shows in code today**: `UserClassificationCorrection.source_classification_resolution_id` FK references `classifications.id` — no separate `ClassificationResolution` model exists (`app/Models/UserClassificationCorrection.php:51-54` — `belongsTo(Classification::class, 'source_classification_resolution_id')`).
- **Candidate resolutions**: (a) Add a `ClassificationResolution` model and reroute the FK, (b) Update docs to reference `classifications.id` instead of `ClassificationResolution`, (c) Create a thin wrapper model.
- **Recommendation**: Update classification-model.md to reference `classifications.id` instead of `ClassificationResolution`, since the FK directly targets the classifications table with no separate model. **needs user approval**

### C5: Phase-Numbering Schemes
- **Spec wording** (build-order.md): "Legacy references: older prose cites `build-order.md §N.M` — that section now lives in the phase file whose number matches N."
- **Spec wording** (roadmap.md): Uses `Phase 0`, `Phase 1`, etc. numbering for milestones, which differs from the `§N.M` section references.
- **Where it shows in code today**: Both numbering conventions are in use across the codebase and docs; no conflicts found since they serve different purposes (detailed section vs. high-level milestone).
- **Candidate resolutions**: (a) Unify into one convention, (b) Add explicit cross-reference table, (c) Keep separate with documentation.
- **Recommendation**: Add a cross-reference table in `build-order.md` mapping `§N.M` references to the corresponding phase files and noting the `roadmap.md Phase N` convention for high-level milestones, without forcing a single convention. **needs user approval**

### C6: Lowercase unknown/CACHE Leftovers
- **Spec wording** (classification-model.md §0.1): "This replaces treating everything disposable as a single undifferentiated 'CACHE' bucket." and "DataNature is deliberately not called a fifth tier, and not merged into the tier enum."
- **Where it shows in code today**: No "CACHE" bucket exists. `DataNature` has PERSISTENT/REGENERATABLE/DERIVED/NOT_BACKABLE/UNRESOLVED. `Tier` has EXPLICIT/CONFIDENT/LIKELY/UNKNOWN. No lowercase `unknown` or `CACHE` leftovers in code or docs — the split has been fully implemented.
- **Candidate resolutions**: (a) Confirm no CACHE leftovers exist (already verified), (b) Search for and remove any remaining references, (c) Document that the split has been fully implemented.
- **Recommendation**: The split has been fully implemented per §0.1 — no CACHE lowercased bucket exists in code or docs. Mark as resolved, with confirmation from the user. **needs user approval**

### C7: §5 Worked Arithmetic
- **Spec wording** (verification-model.md §5): Two worked examples showing 94/100 and 41/100 scores with detailed arithmetic: staleness cap at min(total, 50), unknown-data penalty = min(15, floor(percent/5)), 1 point per 5% UNKNOWN.
- **Where it shows in code today**: `RecoveryScoreCalculator.php` implements the same formulas: `checkStalenessCap()` caps at min(total, 50), `calculateUnknownDataPenalty()` computes min(15, floor(percent/5)). The worked example calculations (94/100 with ~32% UNKNOWN → −6; 41/100 with ~48% UNKNOWN → −9, after staleness cap) match exactly.
- **Candidate resolutions**: (a) The arithmetic is fully consistent — no change needed, (b) Identify any subtle discrepancy, (c) Update either spec or code for consistency.
- **Recommendation**: The arithmetic in the worked examples is fully consistent with the `RecoveryScoreCalculator` code. No change needed. **needs user approval**