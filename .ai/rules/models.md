---
paths:
  - 'app/Models/**'
---

# Models

## Server multi-tenancy FK, kind/tier enum cast conventions
Every domain model owned by a user carries a required `user_id` FK + cascadeOnDelete — never nullable/nullOnDelete, or servers orphan. `verification_runs.kind`, `user_classification_corrections.original_tier`, etc. are stored as plain string columns with an app-level PHP enum cast, NOT native DB enum types. StorageItem ↔ Application is a one-to-many via nullable `application_id` FK, not a pivot.
