---
paths:
  - 'resources/views/pages/classifications/**'
---

# Classifications

## Classification results page shows latest row per volume, never history
Classification rows are append-only run history (ClassificationRunner appends one row per storage item per re-classify — by design, build-order §2). Any UI that lists classifications MUST show the latest row per storage item via `classifications()->latest('id')->first()` (matching BackupPlanBuilder) and must NOT iterate `$item->classifications` — that renders every historical run side by side (the "immich config twice" duplicate bug). Filters apply before `latest('id')`.
