## 7.5 — Gap-fill rounds (2026-09-12)

Deep doc-vs-code audit (build-order × classification/backup/verification specs ×
roadmap/ui-foundations × git history). These are spec-promised capabilities that
were never scheduled, plus follow-ups on half-done items. Approved by the user
2026-09-12; A2 = implement, A10 = formally deferred, corpus = spec-guided and
worker-authored.

- [x] **GF-1 — Curated CONFIDENT corpus, remaining ~22 apps** (`classification-model.md`
      §2.2). Matcher ships but the table has only jellyfin/immich/postgres and an
      explicit `TODO` (config/classification_rules.php:63). Author the rest
      spec-guided: PostgreSQL/MySQL/MariaDB/MongoDB/Redis; Jellyfin/Plex/Immich
      already in; Nextcloud/Vaultwarden/Ghost/WordPress/n8n/Gitea;
      Sonarr/Radarr/Prowlarr/qBittorrent; `node_modules/.cache`, `.next/cache`,
      build caches. **Every rule names `data_nature` explicitly per path** and
      carries the doc's confidence band (95–99 exact known path, 85–94 partial /
      pattern). App-group → separate atomic tasks; each extends the
      `CuratedRuleMatcherTest` table. Remove the TODO when done.
      — **Correction (2026-11-16, user decision, triage Q5 item 8):** the
      dev-infra category (`node_modules/.cache`, `.next/cache`, build caches) was
      **never** authored as curated rules and was deliberately not retro-authored —
      it ships as the generic disposable-pattern heuristics at **LIKELY** tier
      (`classification-model.md §2.3`), which resolves to **ASK** at plan-build
      time, never a silent auto-exclude. The above row's "Every rule names
      `data_nature` explicitly per path" therefore applies to the 18 distinct
      apps / 19 keys that ARE curated; dev-infra is covered by heuristic, not by
      rule. See the §2.2 amendment in `classification-model.md` for the canonical
      statement. (Append-only correction — the original GF-1 text is a record of
      the 2026-09-12 plan and is not rewritten.)
- [x] **GF-2 — UNKNOWN-resolution audit fields** (`classification-model.md` §5:
      "the schema should support it from day one"). Migration + capture of
      resolution context on the correction record: size, mount type, host OS/app
      context, chosen data_nature, engine tier before correction. UI display-only.
- [x] **GF-3 — Within-tier corroborating confidence nudge** (§3). LIKELY paths gain
      \*display\* confidence from `file_count` / `recently_modified_file_count` /
      `cache_dir_hits` (already gathered). Display-only: **never changes tier or
      behavior** (AGENTS rule 5); only a real rule match promotes a tier.
- [x] **GF-4 — Resolution-log → rule growth loop** (§6 + roadmap Phase 13). Surface
      `user_classification_corrections` to the operator with a reviewed "promote
      to curated rule" action that writes `config/classification_rules.php` —
      manual, in-repo, per-account review. No crowdsourcing/external rules repo
      (AGENTS rule 8).
- [x] **GF-5 — LXC persistent-mounting warning in guest script** (`backup-model.md`
      §5.1 follow-up fix). Audit the emitted guest script and add a regression test:
      it must flag `pct set <id> --mp0 …` for persistent LXC mounting and never
      invent an fstab/guest-internal mechanism.
- [x] **GF-6 — Backup fail-closed regression tests for D1–D7** (`backup-model.md` §2).
      One test per decision, focused on the invariants that have no checklist line:
      D2 detached+poll with 2h budget; D3 idempotent `restic cat config`→`init`;
      D4 **ALL detected DB dumps failed/skipped → backup FAILED**; env-only
      `RESTIC_PASSWORD` (never in argv); manifest/`--json` parse fail-close;
      one-RUNNING guard; finalized-plan requirement.
- [x] **GF-7 — Verification cadence** (`verification-model.md` §6 + §4). Weekly
      verified-restore schedule + more-frequent integrity checks; this defines the
      "2× scheduled test interval" input for the §4 staleness cap. Run-now trigger
      already itemized in §8.
- [x] **GF-8 — Restore-safety fold-back branch** (§2). Deferred: no
      `RecoveryScoreCalculator` exists until Phase 8. Parked below — revisit at Phase 8.
- [x] **GF-9 — Drop legacy `servers.ssh_key` via a real migration.** The column was
      removed by rewriting the create migration in-place (b8fe2a4); dev DBs from
      before 2026-09-06 keep a dead column (migration numbering even skips
      000018). Add the drop migration so every DB converges.
- [x] **GF-10 — `⚡` SFC convention fix.** `resources/views/pages/backups/destinations.blade.php`
      is the only Livewire page missing the `⚡` prefix. Rename to
      `⚡destinations.blade.php` (class-based component unchanged, `pages::backups.destinations`).
- [x] **GF-11 — Remove dead `config/restore.php` poll keys.** `ResticWrapper` reads
      `backup.poll_interval_ms` / `backup.max_run_seconds` (config/backup.php:28,34);
      restore.php's own `poll_interval_ms`/`max_run_seconds` (lines 16,22) are
      never read. Delete them so the polling contract lives in exactly one place.

Gap-fill round 2 (2026-09-12, from the live Home.l discovery failure + user design
pre-approval). Root cause found in production: Horizon's supervisor-1 `timeout => 60`
kills `ServerDiscoveryJob` mid-`du`, and the worker-level kill is
un-catchable inside the job's `catch (\Throwable)` → no `failScan`, server stuck in
`connection_status=discovering` for the full 2h staleness window. Fixes below.

- [x] **GF-12 — Discovery on a dedicated long-timeout Horizon queue.** Add a
      `discovery` supervisor to `config/horizon.php` (`timeout => 7200`, `tries => 1`,
      mirroring supervisor-1 shape) and route every `ServerDiscoveryJob` dispatch to
      the `discovery` queue. `ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS` (7200)
      stays the UI's staleness bound; the supervisor must never kill the job before
      it. Routing discovery off `default` also removes it from the
      Horizon/multiplex `queue:listen` contention.
      — **GF-12a done** (`str-030`, `bc1edb8`, supervisor config). **GF-12b done**
      (`str-031`): routed via `$this->onQueue('discovery')` in the constructor. The
      prompt's originally-prescribed `public string $queue = 'discovery';` is
      impossible on PHP 8.5 — `Illuminate\Bus\Queueable` declares `public $queue;`
      and a differing class-level default is an incompatible trait-property override
      (compile-time fatal). `onQueue()` is the correct single routing point; the
      regression guard `public bool $deleteWhenMissingModels = true;` was restored in
      the same round. `DU_TIMEOUT_SECONDS` raised 600 → 1200s for large-volume
      (multi-hundred-GB media/photo) full traversals — still bounded by the 7200s
      supervisor, so no out-of-band kill risk.
- [x] **GF-13 — `NOT_BACKABLE` data nature for never-backable paths.** New
      `DataNature::NOT_BACKABLE` (+ `Tier::EXPLICIT`) for mount roots that hold no
      copyable content: sockets/fifos/char/block devices (`/var/run/docker.sock`) and
      single-file bind mounts (`/etc/localtime`). Detected during discovery via a
      batched `stat -c %F` probe (GNU coreutils, parsed on the Laravel side — AGENTS
      rule 2), recorded as a StorageItem host fact, resolved to
      `NOT_BACKABLE`×`EXPLICIT` by a new early-step matcher, `EXCLUDE` in the policy
      matrix, and hidden from the results list. Spec rows added to
      `classification-model.md` §0.1 and `backup-model.md` §1.
- [x] **GF-14 — Long-running backup/restore/verification job supervision.** After
      GF-12 lands, audit `BackupRunner`/restore/verification jobs against Horizon's
      per-supervisor `timeout` and give each long-running job class a dedicated
      queue+supervisor the same way discovery gets one. Split into per-job tasks
      during implementation.

Gap-fill round 3 (2026-09-14, from the live plans-page dead end — grill session,
design pre-approved inline). Root cause: `BackupPlanBuilder::build()` has zero
production callers. A scan records facts only (the `StorageDiscoveryService`
header says the engine reads them "later"), classification is a manual button on
another page that stops after appending rows, so any server added through the UI
can never get a plan — the plans page per-server empty state is a dead end, and
the p11 migration wizard "latest plan finalized" guard is unsatisfiable. Frozen
docs are silent on triggers (`backup-model.md` §1: "whenever a plan is built"),
so this is wiring only — no domain change. Executes BEFORE the remaining p11
tasks (explicit taskwarrior depends edges, user decision 2026-09-14).

- [x] **GF-15 — Wire the plan-generation trigger: scan → classify → build as
      one pipeline.** GF-15a: `ServerDiscoveryJob` chains
      `ClassificationRunner::run` + `BackupPlanBuilder::build` after
      `discover`, still under DISCOVERING status; CONNECTED flips only after
      the full chain (one pipeline, one truth); stage-named `failScan`
      messages on local throwables; zero-classified guard — `run()` returns 0
      → skip the build (never persist a contentless plan: it would finalize
      trivially and silently back up nothing), still CONNECTED. GF-15b: the
      classifications page `reclassify` action also chains a build (same
      zero-guard) and refuses while a scan is in flight (info toast, mirroring
      the reScan `isScanActive` staleness window). GF-15c: plans page
      per-server empty state becomes state-aware — PENDING → scan link;
      CONNECTING/DISCOVERING → scan in progress; FAILED → `last_scan_error` +
      re-scan link; CONNECTED → informational "no classified storage to plan
      for" (an empty host is not an error).

Gap-fill round 4 (2026-09-27, from a live plans-page question — grill session,
design pre-approved inline; numbered GF-17 because the `gf16` taskwarrior tag
space was taken by the 2026-09-25 accordion round (str-095..098), which was
closed without a phase-file row here — pre-existing reconciliation gap, left
as-is). Root cause: discovery/classification is strictly per-server and has no
concept of shared storage. A host ZFS dataset exported via NFS to VMs (or
bind-mounted into containers) is discovered AGAIN on every consumer as an ordinary
storage item, classified by path heuristics, and can be REQUIRED — the same bytes
classified and backed up N times from N servers, restic dedup never crossing
plans/repos. The Excluded bucket also absorbs covered-by-parent (nested) items,
so the plans-page Excluded card can read far larger than the user expects.
Confirmed live on plan 17 (server Home, 2026-09-27): Excluded 1.117TB of a
1.118TB total, Required 0.74GB — the INCLUDED set protects configs only. The
nesting dedupe matched an EQUAL container mount_path across applications: Immich
`/data` (378GB, photos, user-corrected PERSISTENT/EXPLICIT/REQUIRED) was "covered
by parent" Redis's unrelated `/data` (5KB volume); Jellyfin `/data/photos`
(378GB, same dataset, second bind) chained onto it. The loop also mutates
`included` in place while iterating, making the outcome order-dependent. User
fact: in-VM mount paths are arbitrary (host dataset is `/mnt_server/data/photos`;
`/mnt/photos` matching on two VMs was coincidence), so `host_path` equality is
NOT an identity key either. User decisions 2026-09-27: identity is the RESOLVED
SOURCE (NFS export for remote mounts, bind `host_path` subtree for local,
docker volume name for volumes) — never a container-internal mount path;
REQUIRED items excluded without a real included same-source ancestor block
finalization (`blocked_reason`, review-pending — mirrors AGENTS rule 7 one
level up: the engine never silently drops data the user claimed); the fix is
folded into this round (no separate hotfix, user opted b).
User decisions 2026-09-27: back up shared data exactly once, at the owning server;
consumers' plans mask the mount with a reason; a shared mount whose source host is
NOT a Stratum server must surface for review (ASK), never silent-EXCLUDE — same
philosophy as UNKNOWN blocking. "Shared" is a where-the-data-lives fact from the
environment, NOT a data_nature judgment (frozen rule 4 — never collapse dimensions).

User decisions 2026-10-31: external/unresolved shared mounts are now EXCLUDED by
default instead of ASK — a shared mount is host-managed and the consumer must never
back it up, regardless of whether its source host resolves to a Stratum server. A
personal `UserClassificationCorrection` on the path is the explicit per-mount opt-in
that stands the shared gate down so the normal `(data_nature, tier)` matrix decides
(a PERSISTENT personal correction makes the item REQUIRED, with the note "shared
mount — personally classified; prefer backing up at the host"). External sources are
no longer surfaced for review and no longer block finalization.

User decisions 2026-10-31 (post-deploy revision): the earlier same-day EXCLUDE-by-default
decision is superseded — shared mounts are ASK by default (review pending, blocks
finalization), not silently EXCLUDED. A shared mount is host-managed and the consumer
must never silently back it up or silently drop it; surfacing it for a decision is
required. A personal `UserClassificationCorrection` on the path is the explicit
per-mount opt-in that stands the shared gate down so the normal `(data_nature, tier)`
matrix decides (a PERSISTENT personal correction makes the item REQUIRED, with the note
"shared mount — personally classified; prefer backing up at the host"). ASK blocks
finalization.

User decisions 2026-10-31 (post-deploy revision 2): the earlier post-deploy revision
(ASK by default) is superseded — shared mounts are SKIP by default (host-managed, not
backed up, no review, plan finalizes), not ASK and not EXCLUDED. A shared mount is
host-managed and the consumer must back it up at the host; it is neither backed up here
nor surfaced for review. A personal `UserClassificationCorrection` on the path is the
explicit per-mount opt-in that stands the shared gate down so the normal
`(data_nature, tier)` matrix decides (a PERSISTENT personal correction makes the item
REQUIRED, with the note "shared mount — personally classified; prefer backing up at the
host"). App-declared EXPLICIT metadata does not opt in. A shared item whose
classification is NOT_BACKABLE resolves to EXCLUDE (matrix wins). SKIP does not block
finalization.

User decisions 2026-10-31 (post-deploy revision 3): a per-item manual skip override
(`StorageItem.plan_skip`, a boolean column) is added as a user-level per-path
override. When true, the item is treated as a manual skip — policy `SKIP`,
`included = false`, reason suffixed ` — skipped by you — not backed up; unskip in
the plan to restore`. It wins over the shared auto-skip and the `(data_nature, tier)`
matrix; `NOT_BACKABLE` still wins first; the personal-correction note does not apply
to a manually skipped item. Clearing `plan_skip` restores the matrix (or, for a
shared mount, the shared SKIP) policy. The override is non-blocking and is preserved
across re-discovery (not part of the discovery upsert's update array).

- [x] **GF-17a — Spec docs: shared-storage model.** Add `mount_scope`
      (`local` | `shared_remote`) as a discovery-time StorageItem host fact in
      `classification-model.md` (§2.1 facts area — detected from findmnt fstype:
      nfs/nfs4/cifs/smb*/9p/virtiofs/fuse.sshfs; the exporting host's own ZFS
      dataset stays `local`), and the shared-mount policy handling in
      `backup-model.md` §1: `shared_remote` with a source host resolvable to a
      Stratum server → EXCLUDE with reason "shared from <source>, backed up at
      owner"; unresolvable/external source → ASK (blocks finalization, review
      pending — never silently excluded).
- [x] **GF-17e — Plan-builder source-identity dedupe + REQUIRED blocking.**
      Replace `BackupPlanBuilder`'s cross-application `mount_path` prefix/equality
      nesting (the coveredBy pass, builder lines 76–104) with resolved-source
      identity: group plan items by NFS export source / bind `host_path` subtree /
      docker volume name; one dataset bound into N containers = ONE plan unit (the
      largest view), the other binds become annotations on it, never separate
      rows. Two-pass rewrite — no in-place `included` mutation mid-iteration
      (plan 17 showed order-dependent outcomes). Blocking invariant: a REQUIRED
      item that ends up not-included with no real included same-source ancestor
      must set `blocked_reason` (review-pending), never land silently in the
      Excluded bucket. Regression fixtures from plan 17: Redis `/data` (5KB) must
      NOT cover Immich `/data` (378GB); the photos dataset bound into two
      containers must produce one included unit, counted once; included-flag
      order must not change the plan.
- [x] **GF-17b — Discovery: record `mount_scope` on StorageItem.** Verify the live
      findmnt host-fact shape first (does the array already carry fstype?); if yes,
      derive the fact from it, else add a batched probe mirroring the GF-13
      `stat -c %F` pattern. Migration + model fillable/cast + factory default,
      precedent `add_is_not_backable_to_storage_items_table`.
- [x] **GF-17c — Policy resolution for shared mounts.** Early-step matcher in the
      classification/policy path (precedent: GF-13's NOT_BACKABLE matcher shape):
      `shared_remote` × source-host-in-Stratum → EXCLUDE + reason; external/unknown
      source → ASK. BackupPolicyResolver matrix rows per GF-17a's spec text;
      BackupPlanBuilder reason strings follow the existing convention.
- [x] **GF-17d — Plans-page honesty annotations.** On the plans page: plan items
      that are shared mounts or covered-by-parent nestings render a visible
      annotation (badge/tooltip), and the Excluded card no longer reads as a
      single opaque number — split or annotate "shared (owned elsewhere)" vs
      "nested (covered by parent)" vs rule-excluded so a 1TB Excluded figure is
      self-explaining. Precedent: `resources/views/pages/plans/⚡index.blade.php`
      tier cards + item reason rendering.

Round 4 complete (2026-09-27): GF-17a `str-113`/`297d94b`; GF-17e `str-117`/`3fd5d0d`;
GF-17b `str-114`/`0d4897f`; GF-17c `str-115`/`176c0ad`; GF-17d `str-116`/`92701d6`.
Implementation notes vs the rows above: the GF-17c policy arms live as a planner
early step BEFORE the (data_nature, tier) matrix (a `BackupPolicyResolver` arm is
impossible without breaking frozen rule 4 — its signature can't see
`mount_scope`); the dedupe's unit election is largest-du-view with lowest-item-id
tie-break and passes are ordered shortest-identity-first so the outcome is
order-independent; the REQUIRED-orphan guard is defensive (structurally
unreachable from a correct dedupe) and is contract-tested via
`includedFromPolicy` injection.

Gap-fill round 5 (2026-09-27, from a live Home.l stale-mount discussion — user-approved
inline). Root cause: staleness is a SILENT coverage drop at the plan level — a REQUIRED
item whose mount disappears is skipped by the builder's `is_stale` filter with no
`blocked_reason`, no annotation, and no alert (`AlertEvaluator` also skips stale
items); the only trace is the plan-diff's removed row and a stale badge on the server
page. Confirmed live on Home.l: `/home/google` and `/home/next` (both user-corrected
REQUIRED) removed from their containers; plan 19 still declared the binds to
`docker inspect` so `du` recorded `DU_NO_DATA` ("Path unreadable or no size reported")
while the host paths were already gone. Hard-deleting stale rows is explicitly
rejected: `Classification` + `BackupPlanItem` reference StorageItems (FK provenance —
finalized plans must keep rendering), and a re-appearing mount un-stales in place with
its classification history intact. User decisions 2026-09-27: (a) the REQUIRED/REGENERATABLE→stale
transition must SURFACE as an alert — surfacing before hiding; (b) stale rows collapse
behind an expander on the server page; (c) no user-facing delete/dismiss action for
now (provenance).

- [x] **GF-22a — `stale_since` transition fact.** Migration adding a nullable
      `stale_since` timestamp to `storage_items` (precedent:
      `add_mount_scope_to_storage_items_table` shape). `markAbsentItemsStale`
      sets `stale_since = now()` ONLY on rows transitioning `is_stale`
      false→true (select the transitioning ids first, then update both
      columns); the un-stale upsert in `upsertMount` clears it back to null.
      `StorageItem` fillable + datetime cast. This durable transition record
      is what the alert (GF-22b) and the UI (GF-22c) consume.
- [x] **GF-22b — REQUIRED-mount-gone alert.** `AlertType::REQUIRED_MOUNT_GONE` +
      an `evaluateRequiredMountGone($server)` arm on `AlertEvaluator`, wired
      into `evaluate()` (which already runs from `CollectStorageMeasurementsJob`):
      alert when an item has `stale_since` set AND its latest classification is
      PERSISTENT or REGENERATABLE — the natures that default to backed up
      (REQUIRED/REVIEW); DERIVED / NOT_BACKABLE / UNRESOLVED never alert. Dedup
      via the existing `isDeduped` with a new
      `config/alerts.php → required_mount_gone.dedup_hours = 24` key (a daily
      nag while the coverage gap persists is deliberate — the gap is real until
      the user acts). The message names the mount, the server, and `stale_since`.
- [x] **GF-22c — Server-page collapsed stale section.** On
      `resources/views/pages/servers/⚡show.blade.php` the storage list collapses
      stale items behind a `N stale mounts` expander (each row inside keeps the
      existing stale badge and gains the `stale_since` date); non-stale rows
      render exactly as today. This is the tasteful hiding that GF-22b makes
      safe — a REQUIRED→stale item is what the alert points at.

Gap-fill round 6 (2026-09-28, from a live 15:00 scheduled no-run — grill session,
design pre-approved inline). Root cause: `BackupPlan` carries no destination;
scheduled runs resolve `servers.preferred_backup_destination_id` at run time, and
`CreateBackupJob::processPlan()` silently returns (log line only) when it is absent
or unresolvable — a finalized, schedule-enabled plan with no destination ticks by
at 15:00 with no user-visible trace. Finalization gates only on ASK items
(`PlanFinalization`, backup-model.md §1) and never considers destinations. User
decisions 2026-09-28: destination stays server-level (no FK on `BackupPlan`); the
gate lives on **schedule-enable**, not finalize (a manually-run plan legitimately
needs no preferred destination, and finalize stays ASK-only — frozen doc
untouched); missed runs surface as mail notification + plan blocked banner, never
a synthetic `Backup` row; `schedule_enabled` is never auto-disabled (silent state
mutation is the same disease as silent skipping); blocked state is computed on the
fly, never persisted; notification once per plan per calendar day; server
create/edit get an empty-state "Add new destination" modal with auto-select.

- [x] **GF-23a — Resolvable-destination predicate + skip notification in the
      scheduler.** Collapse `CreateBackupJob::processPlan()`'s three silent skip
      branches (no `preferred_backup_destination_id`; destination row missing;
      destination owned by a different user) into one predicate on `Server` —
      e.g. `resolvablePreferredDestination(User $user): ?BackupDestination` —
      that all three checks fold into. On skipping a due plan, send a mail
      notification (shape precedent: `BackupCompletedWithSkipsNotification`)
      naming the plan, the server, and the fix ("set a preferred backup
      destination on the server page"). Cadence: once per plan per calendar day
      via a cache key (`schedule-skip-notified:{plan_id}:{Y-m-d}`, TTL to the
      plan's end of day) — no schema change; redis eviction inside the day is
      the accepted duplicate-mail risk. Never auto-disable `schedule_enabled`,
      never write a synthetic `Backup` row.
- [x] **GF-23b — Plans-page schedule gate, blocked banner, finalize warning.**
      All in `resources/views/pages/plans/⚡index.blade.php` (the plans page hosts
      the schedule toggle, the finalization UI, and the run-now modal):
      (1) `updatePlanSchedule` refuses enabling the schedule when the plan's
      server has no resolvable preferred destination — error toast naming the
      fix; **delegate to GF-23a's `Server::resolvablePreferredDestination()`**,
      never re-implement the predicate. (2) A computed blocked banner on
      schedule-enabled plans whose server has no resolvable destination
      (`finalized_at && schedule_enabled && no resolvable destination`):
      "schedule armed but runs will skip — no preferred destination" + link to
      the server edit page. (3) The finalization modal gains an amber warning
      banner when the server has no resolvable destination, linking to server
      edit — finalization itself stays ASK-only. Banner state computed on the
      fly, never persisted; a destination deleted later re-derives the banner
      with no stored flag. Depends on GF-23a.
- [x] **GF-23c — Server create/edit: empty-state "Add new destination" modal.**
      On `resources/views/pages/servers/⚡create.blade.php` +
      `⚡edit.blade.php`, when the user has no backup destinations at all, render
      an "Add new destination" button (in place of / beside the empty preferred-
      destination select) opening a `flux:modal` that **reuses the existing
      `pages.backups.partials.destination-form` partial** (modal precedent:
      `⚡destinations.blade.php:466` create modal) with a `store` action on the
      server component; on success the new destination is auto-selected as
      `preferred_backup_destination_id` — never make the user re-pick what they
      just created. When destinations exist, today's select renders unchanged.

Gap-fill round 7 (2026-09-28, from a live UI button-consistency question — grill
session, design pre-approved inline). Trigger: the user read the classification
page's `xs outline` Re-classify against the server page's default-size `primary`
Re-scan as inconsistency. Sweep of ~30 `flux:button` usages across all pages found
the codebase contextually consistent but **governed by no written rule**: variant
and size are accidents of context, not decisions. `docs/ui-foundations.md` has an
icon rule but no variant/size hierarchy; `.ai/rules/pages.md` mirrors the icon
rule only. Contradiction audit clean: `views.md` (variant enumeration),
`classifications.md` (row Edit = outline), and `pages.md`'s icon section are
factual/instantce-level, none normative on hierarchy. User decisions 2026-09-28:
Re-classify stays `xs outline` (contextual difference is correct — row-level vs
page-level); write the hierarchy rule; row-level `xs primary` is allowed only as
a documented deliberate exception (today: `classifications/⚡index: Resolve N
unresolved…` — never a second primary in one row/region); rule is normative in
`docs/ui-foundations.md` with a pointer bullet in `.ai/rules/pages.md`
(dual-home pattern, same as the icons rule); normalize the shipped `size="sm"`
deviants on `servers/⚡show.blade.php` in the same round.
Superseded by task-585 (2026-11-04): the row-level xs primary exception is retired.

- [x] **GF-24a — Button variant & size hierarchy rule.** New "Buttons: variant &
      size hierarchy" section in `docs/ui-foundations.md` (after the icons
      section), text verbatim from the task spec; one pointer bullet in
      `.ai/rules/pages.md`. Full text + contradiction-check instruction in the
      task annotations.
- [x] **GF-24b — Normalize shipped `size="sm"` deviants on
      `servers/⚡show.blade.php`.** The advisory confirm-run trigger
      (`:1055`, `size="sm" variant="primary"` — every other modal confirm in
      the codebase renders default size) and the page-level Retry scan button
      (`size="sm" variant="danger"`) lose `size="sm"` → default. Row-level
      `xs` buttons elsewhere are untouched. One file, markup-only.

Gap-fill round 8 (2026-09-28, from a live "run backup did nothing + destinations
page 500" — grill session, design pre-approved inline). Root-cause chain confirmed
in storage/logs/laravel.log: a dummy destination (empty `repository_password` —
create validation makes everything but name/driver nullable) failed at restic init
(ResticWrapper.php:88 "an empty password is not allowed"), the `backups` row flipped
to FAILED with the error in `manifest['error']`, and (1) the failure was
user-invisible — the success toast at dispatch is the last UI signal (no poll, no
status badge, no `failed()` handler, no user notification; the modal submit
button's `:loading` is bound to `showRunBackupModal` instead of the run action) —
and (2) the first FAILED history row crashed the destinations/history page:
`⚡destinations.blade.php:576` calls `$backup->status->label()` but `BackupStatus`
has no `label()` method (ViewException: Call to undefined method). Adjacent
findings folded in by user decision: the un-parenthesized `orWhere` chain in
`backupHistory()` search (scope leak, same file); the queue trap (all six jobs
hardcode `onConnection('redis-long')` while `.env.example:38` defaults
`QUEUE_CONNECTION=database` — with redis up but Horizon down, dispatch succeeds and
the job sits in redis forever, indistinguishable from a broken button). User
decisions 2026-09-28: failure contract = FAILED row always visible + email on
failure + `failed()` hook; the `backups` row is created QUEUED at dispatch time
(the `QUEUED` enum case is currently dead code) so the history tab shows the run
before the worker picks it up; per-driver required-fields validation at
destination create/edit (no network call — a full connectivity probe is a feature,
GF-26, not validation); queue = commit to Horizon: `.env.example` default flips to
redis and a pre-dispatch health check converts the silent "Horizon down" case into
a loud toast. Timezone `il` crash from the same log: already fixed by 878d3bc
earlier today — verified, no duplicate work.

- [x] **GF-25a — `BackupStatus::label()`/`badgeColor()` + history-render regression
      test.** Add `label()` and `badgeColor()` to `app/Enums/BackupStatus.php`
      (shape precedent: `App\Enums\BackupDriver` — exhaustive over the four cases;
      colors matching the view's local `getStatusBadgeColor` match, which may then
      delegate to the enum method). Switch `⚡destinations.blade.php:576` to
      `->label()`. Fix the `backupHistory()` search scoping: wrap the
      `orWhere` chain in `->where(fn ($q) => $q->…)` so server/destination/
      snapshot terms can't leak across `whereHas` scopes. Regression guard:
      a Pest feature test seeding a FAILED `Backup` row and rendering
      `/backups/destinations` with the history tab active (200 + failed badge
      visible) — this test is the actual lesson: the tab was unreachable with
      data and shipped green.
- [x] **GF-25b — `BackupFailedNotification` on both run paths.** New
      `app/Notifications/BackupFailedNotification.php` (shape precedent:
      `BackupCompletedWithSkipsNotification`, `['mail']` to the user's account
      email) naming plan, server, destination, and the error tail from
      `manifest['error']`. Wire it from `RunBackupPlanJob`'s catch (which already
      writes the manifest tail) and verify live where the *scheduled* path fails
      (`CreateBackupJob`) so scheduled failures notify too. No `Queue::failing`
      global hook — the per-job catch is the single wiring point (user decision).
- [x] **GF-25c — Create the `backups` row QUEUED at dispatch time.** In
      `runBackupNow` (`⚡index.blade.php` ~258): create the `Backup` row with
      `status = QUEUED`, `started_at = null` before
      `RunBackupPlanJob::dispatch()`; `BackupRunner` adopts the QUEUED row
      (flips to RUNNING) instead of `Backup::create` at BackupRunner.php:81-91;
      the duplicate-run guard counts QUEUED+RUNNING; toast becomes "Backup
      queued". Kills the "toast said started but no row exists" window (with
      redis up and Horizon down the history tab would now show a stuck QUEUED
      row instead of nothing).
- [x] **GF-25d — Plans-page last-run FAILED callout.** Extend the latest-backup
      callout block (`⚡index.blade.php:119-138` computed, `:817-851` markup):
      when the latest backup for the plan is FAILED, render a danger callout with
      the `manifest['error']` tail and a link to the history tab — same pattern
      as the existing `skipped-db-dumps` callout, the only thing a user who
      ignores email will ever see. Depends on GF-25c (same file, run-area edits).
- [x] **GF-25e — Destination per-driver required-fields validation.** In
      `StoreBackupDestinationRequest` + the `⚡destinations.blade.php` create/edit
      validation arrays: required for every driver = `access_key`, `secret_key`,
      `repository_password` (the exact failure hit live); `endpoint`/`bucket`
      required for the S3-compatible drivers as actually consumed by
      `ResticRepository::build()` — the implementer reads build() live and states
      the per-driver matrix in the report, never invents one. Edit path symmetric.
- [x] **GF-25f — Commit to Horizon: redis default + pre-dispatch queue health
      check.** `.env.example:38` flips to `QUEUE_CONNECTION=redis` (comment
      updated to match). Before `RunBackupPlanJob::dispatch()`, `runBackupNow`
      probes the `redis-long` connection and refuses with an error toast
      ("backup queue is not running — start Horizon") instead of a lying success
      toast. New seam `app/Support/BackupQueueHealth::online(): bool` (minimal
      ping probe; implementer picks the cheapest reliable check and states it).
      Depends on GF-25c (same method).

**GF-26 — Destination "Test connection" probe** (decomposed same session, user
decision 2026-09-28). An on-demand "Test connection" action in the destination
create/edit modal. Grilled and decided 2026-09-28: the probe is **server-side**
`restic cat config` in a throwaway docker container run ON a Stratum server via
the `ServerExecutor` boundary (AGENTS rule 1) — a Laravel-side S3/B2 ping needs a
new SDK dep, hand-rolled SigV4, and validates the wrong network path (backups run
from the server, not from Laravel); precedent shape is `HostConnectionTester`
(transient unsaved model from form data, sync in the Livewire action) and the
`ResticWrapper` throwaway-container pattern. Decisions: server picked from a
dropdown of the user's CONNECTED servers inside the destination form (disable +
"add a server first" hint when none); three-way result surfaced verbatim —
"Connected — repository initialized" / "Connected — repository will be
initialized on first backup" (config-not-found is success for a new destination)
/ "Failed: <stderr tail>"; edit-mode secrets merge (typed values override, blanks
fall back to the saved destination's decrypted values — what the run would use);
sync in the action, bounded by the execute timeout (~60s), no queue; results are
ephemeral form feedback — nothing persisted on the destination row.

- [x] **GF-26a — `DestinationConnectionTester` service.** Transient
      `BackupDestination` + `Server` in → three-way result value out;
      repository URL + env **delegate to `ResticRepository::build()`** (never
      re-implement the per-driver mapping); two-phase probe via
      `ServerExecutor::execute(..., timeoutSeconds)`: (1) DOCKER preflight
      `docker version --format '{{.Server.Version}}'` capped at 10s; (2) RESTIC
      `docker run --rm ... restic cat config` capped at 50s; total worst case
      60s. A preflight timeout is reported as phase SSH (measured elapsed),
      a preflight non-zero exit as phase DOCKER (stderr tail), a restic
      timeout as phase RESTIC (measured elapsed; message names endpoint
      scheme, DNS from the target host, and bucket access). Container naming +
      `docker rm -f` cleanup mirror `ResticWrapper`; `disconnect()` in `finally`.
      Every FAILED result calls `Log::warning('backup_destination.probe_failed', ...)`
      with driver, endpoint, bucket, region, phase, elapsed_ms, and a redacted
      error (no access_key/secret_key/repository_password, no raw command);
      `discardProbeContainer()` failures are logged at debug.
- [x] **GF-26b — Destinations-form wiring.** In `⚡destinations.blade.php`
      create/edit modal: CONNECTED-servers dropdown + Test button (`wire:loading`)
      + inline three-way result; transient model from typed form data, edit-mode
      secret merge per GF-26's decision; delegate to GF-26a's tester. Depends on
      GF-26a.

GF-26 complete (2026-09-29): GF-26a `str-132`/`0d5a83c`; GF-26b `str-133`/`772d7a8`
(the 2026-09-29 tick commit e2ea8e6 named both rows but only ticked GF-26a —
reconciliation gap closed here).

Gap-fill round 9 (2026-09-29, from GF-25c's worker report flag #3 — grill pending).
GF-25b shipped green but its wiring is **dead in the real path**: `BackupRunner::run()`'s
own catch already flips the row to FAILED and rethrows (D6 exception safety,
BackupRunner.php:174-187), so by the time `RunBackupPlanJob`'s catch looks for a row
`where(status, RUNNING)` there is none — `BackupFailedNotification` can never fire on
an actual backup failure. GF-25b's test passed only because it mocked `BackupRunner`
(mock-land: the row was still RUNNING when the catch ran).

- [x] **GF-25g — Make `BackupFailedNotification` fire on real failures.** In
      `RunBackupPlanJob`'s catch: when the run was handed a row (`backupId` set),
      send `BackupFailedNotification` on that row REGARDLESS of whether
      `BackupRunner` already flipped it to FAILED (the job re-reads it fresh and
      keeps the runner-written `manifest['error']` tail — no second flip, no second
      tail write). The scheduled path needs the same reachability: either the
      lookup drops the `status = RUNNING` filter (match on the just-failed row by
      `(server, destination, FAILED + this error tail)`) or GF-25c's
      create-QUEUED-then-dispatch shape is extended to `CreateBackupJob` so the job
      always owns its row's identity. Notification must still send exactly once
      per failed run. Test discipline: the feature test must drive the REAL
      `BackupRunner` failing over the canned executor (no runner mock — the mock is
      exactly how GF-25b shipped dead), asserting the notification fires; red-state
      demo = remove the new notify, watch it fail.

Gap-fill round 10 (2026-09-30, from the planner handoff notes — grill session, five
product decisions pre-approved by the user; the two pipeline-doctrine items in the
handoff — supervisor stall budget vs deck wall, preflight fp-backstop round-1 pin —
belong to the foreman planner, not this repo). Facts verified live before deciding:
BackupFailedNotification is unthrottled while CreateBackupJob re-dispatches a
fast-failing plan every minute (FAILED deliberately doesn't block — self-healing);
the NULL-ordering `latest()`-on-nullable-timestamp pattern exists in
`plans/⚡index.blade.php:116` (QUEUED row has NULL `started_at`; Postgres NULLS
FIRST on DESC renders a never-started run as "latest"), and latently in
`RecoveryScoreCalculator` (7× `latest('completed_at')`) and `RestoreTestRunner:78`
(`verification_runs.completed_at` is nullable — an in-flight verification run
coexisting with completed ones is normal operation, so the Recovery Score can be
computed against a run that hasn't finished on Postgres; SQLite tests order NULLs
the other way and masked it); the account-delete modal exists
(`settings/profile` → `⚡delete-user-modal`) and does a direct `->delete()` where
`restores.backup_id` restrictOnDelete makes any user with restore history 500
instead of getting a friendly error; every execution-reached FAILED restore test
is same-host; enum CHECK constraints (`chk_*`, generated from PHP enum cases in
`harden_domain_schema`) make every new enum case on a constrained column a
drop/re-add migration. User decisions 2026-09-30: keep the every-minute FAILED
retry (it is the self-healing daily-backup semantics — dedupe the mail, not the
retry); fix the NULL-ordering everywhere including the verification services
(framed as a bug fix against "latest *completed* run" semantics — ordering-only,
no frozen-doc change); keep the restore-history restrict and refuse deletion with
a friendly error, recording the policy as the first ADR (doc addition authorized);
`refreshEnumChecks()` helper so future enum-case migrations are one-liners —
migration history stays append-only from today (no edit-in-place doctrine).

- [x] **GF-27 — `BackupFailedNotification` once-per-plan-per-day dedupe.** Keep the
      every-minute FAILED re-dispatch exactly as is. Gate the sends in
      `RunBackupPlanJob` (three `Notification::send` sites: ~76–79, 92–95, 108–110 —
      fold into one private `notifyFailureOnce` helper, reuse-is-an-instruction):
      `Cache::add("backup-fail-notified:{plan_id}:{Y-m-d}", true, ttl = end of plan's
      calendar day)` first-writer-wins, mirroring the GF-23a `schedule-skip-notified`
      idiom (CreateBackupJob). Result: max 1 failure mail per plan per calendar day;
      this REPLACES GF-25g's "exactly once per failed run" cadence (user decision).
      Test discipline (GF-25g's lesson — real path, no runner mock): drive the real
      `BackupRunner` failing over the canned executor twice the same day, assert
      exactly one mail; red-state demo = remove the cache gate, watch two mails.
- [x] **GF-28a — Plans-page latest-backup NULL-ordering fix.** In
      `resources/views/pages/plans/⚡index.blade.php` `latestBackup` (~:116) replace
      `->latest('started_at')` with the spelled-out idiom already established in
      `backups/⚡destinations.blade.php:176-178` —
      `->orderByRaw('started_at desc nulls last, id desc')` + the explanatory
      comment — so a QUEUED run (NULL `started_at`) can never render as "latest
      backup" on Postgres. Regression guard must be falsifiable on SQLite (str-121
      doctrine — an ordering test passes both ways on sqlite): assert the generated
      SQL (`toSql`/query log) contains `nulls last` for this query, plus a
      QUEUED-sibling feature test pinning the intent (a QUEUED row +
      a COMPLETED row → the completed one is `latestBackup`). Engine-dependence of
      the fixture (sqlite orders NULLs last on DESC) is documented in
      `PlanLastRunCalloutTest` — do not "fix" it here.
- [x] **GF-28b — Verification-side nullable-timestamp ordering sweep.** Same idiom
      as GF-28a, applied to `app/Services/Verification/RecoveryScoreCalculator.php`
      (7× `latest('completed_at')`, lines ~29–331) and
      `app/Services/Verification/RestoreTestRunner.php:78` — an in-flight
      verification run (RUNNING, NULL `completed_at`) must never be picked as
      "latest" on Postgres; the score is computed from the latest **completed**
      run. Ordering-only bug fix — no semantics change beyond what Postgres
      already exposes. Same falsifiable-on-SQLite guard as GF-28a (raw-SQL
      `nulls last` assertion) + a feature test seeding a RUNNING verification run
      alongside a completed one and asserting the completed run's result feeds the
      score. Judgment: touches the Recovery Score (core verification IP) — the
      implementer states in the report that no branch on the score value changed,
      only row selection.
- [x] **GF-29 — Account deletion: friendly restrict error + deletion-policy ADR.**
      In `resources/views/pages/settings/⚡delete-user-form.blade.php` /
      `⚡delete-user-modal.blade.php` (`deleteUser`, ~:15–21): wrap the
      `->delete()` in a DB transaction; on the FK violation
      (`restores.backup_id` is `restrictOnDelete`) catch the query exception,
      roll back, and show a friendly validation error ("Cannot delete account:
      restore history exists — backups you have verified are kept for audit")
      instead of a 500; the user row and all data survive untouched. Add the
      first ADR `docs/adr/0001-account-deletion-policy.md` (authorized by the
      user 2026-09-30 — this is the granted frozen-docs exception): deletion
      cascades owned resources (servers → backups/plans/keys via the existing
      FK chain), restore records are restrict (audit integrity — verification
      history is never destroyed by an account delete), export/anonymization
      deferred. Feature test: user with server → backup → restore history;
      `deleteUser` action renders the friendly error, user still exists; plus a
      control test (no restore history → deletion succeeds and cascades).
      Red-state demo: remove the try/catch, watch the 500.
- [x] **GF-30 — Cross-host FAILED restore test.** In
      `tests/Feature/RestoreRunnerTest.php` using the existing
      `makeCrossHostRestoreRunner` helper (~:298): drive a mid-restore restic
      failure (container exits non-zero or times out) with `target_server_id`
      set, and assert (1) the `restores` row flips FAILED with the error tail,
      and (2) the partial-target-tree teardown (`rm -rf`) executes on the
      **target** host and never on the source (executor command-log assertions,
      same shape as the cross-host COMPLETED test ~:604). Precedents: same-host
      partial-tree teardown after FAILED (~:456) + the pre-flight-guard
      cross-host FAILED test (~:709, which runs zero commands — this task is the
      execution-reached version). Tests-only, no production code.
- [x] **GF-31 — `refreshEnumChecks()` helper for enum-case migrations.** Extract
      `harden_domain_schema`'s `checkExpression()` constraint generation
      (~:215–223, `chk_<table>_<col>` naming ~:205; pgsql DROP/ADD CONSTRAINT
      ~:176–184; SQLite rebuild ~:292–309) into a reusable seam —
      `Schema::refreshEnumChecks(string $table, string $column, string
      $enumClass)` as a Schema facade macro or an `app/Support/EnumSchema`
      method; implementer picks the shape and states it in the report. Do NOT
      edit the shipped harden migration (append-only from today, user decision);
      prove equivalence instead: the new helper's constraint SQL must be
      byte-identical to `checkExpression()`'s output for all 9 constrained
      columns, guarded by the `SchemaHygieneTest` accept/reject round-trip
      (~:48, ~:95). Add exactly one bullet to `.ai/rules/laravel.md`: new enum
      case on a constrained column → migration calling `refreshEnumChecks()`
      (pgsql + sqlite paths are the helper's problem now). No generator command.
- [x] **GF-32 — bugfix round (user-reported 2026-10-01): stranded queued-row reaper at the dispatch guard + run-history details expansion.** Two user-visible bugs. (a) A QUEUED row stranded before the GF-25c/D6 reaper existed blocks "Run now" forever: the `runBackupNow` pre-guard (`⚡index.blade.php` ~:280) refuses on any QUEUED/RUNNING row, while the orphan reaper only executes inside `BackupRunner::run()` (ADR-0001) — which the refusal prevents from ever being reached. Fix: extract the reaper into a shared service and run it at the dispatch-site guard too, with a toast when it reaps. (b) The run-history details row never expands: `wire:show="$expandedBackupId === {{ $backup->id }}"` (`⚡destinations.blade.php` ~:818) is evaluated client-side, where `$expandedBackupId` is an undefined JS variable — it must be `$wire.expandedBackupId`. Also an explicit Details button and an empty state for rows with nothing recorded. Decomposed into gf32a/gf32b/gf32c.
GF-32 complete (2026-10-01): GF-32a `str-156`/`55ebe58`; GF-32b `str-157`/`b0e8cc6`;
GF-32c `str-158`/`37f4d0a`.

Gap-fill round 11 (2026-10-01, from the str-151 deck flake + its retro — grill session,
user decisions pre-approved inline). The str-151 r5 signature traced to a load-sensitive
flake in `BackupRunnerTest`'s stale-QUEUED reap test: the test pinned
`backup.max_run_seconds=1`, which `StaleInFlightBackupReaper` also reads as the reap
threshold (the docblock called the coupling deliberate), so under deck load the live
run's poll crossed the 1s budget, ResticWrapper's timeout path fired `docker kill`, and
the canned executor — which has no kill handler — threw "Unexpected command". Isolation
re-runs were fast and green, i.e. a once-only deck hit. Retro folded the two themes
(driver-dependent ordering, live-FK-vs-SQLite) into one convention row.

- [x] **GF-33 — De-flake the reap tests.** Both reap tests (stale QUEUED ~:1676 and
      orphaned RUNNING ~:1565) re-pinned with headroom: `max_run_seconds=10`, stale row
      aged 15s — reap still deterministic, the live poll can never cross the budget
      under load. Expectations pinned on the executor's recorded `$executed` array
      (happy-path commands present AND zero `docker kill` entries) so executor noise
      can never trip the test again; the strict "Unexpected command" throw stays as a
      tripwire, never the de-facto assertion. Red-state evidence in report.md
      (deliberate mutation forcing the timeout path → kill lands in `$executed` →
      assertion fails). `str-159`/`98916bb`. Superseded re: knob semantics by GF-34a.
- [x] **GF-34a — Split reap-threshold from poll budget.** New config key
      `backup.reap_threshold_seconds` in `config/backup.php`, read ONLY by
      `StaleInFlightBackupReaper` with a DYNAMIC default of `max_run_seconds`
      (tracking semantics — raising the budget alone never reaps a live slow run);
      ResticWrapper/DatabaseDumpEngine poll loops stay on `max_run_seconds` (poll
      ceilings, different concern). Reaper docblock updated + every docs/ / .ai/rules/
      single-knob claim site swept same-commit. GF-33's `$executed` pins kept intact;
      behavior with the key unset is byte-identical to before; new red-state test
      proves independent pinning (budget high, threshold low, row aged between →
      reaped). `str-160`/`888d083`.
- [x] **GF-34b — Database-abstract test convention.** New section in
      `.ai/rules/general.md` (docs(rules):, zero app/test code) covering both retro
      themes: (i) FK assertions use the pre-check + raw-SQL pattern — never a live
      FK-violation expectation on SQLite (FKs on does not make RESTRICT provable
      there); (ii) driver-dependent ordering (NULLS FIRST/LAST on DESC over nullable
      timestamps): when the behavior is unobservable on SQLite, assert the generated
      SQL text. Precedents named in the convention text:
      `PlanLatestBackupOrderingTest` (GF-28a) and
      `RecoveryScoreNullsLastOrderingTest` (GF-28b). Postgres CI job deferred —
      public-forge Actions availability to be looked up later. `str-161`/`616e1b3`.

Gap-fill round 12 (2026-10-01, from a live broken destination-edit flow — grill
session, all six decisions settled inline, user pre-approved). Root cause: the
keepSecrets checkbox in `partials/destination-form.blade.php:68` used a plain
`wire:model` — deferred in Livewire 3, so toggling never synced/re-rendered and the
`@if (! $editingDestination || ! $keepSecrets)` credential block never appeared;
`edit()` pre-set `keepSecrets=true` so the fields were hidden on modal open — the
edit form could never rotate a credential. Full redesign, NOT the `.live` patch:
delete the checkbox; per-field blank=keep semantics; auto connection test on
credential change.

- [x] **GF-35 — Destination edit: drop keepSecrets, per-field blank=keep, auto
      connection test.** Three credential fields (Access Key / Secret Key /
      Repository Password) always render; on edit each is nullable with placeholder
      "Leave blank to keep current" — blank keeps that ONE stored credential, filled
      rotates it (no all-or-nothing gate); on create they stay required.
      `formRules(requireCredentials:)` replaced by the per-field matrix
      (create => required, edit => nullable); `update()` writes only the non-blank
      credential keys. A save that changed ≥1 credential auto-runs the existing
      `testConnection`/`resetConnectionTest` wiring (delegate to
      `DestinationConnectionTester`, never re-implement), gated on connected servers,
      never blocking the save; the modal stays open to show the inline result.
      SECURITY INVARIANT held (CredentialLeakRegressionTest): write-only credentials,
      no secret echoed back or pre-filled. Tests: byte-identical blank-keep,
      single-field rotation, falsifiable auto-run assertion. `str-162`/`fc57c4d`.
      Implementation note: round 6 crashed at the finish line (provider 422) and its
      rollback reverted the redesign; master recovered from `rounds/5/diff.patch` and
      fixed two regressions the round-5 review missed — `update()` had silently
      dropped repository persistence while the form input stayed editable, and
      `edit()` no longer blanked `repositoryPassword` (stale secret pre-fill).

Deferred / parked (2026-09-12, recorded here so they don't resurface as drift):

- **Deferred: PostgreSQL production switch.** Dev stays sqlite (Phase 0.1 decision,
  `config/database.php:20-21` TODO is load-bearing). roadmap topology assumes
  postgres; a real conversion is parked — revisit before Phase 13 Beta prep.
  Retired 2026-10-09 by 15a: dev, tests and the config default are postgres now
  and the sqlite connection entry is gone (ADR-0003); the old TODO above it no
  longer carries a deferral.
- **Deferred: time-to-first-backup metric** (roadmap beta metrics). Instrument
  first-BACKCOMPLETED timestamp when the beta metrics dashboard is built.
- **Parked: charts vehicle decision** (ui-foundations: Flux Pro vs standalone lib
  vs custom). Must be resolved before the Phase-8 Recovery Score trend and Phase-13
  dashboard. No code until then.
- **C6** — the CACHE/lowercase-unknown split is fully implemented, no leftovers in code or docs. Resolved 2026-10-08.
- **C7** — worked examples (94/100 and 41/100) match RecoveryScoreCalculator exactly (staleness cap min(total,50); unknown-data penalty min(15, floor(percent/5))). Resolved 2026-10-08.
- **Parked: spec-doc reconciliations (C1–C7).** Known contradictions between spec
  prose and shipped behavior (UNKNOWN 0-vs-42% confidence example, §0.1 "always
  REVIEW"/§1 REGENERATABLE blanket wording vs the ASK-blocking matrix, "global
  schedules in v1" vs per-plan, `ClassificationResolution` model named but FK
  rerouted to `classifications.id`, the three phase-numbering schemes, lowercase
  `unknown` / "CACHE" leftovers, loose §5 worked-example arithmetic). Frozen-model
  files — reconcile deliberately, one doc per session, after the implementation
  gaps above.

