---
paths:
  - 'app/**'
  - 'config/**'
  - 'database/**'
  - 'resources/**'
  - 'routes/**'
  - 'tests/**'
---

# Laravel / Livewire conventions

- **Livewire 4 syntax only** (`#[Computed]`, `wire:model.live`, etc.) — not Livewire 2 patterns.
- **Form Requests for validation**, not inline `$request->validate()` in controllers, for
  anything beyond a trivial single-field check.
- **Enums for `data_nature`, `tier`, `policy`, `status` fields** — native PHP 8.1+ backed
  enums, not string constants or magic strings.
- **Services over fat models.** Classification, backup planning, and verification logic
  belong in dedicated service classes (`ClassificationEngine`, `BackupPolicyResolver`,
  `RecoveryScoreCalculator`, etc.), not piled into Eloquent model methods.
- **Jobs go through Horizon queues**, not `dispatchSync` outside of tests — backup,
  discovery, and verification runs are inherently long-running.
- **Factories + seeders for every model** added to the domain, so classification/backup
  scenarios are testable without a live SSH connection.
- **Eloquent local scopes need explicit `Builder<TModel>` generics** — a scope's native
  `Builder` param/return trips Larastan's `missingType.generics`; annotate
  `@param Builder<Restore> $query` + `@return Builder<Restore>`, matching the
  `@return BelongsTo<Server, $this>` generics style used on relations (str-066).
