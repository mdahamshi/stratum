## 3 — Backup planner
Read `docs/ui-foundations.md` first if this is a fresh session — the plan review
screen's Policy badges (REQUIRED/EXCLUDE/REVIEW/ASK) must match the established
color mapping, and the manifest is exactly the kind of list screen the layout
conventions section covers.
- [x] `BackupPolicyResolver` — verify existing skeleton match logic against
      `backup-model.md` §1 table exactly; write missing tests — **verified 2026-09-08**
      (`app/Services/BackupPolicyResolver.php`, `tests/Unit/BackupPolicyResolverTest.php`
      — full 16-arm matrix covered: PERSISTENT×4=REQUIRED, DERIVED×EXPLICIT/CONFIDENT=EXCLUDE,
      DERIVED×LIKELY/UNKNOWN=ASK, REGENERATABLE×EXPLICIT/CONFIDENT=REVIEW,
      REGENERATABLE×LIKELY/UNKNOWN=ASK, UNRESOLVED×CONFIDENT/LIKELY/UNKNOWN=ASK,
      UNRESOLVED×EXPLICIT throws)
- [x] `BackupPlanItem` provenance (`reason` string generation per match) — **done 2026-09-08**
      (`App\Services\BackupPlanBuilder::build(Server): BackupPlan`, provenance reason
      template `<display-name> <mount_path> — <DATA_NATURE> / <TIER> — <classification.reason>`,
      included mapping REQUIRED/REVIEW→true EXCLUDE/ASK→false, previous_plan_id
      chaining, per-policy buckets total/required/excluded/review/unknown, DB::transaction,
      tests listed in `tests/Feature/BackupPlanBuilderTest.php`; finalization gating and
      diffing are the next rounds)
- [x] Plan finalization gating — UNKNOWN blocks, REGENERATABLE doesn't — **done 2026-09-08**
      (`app/Services/PlanFinalization.php` — `blockingItems()`, `finalize()`;
       `app/Exceptions/PlanBlockedException.php` — carries blocking `Collection` + count;
       only ASK (policy = ASK) items block; REQUIRED/REVIEW/EXCLUDE never block;
       `blocked_reason` format: `"Blocked by N path(s): <mount>A, <mount>B"` capped at 5;
       `tests/Feature/PlanFinalizationTest.php` — 12 cases covering success, REGENERATABLE
       non-blocking, single/multi ASK blocking, exact blocked_reason string, exception
       payload, double-finalize guard, deterministic ordering)
- [x] Plan diffing — join on `previous_plan_id` chain, UNKNOWN-pile-over-time query
      — **done 2026-09-09** (`app/Services/PlanDiffService.php::diff()` returns
      `PlanItemChange` collection joined on `storage_item_id`; `unknownPileOverTime()`
      walks the `previous_plan_id` chain with batched query, 100-plan cap + cycle
      guard, ASK-only counts/sizes, newest→oldest; `tests/Feature/PlanDiffServiceTest.php`
      — 12 cases covering all diff types, ordering, chain walk, cycle guard; no new
      tables — schema already present per `backup-model.md` §1.2)
- [x] Backup plan review screen — per `backup-model.md` §1's manifest shape:
      Required / Excluded / Review / Unknown totals, with per-item `reason`
      strings visible (this is the direct value of `BackupPlanItem.reason`
      existing — surface it, don't just compute it and hide it).
      **Completed 2026-09-09** — `resources/views/pages/plans/⚡index.blade.php`,
      `Route::livewire('plans', 'pages::plans.index')->name('plans.index')`,
      sidebar link updated (`icon="archive-box"`, `route('plans.index')`),
      `Policy` enum `label()`/`badgeColor()` added (REQUIRED→blue/Excluded→slate/Review→amber/Ask→red),
      latest-plan-per-server eager load (`->with(['plans' => fn ($q) => $q->latest()->limit(1), ...])`),
      totals via `ByteSize::toNullableHuman()`, review-pending vs finalized chip (READ-ONLY),
      `tests/Feature/BackupPlanReviewScreenTest.php` — 8 feature tests mirroring
      `ClassificationResultsPageTest`/`BackupPlanBuilderTest` fixtures.
      **Follow-up 2026-09-09 (str-011):** Servers render as click-to-expand accordions; header `server-toggle-{id}`, body `server-section-{id}`. Accordion tests
      added to `PlanDiffViewTest.php`.
      **Follow-up 2026-09-10:** accordion sections toggle independently — all start closed,
      each header opens/closes only its own section (multiple open at once).
- [x] Plan finalization action — respect the UNKNOWN-blocks-finalization rule
      from `backup-model.md` §1; the UI must clearly show WHY a plan can't be
      finalized yet (which specific UNKNOWN items are blocking) rather than a
      generic disabled button. **Completed 2026-09-09** — Volt `finalize` action
      with confirm modal on `pages::plans.index`; `BackupPlanPolicy::update`
      authorization; blocking callout from `PlanFinalization::blockingItems()`
      capped at 5 paths; REVIEW items never block; `unset($this->servers)` state
      refresh; `PlanBlockedException`/`LogicException` caught for toasts;
      `tests/Feature/PlanFinalizationScreenTest.php` — 6 feature tests (finalize
      success, blocked reason, REVIEW non-blocking, cross-user 403,
      double-finalize guard, modal render).
- [x] REVIEW item surfacing — `REGENERATABLE` items flagged for review (per
      §1.1's rebuild-cost framing) need their own visual treatment distinct from
      blocking UNKNOWN items, since REVIEW doesn't block finalization.
      **Completed 2026-09-09** — Amber `flux:callout variant="warning"` sibling to the
      red blocking callout, live from `$plan->items->where('policy', Policy::REVIEW)`,
      capped at 5 mount paths with `+N more`; REVIEW table rows get an amber
      `flux:icon.arrow-path` mini marker next to the Policy badge with
      `data-test="review-row-{item-id}"`; REVIEW never blocks finalization —
      callout renders on finalized plans too (informational); test file
      `tests/Feature/PlanReviewSurfacingTest.php` (6 tests).
- [x] Plan diff view — per `backup-model.md` §1.2, using the `previous_plan_id`
      chain: show what changed since the last plan run (items newly included/
      excluded, policy changes). This is explicitly called out as feeding the
      beta metric "UNKNOWN rate trending down over time" (`roadmap.md`) — the UI
      should make that trend visible, not just the raw diff.
      **Completed 2026-09-09** — Added `#[Computed] planDiff()` and `unknownTrend()`
      to `pages::plans.index` Livewire component; renders "What changed since the
      last run" block per server with `previousPlan`: lists added/removed/changed
      rows with app name, mount path, old→new policy badges, size via
      `ByteSize::toNullableHuman()`; "No changes since the last run" notice when
      diff empty; UNKNOWN-pile trend "UNKNOWN paths over recent runs" inline series
      newest→oldest from `unknownPileOverTime()` with `data-test="unknown-trend"`;
      (removed 2026-11-30 — plan-page declutter, user decision)
`data-test` hooks: `plan-diff-{server->id}`, `diff-change-{storageItemId}`,
       `plan-diff-no-changes`; feature tests `tests/Feature/PlanDiffServiceTest.php` (13
       tests), feature tests `tests/Feature/PlanDiffViewTest.php` (14 tests); no
       regression in existing plan tests.

