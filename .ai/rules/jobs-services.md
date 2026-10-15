---
paths:
  - 'app/Jobs/**, app/Services/**'
---

# Jobs Services

## Operations alert on failure at terminalization
Every long-running operation that can end in failure (backup run, restore, verification run including the integrity kind) raises an execution-failure alert when it terminalizes as FAILED — via the alert types added in the alerts feature, with dedup so repeated failures of the same run do not spam. Point of record: wherever the runner/lifecycle flips the row FAILED. Standing rule per user directive 2026-10-15, after six days of daily failing restore_test verifications produced zero alerts. New operation kinds must include their failure alert in the same feature task.
