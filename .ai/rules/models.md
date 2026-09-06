---
paths:
  - 'app/Models/**'
  - app/Models/UserClassificationCorrection.php
---

# Models

## Server multi-tenancy FK, kind/tier enum cast conventions
Every domain model owned by a user carries a required `user_id` FK + cascadeOnDelete — never nullable/nullOnDelete, or servers orphan. `verification_runs.kind`, `user_classification_corrections.original_tier`, etc. are stored as plain string columns with an app-level PHP enum cast, NOT native DB enum types. StorageItem ↔ Application is a one-to-many via nullable `application_id` FK, not a pivot.

## Correction writes: update-in-place on (user_id, path_signature), never a unique-constraint error
When a user resolves a path that already has a UserClassificationCorrection for them, update the existing row in place (updateOrCreate on user_id + path_signature) instead of tripping the unique(user_id, path_signature) constraint — the resolution UI is an editing surface. Overwrite data_nature with the newly chosen nature AND refresh original_tier + source_classification_resolution_id to the classification row being corrected now, so the correction always reflects the most recent resolution. Only write the model's existing columns: user_id, path_signature, data_nature, original_tier, source_classification_resolution_id — §5's size/mount-type/host-context columns do not exist on the model.
