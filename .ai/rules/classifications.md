---
paths:
  - 'resources/views/pages/classifications/**'
---

# Classifications

## Classification results page shows latest row per volume, never history
Classification rows are append-only run history (ClassificationRunner appends one row per storage item per re-classify — by design, build-order §2). Any UI that lists classifications MUST show the latest row per storage item via `classifications()->latest('id')->first()` (matching BackupPlanBuilder) and must NOT iterate `$item->classifications` — that renders every historical run side by side (the "immich config twice" duplicate bug). Filters apply before `latest('id')`.

## Effective-state display
Resolved paths (via UserClassificationCorrection) display the correction's data_nature + EXPLICIT tier + 100% confidence in the VIEW only. The underlying Classification row is NEVER mutated (append-only history). Filters (data_nature, tier) match against these effective values so a resolved-derived path appears under dataNatureFilter='derived' even though its raw row is UNRESOLVED/UNKNOWN. The Reason cell always shows the engine's original reason (unchanged). After a correction, ClassificationRunner appends a correction-derived EXPLICIT row whose reason starts with "EXPLICIT via personal correction:"; the latest row can therefore be this correction-derived EXPLICIT row, and its inline Edit picker routes through editCorrection, which updates the correction's data_nature in place while preserving original_tier and source_classification_resolution_id.

## Server accordion (str-011, decided 2026-09-09)
Servers render as a click-to-expand list. Each server toggles INDEPENDENTLY:
ALL start collapsed; clicking a header opens that server, clicking again closes it,
and multiple servers can be open at once (follow-up 2026-09-10: changed from
single-open-with-first-expanded). Header: `data-test="server-toggle-{id}"`,
body: `data-test="server-section-{id}"`.
State: `public array $expandedServerIds = [];` + `toggleServer(int $id)` (toggle
membership via `in_array` + `array_diff`/spread). Render body when
`in_array($server->id, $this->expandedServerIds, true)`.

## LIKELY Disagree + Edit affordances (str-011, decided 2026-09-09)
- LIKELY rows (unresolved): show "Confirm as {nature}" button (data-test="confirm-likely")
  PLUS a "Disagree" dropdown (data-test="likely-disagree") with three menu items
  (persistent/regeneratable/derived) calling overrideLikely().
- Resolved rows (LIKELY confirmed, UNKNOWN resolved, CONFIDENT overridden, and the
  correction-derived EXPLICIT row produced by ClassificationRunner after a
  correction): keep green badge + data-test, add "Edit" outline button
  (data-test="edit-correction") next to it. The correction-derived EXPLICIT row
  renders the teal resolved badge data-test="resolved-explicit" and its picker
  (data-test="edit-explicit-actions") routes through editCorrection, which
  preserves original_tier and source_classification_resolution_id.
- Clicking Edit: renders three-nature picker inline with Cancel button
  (data-test="edit-cancel"). Picker uses the tier's existing action (overrideLikely,
  resolveUnknown, overrideConfident, editCorrection) — no new generic save action.
  Cancel calls toggleEdit and writes nothing. Picking a nature writes the correction
  in place (updateOrCreate, latest answer wins) and closes the picker.

## Undo personal correction (str-011)
Every resolved row (LIKELY/UNKNOWN/CONFIDENT and the correction-derived EXPLICIT row) renders a `data-test="remove-correction"` button next to Edit that calls `removeCorrection()`, deleting the user's `UserClassificationCorrection` for that path_signature and re-running the engine. The correction row remains the only override persistence surface; undo deletes it.
