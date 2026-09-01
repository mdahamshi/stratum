# Build order

Checklist for opencode/agent sessions. One phase (or sub-item) per session — don't let a
session run past its scope. Check items off as they land; update this file in the same
PR/commit as the work, same as any other doc in `docs/`.

Start every session with: *"Read AGENTS.md, then docs/README.md, then whichever docs it
points you to for this task."* Then name the specific item below.

---

## -1 — Repo analysis (do this first, every fresh build, read-only)

Before any implementation session. Output is a written report, not code changes — if the
agent starts fixing things mid-analysis, stop it and make fixing a separate session so the
report stays a clean, reviewable snapshot of *actual* state vs. spec.

Prompt shape: *"Read `AGENTS.md`, `docs/README.md`, and all five docs. Then read the
existing skeleton (models, enums, service class signatures, config) and produce a report:
what exists, what matches spec, what's missing, what contradicts spec, and what looks
implemented but untested. Do not modify any files."*

- [ ] Enum audit — do `DataNature`, `Tier`, `Policy`, `DiskLayoutAdvisory::status` etc.
      match the doc-defined value sets exactly (names and casing)?
- [ ] Migration audit — do existing migrations already have the four gap-fix fields
      (`UserClassificationCorrection` table, `DiskLayoutAdvisory` status columns,
      `BackupPlanItem` unique constraint, `BackupPlan.previous_plan_id`), partially, or
      not at all?
- [ ] `ServerExecutor` contract — does the interface signature in the skeleton match
      `architecture.md` exactly? Any code that bypasses it and shells out directly?
- [ ] `BackupPolicyResolver` — does the "implemented match logic" mentioned in project
      state actually cover the full `(data_nature, tier)` table in `backup-model.md` §1,
      or a subset?
- [ ] Stray `UNKNOWN`-as-`data_nature` usage — grep for it explicitly, list every hit with
      file/line, don't just report a yes/no
- [ ] Anything in the skeleton that isn't in the frozen domain model at all (naming drift,
      extra fields, models not in the 12-model list) — flag, don't silently keep or remove
- [ ] Dependencies/config — does `composer.json` match the stated stack (PHP 8.4, Laravel
      12, Livewire 3, Pest, Larastan, Pint)? Flag any version drift before it becomes a
      compatibility surprise mid-build

Treat every finding as a flag, not an auto-fix. Turn confirmed gaps into their own checked
items under Phase 0 below (or a new phase, if analysis turns up something not covered by
the existing four gap fixes) — don't let this session quietly patch things itself.

---

## 0 — Domain model gap fixes

**Already resolved in the docs** (`classification-model.md` §3.1, `architecture.md`
`DiskLayoutAdvisory` fields, `backup-model.md` §1.2, `UNRESOLVED` rename — verified current
as of the latest `docs/` sync). What's left is making sure the *code* skeleton matches
before Phase 4 work goes deep — these are verification tasks, not spec work.

- [ ] `UserClassificationCorrection` — migration + model + resolution-order wiring exist
      and match `classification-model.md` §3.1 exactly (path_signature normalization,
      EXPLICIT-tier placement in resolution order)
- [ ] `DiskLayoutAdvisory` — migration includes `status`, `confirmed_run_at`,
      `last_restore_safety_result_id` per `architecture.md`
- [ ] `BackupPlanItem` — unique constraint on `(plan_id, storage_item_id)` exists;
      `BackupPlan` has `previous_plan_id` per `backup-model.md` §1.2
- [ ] `DataNature::UNKNOWN` → `UNRESOLVED` — **grep the codebase for any remaining
      `UNKNOWN` used as a `data_nature` value** (not `Tier::UNKNOWN`, which is correct and
      should stay) and fix any stragglers before Phase 2 work touches the enum

## 1 — Host connection & discovery

- [ ] `SshServerExecutor` implementing the `ServerExecutor` interface (`architecture.md`
      execution abstraction section)
- [ ] Connection probe: `uname`, `docker version`, `docker info`, `df`, `lsblk`, `findmnt`
      → `HostFact`
- [ ] Proxmox-guest detection as part of the same probe (`is_proxmox_guest`,
      `proxmox_guest_type`) — cached, not re-derived per run
- [ ] `StorageDiscoveryService` — `docker inspect` → `du` → `find`/`stat` → `StorageItem`
      records (no classification logic yet)

## 2 — Classification engine (the core IP)

- [ ] Tier/data_nature matrix as unit tests *first* — table-by-table from
      `classification-model.md` §1–§2, before matcher implementation
- [ ] EXPLICIT matcher — docker label convention, `.backup-policy` file
- [ ] EXPLICIT matcher — `UserClassificationCorrection` lookup (path_signature match)
- [ ] CONFIDENT matcher — curated rule table (`config/classification_rules.php`, ~25 apps)
- [ ] LIKELY matcher — generic heuristic patterns (`cache`, `tmp`, `tmpfs` mount, etc.)
- [ ] UNKNOWN fallback — always ask, log resolution (`classification-model.md` §5)
- [ ] Full resolution-order integration test (§3.1's five-step order, end to end)

## 3 — Backup planner

- [ ] `BackupPolicyResolver` — verify existing skeleton match logic against
      `backup-model.md` §1 table exactly; write missing tests
- [ ] `BackupPlanItem` provenance (`reason` string generation per match)
- [ ] Plan finalization gating — UNKNOWN blocks, REGENERATABLE doesn't
- [ ] Plan diffing — join on `previous_plan_id` chain, UNKNOWN-pile-over-time query

## 4 — Disk Layout Advisor (Proxmox wedge)

- [ ] Escalation check — `data_nature IN (DERIVED, REGENERATABLE)` +
      `host.is_proxmox_guest` + disk match (`classification-model.md` §4)
- [ ] Script generator — reviewable shell script output, never auto-executed
- [ ] `DiskLayoutAdvisory` status lifecycle wired to script generation /
      user-confirmed-run

## 5 — Backup engine

- [ ] restic wrapper — manifest → destination (S3/B2/R2/Wasabi/MinIO/Hetzner)
- [ ] `pg_dump`/`mysqldump` before volume snapshot for detected DBs

## 6 — Schedules & retention

- [ ] `CreateBackupJob`, `CleanupOldBackupsJob` via Horizon
- [ ] Retention policy config (7 daily / 4 weekly / 12 monthly default)

## 7 — Restore

- [ ] Selective restore into fresh location — never in-place
- [ ] Cache explicitly unselectable in restore UI (not just unchecked)

## 8 — Verified restore + Recovery Score

- [ ] Scratch-container restore test (spin up → restore → health check → teardown)
- [ ] `RecoveryScoreCalculator` — one test per component in `verification-model.md` §2
- [ ] Staleness cap + unknown-data penalty as independent, separately-tested modifiers
- [ ] Restore-safety check — VM vs. LXC branching per `verification-model.md` §3
- [ ] Regression tests against the two worked examples in §5 (94/100, 41/100)

## 9 — Demo asset

- [ ] Scripted disaster + recovery on your own homelab (content, not code — no session needed)

## 10 — Alerts & disk protection

- [ ] SSH-poll-based growth alerts (named causes, not just "disk full")

## 11 — Migration helper

- [ ] Copy persistent volumes + db, skip cache, to new host

## 12 — Security & hardening

- [ ] Encrypt SSH keys, S3 credentials at rest
- [ ] Audit log: user, action, resource, timestamp, IP, result
- [ ] SSH host key verification, API rate limiting

## 13 — Beta prep

- [ ] Metrics instrumentation (classification accuracy, backup size reduction, RTO, etc.
      per `roadmap.md` "Metrics that matter in beta")

---

## Explicitly not a session on this list

If a task seems to require one of these, stop — don't implement it speculatively:

- `AgentServerExecutor` (Go agent)
- Community/crowdsourced classification rules
- Teams / RBAC / SSO
- Kubernetes support
- Live Proxmox API integration (disk creation, automated migration execution)
- Managed/hosted control plane
