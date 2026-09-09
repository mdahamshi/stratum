---
paths:
  - 'resources/views/pages/classifications/**'
---

# Classifications

## Classification results page shows latest row per volume, never history
Classification rows are append-only run history (ClassificationRunner appends one row per storage item per re-classify — by design, build-order §2). Any UI that lists classifications MUST show the latest row per storage item via `classifications()->latest('id')->first()` (matching BackupPlanBuilder) and must NOT iterate `$item->classifications` — that renders every historical run side by side (the "immich config twice" duplicate bug). Filters apply before `latest('id')`.

## Effective-state display
Resolved paths (via UserClassificationCorrection) display the correction's data_nature + EXPLICIT tier + 100% confidence in the VIEW only. The underlying Classification row is NEVER mutated (append-only history). Filters (data_nature, tier) match against these effective values so a resolved-derived path appears under dataNatureFilter='derived' even though its raw row is UNRESOLVED/UNKNOWN. The Reason cell always shows the engine's original reason (unchanged).

## Server accordion (str-011, decided 2026-09-09)
Servers render as a click-to-expand list. One server open at a time; the FIRST server
(ordered by name) starts expanded; clicking the open server's header collapses it
(falling back to first-open); clicking another server's header expands it and collapses
the previous. Header: `data-test="server-toggle-{id}"`, body: `data-test="server-section-{id}"`.
State: `public ?int $expandedServerId = null;` + `toggleServer(int $id)`.

## LIKELY Disagree + Edit affordances (str-011, decided 2026-09-09)
- LIKELY rows (unresolved): show "Confirm as {nature}" button (data-test="confirm-likely")
  PLUS a "Disagree" dropdown (data-test="likely-disagree") with three menu items
  (persistent/regeneratable/derived) calling overrideLikely().
- Resolved rows (LIKELY confirmed, UNKNOWN resolved, CONFIDENT overridden): keep green
  badge + data-test, add "Edit" outline button (data-test="edit-correction") next to it.
- Clicking Edit: renders three-nature picker inline with Cancel button
  (data-test="edit-cancel"). Picker uses the tier's existing action (overrideLikely,
  resolveUnknown, overrideConfident) — no new generic save action. Cancel calls
  toggleEdit and writes nothing. Picking a nature writes the correction in place
  (updateOrCreate, latest answer wins) and closes the picker.
