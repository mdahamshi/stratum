## 14 — Deep analysis & gap round

Design settled by grilling session 2026-09-20. This phase is an **umbrella** that
produces triaged findings, not direct implementation: three sequenced
sub-rounds, each ending in a findings list bucketed **must-fix / should-fix /
idea**, reviewed and triaged with the user before any fix task exists. Fix
tasks land as normal worker tasks under the umbrella.

**Exit criteria / gate for phase 15:** all three findings lists triaged, and the
**must-fix bucket is empty**. No phase-15 (CI/CD) worker launches while a
must-fix finding is open. Should-fixes and ideas queue normally afterwards.
**Gate met 2026-10-09:** the remaining must-fix (P14C-5) was abandoned by user
decision — emptied by approved abandonment, not by a fix.

- [x] **14a — Spec-vs-code gap audit** (7.5-style). Doc-vs-code audit across
      `docs/architecture.md`, `classification-model.md`, `backup-model.md`,
      `verification-model.md`, `roadmap.md`, `ui-foundations.md`: spec promises
      that were never scheduled, half-done items, drift. Must include a decision
      pass on the **parked C1–C7 spec reconciliations** (phase-7.5's "parked"
      list: UNKNOWN 0-vs-42% confidence example, §0.1 REVIEW wording vs ASK
      matrix, global-vs-per-plan schedules, `ClassificationResolution` naming,
      phase-numbering schemes, lowercase `unknown`/`CACHE` leftovers, §5 worked
      arithmetic) — one doc per item, frozen-model files touched only with
      explicit user approval per item.
      **Done 2026-10-08 (task-009, findings in `.scratch/phase-14a-findings.md`).**
      User decisions executed: P14A-5 global-vs-per-plan schedules (task-012),
      C1 confidence-0 + C4 Classification naming + C6/C7 resolved (task-013).
      Still parked→abandoned 2026-10-09: C2 (§0.1 wording note), C5
      (phase-numbering cross-ref) — abandoned by user decision; spec prose stays
      as-is.
- [x] **14b — Architecture / deep-modules pass.** `codebase-design` vocabulary;
      hunt for shallow modules, awkward seams, duplicated logic (per
      `improve-codebase-architecture` direction). Output is a report with
      concrete module candidates, not refactors.
      **Done 2026-10-08 (task-010, findings in `.scratch/phase-14b-findings.md`).**
      Executed candidates: staleness-query consolidation (task-014), policy↔included
      contract test (task-015), DuePlanScheduler extraction (task-016),
      VerificationRunLifecycle (task-017). Deferred: SshServerExecutor deepening (L),
      verification-job user-resolution seam, BackupPlanBuilder classification source.
- [x] **14c — Security hot-spots.** Beyond phase-12 scope. Heads the list:
      **backup-destination credentials stored plaintext** (flagged at phase 5,
      `StoreBackupDestinationRequest`/`UpdateBackupDestinationRequest`) — a
      prod deploy makes this live. Also: SSH key handling at rest, Horizon
      dashboard auth, sudoers surface, audit-log coverage gaps.
      **Done 2026-10-08 (task-011, findings in `.scratch/phase-14c-findings.md`).**
      Credentials + SSH keys + sudoers verified clean with evidence.
      **P14C-5 audit-log gaps (was must-fix): ABANDONED by user decision
      2026-10-09** — SERVER_DELETE, SSH_KEY_GENERATE/REVOKE, DESTINATION_* keep
      their enum values but gain no call sites; destructive-action actions stay
      outside the audit trail (accepted trade-off). **P14C-3 Horizon gate empty
      whitelist (should-fix): ABANDONED** — whitelist intentionally left empty.
      Phase-15 gate satisfied by abandonment.
