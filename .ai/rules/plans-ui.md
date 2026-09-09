---
paths: ["resources/views/pages/plans/**"]
---

- Latest plan per server only (never history) — eager-load via
  `fn ($q) => $q->latest('id')->limit(1)` on the `backupPlans` relation. Use
  `latest('id')`, NOT `latest()`: Postgres `timestamp(0)` collides same-second
  creates, making `LIMIT 1` non-deterministic without a primary-key tiebreak.
  Note `limit(1)` on an eager-load is a global cap across the whole IN batch —
  fine here since it matches the single-latest-plan-per-server intent.
- Policy badge colors live on the enum: REQUIRED blue / EXCLUDE slate / REVIEW amber / ASK red
- Sizes via `ByteSize::toNullableHuman()` — auto-scale, null → '—', zero → '0 B'
- Every row authorized via `BackupPlanPolicy` / `ServerPolicy` (`$this->authorize('view', $server)`)
- Finalization action conventions:
  - Confirm modal before finalize (Flux `modal.trigger` + `modal` at end of server section)
  - Authorize via `BackupPlanPolicy::update` in the action
  - Blocking callout lists live `PlanFinalization::blockingItems()` capped at 5 paths + "+N more"
  - REVIEW items never block finalization (only ASK/UNKNOWN blocks)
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