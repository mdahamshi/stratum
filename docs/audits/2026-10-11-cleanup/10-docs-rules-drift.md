# Audit 10 — Docs and rules drift

## Method and searches

Scope: **prose/docs and `.ai/rules/*.md` disagreeing with the code they describe, or
with each other.** The hunt covers (a) frozen spec (`docs/architecture.md`,
`classification-model.md`, `backup-model.md`, `verification-model.md`) claiming something the
code no longer does, (b) `.ai/rules/*.md` convention drift — a rule that would send a future
agent the wrong way, (c) stale references to classes, columns, queues, or status that have
since changed, and (d) dead relative links. Doc-vs-code only: this audit records drift, it does
not reconcile it.

Read-only: no production, test, or doc file was edited. `git status --porcelain` is empty apart
from this file.

Dedupe: `.scratch/phase-14a-findings.md` (primary), `.scratch/phase-14b-findings.md`,
`.scratch/phase-14c-findings.md`, `.scratch/test-audit-2026-10-08.md`,
`docs/build-order/phase-16-post-audit-improvements.md`,
`phase-17-engineering-review-remediation.md`, `phase-18-backup-pipeline-review.md`, and
`docs/audits/2026-10-11-cleanup/01-09*.md`. The **C1–C7 parked reconciliations** (phase-14a —
C2 §0.1 wording, C4 `ClassificationResolution` naming, C5 phase-numbering schemes, C6
CACHE/unknown leftovers, and P14A 6 button hierarchy) are treated as settled/abandoned and are
referenced, not re-litigated. The **known-open** curated-corpus count (18 apps vs "~25") and
`mount_scope`-as-bare-string are referenced, not re-reported. **task-012** (roadmap Phase 7),
**task-013** (C1/C4/C6/C7), and **task-004** (restic manifest keys) are shipped alignments and
are not findings.

Searches run:

1. **Dead-link sweep** — extracted every relative markdown link target from `docs/`,
   `AGENTS.md`, and `.ai/` (`grep -rhoE '\]\(([^)]+)\)'`); all six unique targets
   (`./architecture.md`, `./backup-model.md`, `./classification-model.md`, `./roadmap.md`,
   `./ui-foundations.md`, `./verification-model.md`) resolve, and the two ADR-0001 anchor links
   (`#amendment-2026-10-01-gf-34a`, `#amendment-2026-10-03-p1-7`) match their `## Amendment (…)`
   headings. No dead links.
2. **`app/*.php` path-existence sweep** — pulled every unique `app/...php` path written in
   prose (`grep -rhoE 'app/[A-Za-z0-9_/]+\.php' docs/ AGENTS.md .ai/ | sort -u`) and checked it
   exists. 110/111 exist; the one missing is `app/Models/ClassificationRule.php` (AUD-10-04).
3. **Frozen-doc × code sweeps** — `ClassificationRule` across `docs/ .ai/ app/ database/`;
   `ssh_key`/`legacy` across `app/ database/` and the dedupe set; `local-lvm`/`local-zfs` across
   `docs/ app/` and the dedupe set; `timeoutSeconds` across `.scratch/ docs/build-order/
   docs/audits/`; `NOT_BACKABLE`/`is_not_backable` across `docs/ app/`.
4. **Queue-name sweep** — every `onQueue('<name>')`/`$queue = '<name>'` in `app/` cross-read
   against `config/horizon.php`'s supervisor `queue` arrays and against the two docs that
   enumerate the queue list.
5. **Rules-vs-code sweep** — every `.ai/rules/*.md` file read against the class it governs
   (classification matcher count, `ServerExecutor` interface, Disk Layout pool sourcing,
   `DiskLayoutAdvisory` columns, `.ai/rules/index.md` globs).
6. **History/verification** — `git log` on `NotBackablePathMatcher`, `ClassificationEngine`,
   `ServerExecutor` (`-S timeoutSeconds`), `RecoveryScoreCalculator`, `Jenkinsfile` to date each
   drift and confirm the code side is the current state.
7. **Dedupe probe** — each finding below grepped against the dedupe set; none is recorded there.

Marked **checked-clean**: `docs/backup-model.md` §1/§5, `docs/roadmap.md` phase headings,
`.ai/rules/{app,backup-planning,storage-discovery,feature,general,laravel,models,pages,plans-ui,
restore,contracts,connection-probe,unit,views,support-views,backup-engine}.md`, and the
`docs/agents/{issue-tracker,triage-labels}.md` docs — no new drift found.

---

## Findings

**AUD-10-01 · SHOULD-FIX · doc-index duplication · `docs/README.md:12-13` · evidence · impact ·
proposed fix · S · none · VERIFIED**

- **Evidence.** The index table has the same `roadmap.md` row twice (lines 12 and 13 are
  byte-identical). Line 3 correctly says "these six files" — the six unique docs — so the table
  renders seven rows.
- **Impact.** A reader following the index sees a duplicated entry; harmless to code, but it is
  the first thing anyone reads and signals the index isn't maintained.
- **Proposed fix.** Delete line 13.

**AUD-10-02 · SHOULD-FIX (FROZEN — escalate for approval) · frozen-spec vs code (resolution
order) ·
`docs/classification-model.md:206-217`, `docs/architecture.md:130`,
`.ai/rules/classification.md:13,40` · evidence · impact · proposed fix · M · none · VERIFIED**

- **Evidence.** `classification-model.md` §3.1's "Resolution order becomes" list enumerates
  **five** steps (1 EXPLICIT metadata → 5 UNKNOWN, lines 209-214) and its Implementation line
  enumerates **five** matcher classes (line 217) — the NOT_BACKABLE host-fact step is absent.
  The code has **six** steps: `ClassificationEngine`'s own docblock lists "0. EXPLICIT —
  NOT_BACKABLE host fact … 5. UNKNOWN" and says "each of the six steps"
  (`app/Services/ClassificationEngine.php:22-35`), the constructor injects six matchers
  (`:44-51`), and `app/Services/Classification/NotBackablePathMatcher.php` exists.
  `.ai/rules/classification.md:13` ("All five landed", "Keep all five matcher classes") and
  `:40` ("all five matchers remain read-only") are stale by the same one. `docs/architecture.md:130`
  states `Classification.data_nature` is `PERSISTENT / REGENERATABLE / DERIVED / UNRESOLVED` —
  omitting `NOT_BACKABLE` (which `app/Enums/DataNature.php` defines and §0.1 line 26 documents).
  GF-13 (`docs/build-order/phase-7.5-gap-fill.md:83-93`) explicitly added spec rows only to
  `classification-model.md` §0.1 and `backup-model.md` §1; §3.1 and the architecture field list
  were left behind.
- **Impact.** §3.1 is the frozen description of the core IP's resolution order and now
  under-states it by a whole step; `architecture.md`'s frozen domain model under-states the
  `data_nature` enum. A reader (or agent) implementing from the spec would build a five-step
  engine and miss the never-backable early step entirely.
- **Proposed fix.** Add step 0 (`NOT_BACKABLE` host fact → `NotBackablePathMatcher`) to §3.1's
  ordered list and matcher enumeration, add `NOT_BACKABLE` to `architecture.md:130`, and change
  `.ai/rules/classification.md` "five"→"six" and "steps 1–4"→"steps 0–4". Frozen files — record
  for explicit user approval rather than editing.

**AUD-10-03 · SHOULD-FIX (FROZEN — escalate for approval) · frozen-spec / self-contradicting rule
vs code (interface signature) · `docs/architecture.md:11-16`, `.ai/rules/services.md:34-35` · evidence ·
impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `architecture.md` writes the frozen interface as
  `execute(Server $server, string $command): CommandResult` (two args, lines 12-15). The code is
  `execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult`
  (`app/Contracts/ServerExecutor.php:30`). `.ai/rules/services.md:35` then states the interface
  surface is "**exactly** `execute(Server, string): CommandResult` and `disconnect(Server): void`
  — **nothing else**" (the same two-argument contract is repeated at `:23`), while the same file
  at `:43` documents "`ServerExecutor::execute()`'s optional `$timeoutSeconds` argument". The rule
  file contradicts itself and the code in the same file.
- **Impact.** A future agent reading `services.md:35` is told the third parameter does not exist
  and "must not add one"; the parameter is already on the interface and is load-bearing for the
  batched `du`/`find` wide-window design. The frozen architecture block is also one revision
  behind.
- **Proposed fix.** Update `architecture.md`'s interface block to the three-argument signature
  and reconcile `services.md:35` with `:43` (the interface has an optional per-command timeout;
  it still has no `probe`/`connectivity` method — only that part of the sentence is true).
  Frozen file — record for explicit user approval.

**AUD-10-04 · SHOULD-FIX (FROZEN — escalate for approval) · stale doc reference to a removed model ·
`docs/architecture.md:107`, `docs/classification-model.md:246` · evidence · impact · proposed
fix · S · none · VERIFIED**

- **Evidence.** `architecture.md:107` lists `ClassificationRule` as an INTELLIGENCE domain
  entity, and `classification-model.md:246` names `app/Models/ClassificationRule.php` as
  implementation. No such model or factory exists; the `classification_rules` table was dropped
  by `database/migrations/2026_10_02_000001_drop_classification_rules_table.php`, and the curated
  table ships as the `config/classification_rules.php` config array. `classification-model.md:246`
  names both the config file (correct) and the model (removed) in the same sentence.
- **Impact.** The frozen domain model advertises an entity that does not exist; the model-absence
  itself is already tracked (`docs/audits/2026-10-11-cleanup/01-dead-code-domain-service.md:65`,
  `phase-16` "Can defer"), but the *spec* still points implementers at the phantom class.
- **Proposed fix.** Drop `ClassificationRule` from `architecture.md:107` (the curated table is
  config, not a model) and delete the `app/Models/ClassificationRule.php` clause from
  `classification-model.md:246`. Frozen files — record for approval.

**AUD-10-05 · SHOULD-FIX · stale doc claim (dropped column) · `docs/ui-foundations.md:169-171`
· evidence · impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `ui-foundations.md` §"Server pages" states "A legacy `servers.ssh_key` column
  still exists for pre-1.8 servers and is used as a fallback until the user regenerates a proper
  keypair; it is never exposed in the form." The column was dropped by
  `database/migrations/2026_09_13_022106_drop_ssh_key_from_servers_table.php` (guarded
  `Schema::hasColumn(...) dropColumn`), `App\Models\Server` has no `ssh_key` property or fillable
  (only `ssh_key_id`, `Server.php:22,34,47-49`), and there is no fallback — `.ai/rules/services.md:14`
  says "there is no legacy fallback; the old `servers.ssh_key` column was dropped in 1.8," and
  `app/Services/SshServerExecutor.php` `privateKey()` throws when `ssh_key_id`/`sshKey` are null.
- **Impact.** Two docs in the same repo directly contradict each other; the UI doc describes a
  fallback path an implementer might "restore" or assume is tested.
- **Proposed fix.** Replace the sentence with the current fact (the legacy column was dropped;
  SSH auth reads `ssh_key_id` → `UserSshKey.private_key` only).

**AUD-10-06 · SHOULD-FIX · rule contradicts frozen spec (forbidden fallback) ·
`.ai/rules/pages-servers.md:9` · evidence · impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `pages-servers.md:9` says the Disk Layout hypervisor script's pool comes "from
  host.proxmox_storage_pools (never hardcoded local-lvm **except as fallback**)".
  `docs/backup-model.md` §5.2 (str-014 follow-up) says the opposite in bold: "**No fallback
  `local-zfs` or `local-lvm` ever used**"; `docs/roadmap.md` Phase 4.5 records "Removed hardcoded
  `local-zfs`/`local-lvm` fallbacks … UI pool selector: autodetected pools → dropdown; empty pool
  list → required free-text input, disabled Generate"; and the code comment matches
  (`app/Services/DiskLayout/ScriptGenerator.php:22-24` — "never hardcoded to `local-lvm`"). The
  only remaining occurrences of the strings in code are explanatory comments
  (`ScriptGenerator.php:22-24`, `ProxmoxGuestDetector.php:32-33`).
- **Impact.** A rule file (loaded by glob for `app/Services/DiskLayout/**`, the DiskLayout mapper,
  and the server pages) instructs future agents that a `local-lvm` fallback is acceptable —
  directly contradicting the frozen backup model and the shipped behavior, on the exact
  Proxmox-advisor surface where the no-fallback rule was a deliberate decision.
- **Proposed fix.** Delete "except as fallback" so the rule matches `backup-model.md` §5.2
  (never hardcoded; empty pool list → required free-text input, Generate stays disabled).

**AUD-10-07 · SHOULD-FIX · stale doc reference (queue list) ·
`docs/agents/deploy-runbook.md:45`, `docs/build-order/phase-15-cicd.md:11` · evidence · impact ·
proposed fix · S · depends-on: phase-17 16f (verification supervisor) · VERIFIED**

- **Evidence.** Both docs enumerate the Horizon queues as `default, discovery, backup, restore,
  cleanup` (five). `config/horizon.php:265-267` defines a sixth supervisor with
  `'queue' => ['verification']`, and verification jobs dispatch to it
  (`app/Jobs/RunVerificationJob.php:52`, `app/Jobs/RunVerificationNowJob.php:44`). phase-17
  (`docs/build-order/phase-17-engineering-review-remediation.md:63-71`) records that the
  `verification` queue was previously dead and the `verification` supervisor was added to consume
  it — the docs were not updated in that change.
- **Impact.** The deploy runbook ("What Runs Where") under-reports the running workers; an
  operator sizing/health-checking Horizon from the runbook would omit the queue that executes
  verified-restore runs.
- **Proposed fix.** Add `verification` to the queue list in both places (the phase-15 doc is
  historical; the deploy runbook is the live operational one).

**AUD-10-08 · SHOULD-FIX (FROZEN — escalate for approval) · stale frozen field list ·
`docs/architecture.md:144-147` · evidence · impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `architecture.md`'s frozen `DiskLayoutAdvisory` block lists
  `script_path / script_content` (line 144) plus `generated_at`/`confirmed_run_at`. The model and
  schema gained `host_script_content`, `guest_script_content`, and `host_confirmed_at`
  (`database/migrations/2026_09_11_104809_add_host_guest_script_columns_to_disk_layout_advisories.php:15-17`;
  `app/Models/DiskLayoutAdvisory.php:34-40`). `.ai/rules/pages-servers.md:11-12` documents the
  two-step split (str-016) and states the legacy single `script_content` blob is no longer written
  by new generations.
- **Impact.** The frozen domain model's advisory field list no longer matches the shipped
  two-step host/guest script flow, so a reader can't tell that `script_content` is legacy and that
  `host_confirmed_at` gates the guest step.
- **Proposed fix.** Extend the frozen `DiskLayoutAdvisory` block with `host_script_content`,
  `guest_script_content`, and `host_confirmed_at`, marking `script_content` legacy. Frozen file —
  record for approval.

**AUD-10-09 · SHOULD-FIX (FROZEN — escalate for approval) · stale status claim (deferred vs
implemented) ·
`docs/verification-model.md:35` · evidence · impact · proposed fix · S · none · VERIFIED**

- **Evidence.** `verification-model.md` §2 says "The scoring calculator (`RecoveryScoreCalculator`)
  is Phase 8 — deferred, see `build-order.md`." The class is fully implemented
  (`app/Services/Verification/RecoveryScoreCalculator.php`; `.scratch/phase-14a-findings.md:40-44`
  records all six components + both modifiers implemented and matching the §5 worked examples),
  and `docs/build-order.md` marks phase 8 ("Verified restore + Recovery Score") **done**. (The
  "Phase 8" number itself is consistent with `build-order.md`'s numbering, not the roadmap's —
  that scheme question is C5, abandoned.)
- **Impact.** The frozen verification model tells a reader the core scoring calculator does not
  exist yet, contradicting both the code and the build-order index.
- **Proposed fix.** Change "is Phase 8 — deferred, see `build-order.md`" to "is implemented
  (`app/Services/Verification/RecoveryScoreCalculator.php`), phase 8". Frozen file — record for
  approval.

**AUD-10-10 · IDEA · stale wording · `docs/agents/domain.md:23` · evidence · impact · proposed
fix · S · none · VERIFIED**

- **Evidence.** `domain.md`'s frozen-spec list calls `docs/build-order/phase-7.5-gap-fill.md`
  "current gap-fill tracking (index: `docs/build-order.md`)". Phase 7.5 is complete
  (`docs/build-order.md` lists it "done (rounds 1–12)") and the live tracking index is
  `docs/build-order.md` itself, which is now through phase 18.
- **Impact.** Minor: "current" invites a reader to treat a closed phase file as the live backlog.
- **Proposed fix.** Reword to "gap-fill round history (live index: `docs/build-order.md`)".

---

## Referenced, not re-reported

- **Curated corpus count** — `docs/classification-model.md:244` says "~25-app rule table"; the
  catalogue is 18 slugs (`config/classification_rules.php`). Known-open (phase-16 "Can defer");
  already tracked, not a new finding.
- **`mount_scope` bare string** — `app/Models/StorageItem.php:34,56,117` stores it as a plain
  string; known-open, referenced only.
- **C1–C7** — phase-14a parked reconciliations, settled/abandoned by user decision (C2/C5
  abandoned; C1/C4/C6/C7 resolved via task-013). Not re-litigated.
- **Button variant/size hierarchy** — P14A-6 (`.ai/rules/pages.md:23` documents a `size=sm`
  "Retry scan" button while `ui-foundations.md` says no `size=sm` on page-level buttons); already
  recorded in phase-14a, not re-reported.
- **Dead-code side of `ClassificationRule`** — the absent model/factory is AUD-01 / phase-16; this
  audit only reports the *doc reference* to it (AUD-10-04).
- **task-012 / task-013 / task-004** — shipped alignments; treated as the baseline, not findings.

## Summary

Ten findings: **zero MUST-FIX**, **nine SHOULD-FIX**, and **one IDEA**. None of these is a
data-loss, false-recoverability, security, or invariant-violation risk — this is a docs/rules
slice — so the bucket floor is SHOULD-FIX. **Five of the nine SHOULD-FIX findings touch a frozen
spec file and are escalated for explicit human approval, not fixed here**: `classification-model.md`
§3.1 and `architecture.md` no longer describe the six-step resolution order / `NOT_BACKABLE`
nature (AUD-10-02), the frozen `ServerExecutor` interface omits the load-bearing `$timeoutSeconds`
parameter that `.ai/rules/services.md` simultaneously denies (`:35`) and documents (`:43`)
(AUD-10-03), the frozen domain model still lists the removed `ClassificationRule` entity
(AUD-10-04), the frozen `DiskLayoutAdvisory` field list predates the host/guest script split
(AUD-10-08), and the frozen verification model calls an implemented calculator "deferred"
(AUD-10-09). The remaining four are non-frozen and mechanical: `.ai/rules/pages-servers.md`
permits the `local-lvm` fallback the frozen `backup-model.md` §5.2 explicitly forbids
(AUD-10-06), a duplicated `docs/README.md` row (AUD-10-01), a stale `servers.ssh_key`
legacy-fallback claim in `ui-foundations.md` (AUD-10-05), and an incomplete Horizon queue list in
the deploy runbook (AUD-10-07). The lone IDEA is stale "current gap-fill tracking" wording in
`domain.md` (AUD-10-10). No dead links were found.
