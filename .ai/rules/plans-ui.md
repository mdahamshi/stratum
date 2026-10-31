---
paths: ["resources/views/pages/plans/**"]
---

- Latest plan per server only (never history) — eager-load via
  `fn ($q) => $q->latest('id')->limit(1)` on the `backupPlans` relation. Use
  `latest('id')`, NOT `latest()`: Postgres `timestamp(0)` collides same-second
  creates, making `LIMIT 1` non-deterministic without a primary-key tiebreak.
  Note `limit(1)` on an eager-load is a global cap across the whole IN batch —
  fine here since it matches the single-latest-plan-per-server intent.
- Policy badge colors live on the enum: REQUIRED blue / EXCLUDE slate / REVIEW amber / ASK red / SKIP zinc
- Plan-row Skip/Unskip control: `togglePlanItemSkip(int $planItemId)` is the guarded
  Livewire action; it authorizes `update` on the page's server, loads the plan item
  scoped to `whereHas('plan', server_id = this server)`, toggles `plan_skip` on its
  storage item, rebuilds via `BackupPlanBuilder::build($this->server)`, unsets
  `$this->plan`, and toasts the skip/unskip messages. Render
  `data-test="skip-item-{id}"` for REQUIRED/REVIEW/ASK items and
  `data-test="unskip-item-{id}"` when `storageItem->plan_skip` is true, in the
  policy cell next to the badge. The Excluded card carries a fourth bucket
  `data-test="excluded-skipped"` (title `Skipped by you`) via `isManualSkip()`.
- Sizes via `ByteSize::toNullableHuman()` — auto-scale, null → '—', zero → '0 B'
- Every row authorized via `BackupPlanPolicy` / `ServerPolicy` (`$this->authorize('view', $server)`)
- Finalization action conventions:
  - Confirm modal before finalize (Flux `modal.trigger` + `modal` at end of server section)
  - Authorize via `BackupPlanPolicy::update` in the action
  - Blocking callout lists live `PlanFinalization::blockingItems()` capped at 5 paths + "+N more"
  - REVIEW and SKIP items never block finalization (only ASK/UNKNOWN blocks)
  - Refresh computed state after mutation with `unset($this->servers)`
  - Catch `PlanBlockedException` (toast error) and `LogicException` (toast warning) for user feedback
- REVIEW item surfacing:
  - Amber `flux:callout variant="warning"` (data-test="review-items") below stat cards, above table
  - Live from `$plan->items->where('policy', Policy::REVIEW)` — no new query (eager-loaded)
  - Capped at 5 mount paths with `… +N more`; `font-mono text-xs` mirrors blocking callout
  - Title emphasizes "included by default because rebuild cost is real" — REVIEW ≠ blocking
  - Renders for finalized plans too (informational, not tied to finalizeability)
  - REVIEW table rows: amber `flux:icon.arrow-path` mini next to Policy badge + `data-test="review-row-{item-id}"`
  - ASK rows stay red-badge only; REQUIRED/EXCLUDE unchanged
- Plan diff view (when `previousPlan` exists):
  - Contained "What changed since the last run" block per server section
  - Lists `added` (green badge), `removed` (red badge), `changed` (amber badge) rows from `PlanDiffService::diff()`
  - Each row: display name + mount path, old→new policy badges for `changed`, size via `ByteSize::toNullableHuman()`
  - `data-test="plan-diff-{server->id}"` on section, `data-test="diff-change-{storageItemId}"` per row
  - Zero changes → "No changes since the last run" notice with `data-test="plan-diff-no-changes"`
  - Hidden/absent when no `previousPlan` (first run) — testable via `assertDontSee`
- UNKNOWN-pile trend:
  - From `unknownPileOverTime()`: compact inline series newest→oldest of ASK counts/sizes
  - Format: `N paths · SIZE → M paths · SIZE` with `data-test="unknown-trend"`
  - Header: "UNKNOWN paths over recent runs"
  - Single prior run still renders a valid (short) series

- Server accordion (str-011, decided 2026-09-09; independent toggle follow-up 2026-09-10):
  - Header row per server, always visible, clickable, with a chevron
    (`flux:icon.chevron-down` up when open) + `data-test="server-toggle-{id}"`;
    body wrapped in `data-test="server-section-{id}"`.
  - State: `public array $expandedServerIds = [];` + `public function toggleServer(int $id): void`
    (toggle membership: `in_array` → `array_diff`/spread, no duplicates).
  - Render body when `in_array($server->id, $this->expandedServerIds, true)`.
  - All servers START collapsed; sections open/close independently (multiple open at once).
  - The entire per-server card (stat cards, review/blocking callouts, diff block, table,
    finalize modal) lives inside the body. Keep the modal placement inside the section
    so it still finds its trigger.
  - Livewire 4 conventions: `wire:click` for toggles, `unset($this->servers)` still
    refreshes after finalize (body stays governed by the accordion — do not auto-expand
    on finalize).
  - 2026-09-25 decision (str-095): on `pages/plans` accordion headers the server name is
    PLAIN TEXT (the whole row expands via `wire:click="toggleServer"`); navigation to
    the server detail is an explicit `wire:click.stop` ghost icon-link
    (`data-test="open-server-<id>"`) at the row end, and the row carries a hover
    affordance (`hover:bg-zinc-50 dark:hover:bg-zinc-800/50 rounded-lg transition p-2 -m-2`).
    Applies to every server-accordion header in the app — the `pages/classifications`
    header is the byte-identical clone (str-098); new accordions copy `pages/plans`.