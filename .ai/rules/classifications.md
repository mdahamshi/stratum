---
paths:
  - 'resources/views/pages/classifications/**'
---

# Classifications

## Classification results page shows latest row per volume, never history
Classification rows are append-only run history (ClassificationRunner appends one row per storage item per re-classify — by design, build-order §2). Any UI that lists classifications MUST show the latest row per storage item via `classifications()->latest('id')->first()` (matching BackupPlanBuilder) and must NOT iterate `$item->classifications` — that renders every historical run side by side (the "immich config twice" duplicate bug). Filters apply before `latest('id')`.

## Effective-state display
Resolved paths (via UserClassificationCorrection) display the correction's data_nature + EXPLICIT tier + 100% confidence in the VIEW only. The underlying Classification row is NEVER mutated (append-only history). Filters (data_nature, tier) match against these effective values so a resolved-derived path appears under dataNatureFilter='derived' even though its raw row is UNRESOLVED/UNKNOWN. The Reason cell always shows the engine's original reason (unchanged).
