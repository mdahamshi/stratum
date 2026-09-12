## -1 — Repo analysis (do this first, every fresh build, read-only)

**Completed 2026-09-01.** Findings: zero domain code exists (stock Laravel Livewire
starter kit), Livewire 4 installed vs. docs saying v3 (resolved — keeping v4, docs
updated), PHP composer constraint (`^8.3`) and `composer.json` name/description stale,
sqlite vs. spec'd Postgres undecided. Full report is in the conversation history; action
items are folded into Phase 0 below. Re-run this phase (or at least its enum/grep checks)
after Phase 0 scaffolding lands, and again any time a long gap passes between sessions or
the skeleton changes significantly outside of following this checklist.

Before any implementation session. Output is a written report, not code changes — if the
agent starts fixing things mid-analysis, stop it and make fixing a separate session so the
report stays a clean, reviewable snapshot of *actual* state vs. spec.

Prompt shape: *"Read `AGENTS.md`, `docs/README.md`, and all five docs. Then read the
existing skeleton (models, enums, service class signatures, config) and produce a report:
what exists, what matches spec, what's missing, what contradicts spec, and what looks
implemented but untested. Do not modify any files."*

- [x] Enum audit — do `DataNature`, `Tier`, `Policy`, `DiskLayoutAdvisory::status` etc.
      match the doc-defined value sets exactly (names and casing)?
- [x] Migration audit — do existing migrations already have the four gap-fix fields
      (`UserClassificationCorrection` table, `DiskLayoutAdvisory` status columns,
      `BackupPlanItem` unique constraint, `BackupPlan.previous_plan_id`), partially, or
      not at all?
- [x] `ServerExecutor` contract — does the interface signature in the skeleton match
      `architecture.md` exactly? Any code that bypasses it and shells out directly?
- [x] `BackupPolicyResolver` — does the "implemented match logic" mentioned in project
      state actually cover the full `(data_nature, tier)` table in `backup-model.md` §1,
      or a subset?
- [x] Stray `UNKNOWN`-as-`data_nature` usage — grep for it explicitly, list every hit with
      file/line, don't just report a yes/no
- [x] Anything in the skeleton that isn't in the frozen domain model at all (naming drift,
      extra fields, models not in the 12-model list) — flag, don't silently keep or remove
- [x] Dependencies/config — does `composer.json` match the stated stack (PHP 8.4, Laravel
      12, Livewire 3, Pest, Larastan, Pint)? Flag any version drift before it becomes a
      compatibility surprise mid-build

Treat every finding as a flag, not an auto-fix. Turn confirmed gaps into their own checked
items under Phase 0 below (or a new phase, if analysis turns up something not covered by
the existing four gap fixes) — don't let this session quietly patch things itself.

---

