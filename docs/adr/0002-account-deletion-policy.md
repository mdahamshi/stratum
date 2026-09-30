# ADR 0002: Account deletion policy — cascade owned resources, restrict on restore history

Date: 2026-10-01
Status: Accepted

## Context

The `restores.backup_id` foreign key was flipped to `ON DELETE RESTRICT` in migration `2026_09_30_000001_harden_domain_schema.php` (GF-25) to preserve audit integrity — no delete path may lean on cascading through restores. However, the cascade chain from `users` through `servers` → `backups` → `restores` means a user deletion would either:

1. Fail with a QueryException on PostgreSQL/MySQL when the RESTRICT constraint is hit (PostgreSQL enforces RESTRICT strictly and a QueryException is the expected outcome; this behavior is plausible-not-verified as no Postgres run was performed, but the pre-check design makes the DB-side behavior irrelevant, which is precisely the argument for it)
2. Silently succeed on SQLite (cascading deletes bypass RESTRICT in SQLite's implementation)

Neither is acceptable. A user with restore history must get a friendly validation error, and the user row must survive untouched. A user without restore history should delete normally with all owned resources cascading away.

The real cascade chain is:
- `users` → `servers` (`servers.user_id` CASCADE)
- `servers` → `backups` (`backups.server_id` CASCADE)
- `backups` → `restores` (`restores.backup_id` RESTRICT — flipped by harden migration)
- `users` → `backup_destinations` (`backup_destinations.user_id` CASCADE)
- `servers` → `backup_plans` (`backup_plans.server_id` CASCADE)
- `servers` → `storage_items` (`storage_items.server_id` CASCADE)
- `servers` → `applications` (`applications.server_id` CASCADE)
- `servers` → `host_facts` (`host_facts.server_id` CASCADE)
- `servers` → `verification_runs` (`verification_runs.server_id` CASCADE)
- `servers` → `recovery_scores` (`recovery_scores.server_id` CASCADE)
- `servers` → `disk_layout_advisories` (`disk_layout_advisories.server_id` CASCADE)
- `servers` → `alerts` (`alerts.storage_item_id` RESTRICT — also flipped by harden migration)

## Test Environment

The test suite previously ran with foreign keys OFF (`DB_FOREIGN_KEYS=false` in `phpunit.xml`), so no cascade/restrict was ever enforced in tests. As of this change, `phpunit.xml` sets `DB_FOREIGN_KEYS=true`, making the SQLite cascade-order bypass of `restores.backup_id` RESTRICT observable in tests. This is not a migration bug — it is the expected behavior when foreign key enforcement is enabled.

## Decision

1. **Pre-check for restore history before deletion.** In the account deletion modal (`resources/views/pages/settings/⚡delete-user-modal.blade.php`), before attempting the delete, check if the user has any restores via their servers/backups:
   ```php
   Restore::whereHas('backup.server', fn ($q) => $q->where('user_id', $user->id))->exists()
   ```
   If true, add a validation error on the password field: "You have restore history. Account deletion is blocked to preserve audit integrity." and return early.

2. **Cascade for users without restore history.** If no restore history exists, proceed with the normal Eloquent `delete()` which cascades through all owned resources via the database-level CASCADE foreign keys.

3. **Export and anonymization explicitly deferred.** Alternatives such as "export restore history then allow deletion" or "anonymize user but keep restore records" are deliberately not implemented. They add significant complexity (GDPR export pipeline, referential integrity with anonymized FKs) and are not required for v1. The RESTRICT + friendly error is the minimal safe path.

4. **Why pre-check over try/catch.** A pre-check is used instead of catching the FK violation because:
   - It can never leak a QueryException (500) regardless of database backend
   - The error message is specific and actionable ("you have restore history" vs generic FK error)
   - It works consistently across SQLite (tests) and PostgreSQL (production) despite SQLite's cascade-bypass quirk
   - The check is a single indexed query — negligible performance cost

## Consequences

- Users with any restore history (even a single completed/failed restore) cannot delete their account via the UI. They must contact support for manual data removal if absolutely necessary.
- The modal subheading copy ("all of its resources … permanently deleted") remains accurate for the without-restore-history path. The with-restore-history path shows the validation error instead.
- No changes to the harden migration — the RESTRICT constraint remains as the backstop.
- The pre-check query uses the existing indexes on `restores.backup_id`, `backups.server_id`, `servers.user_id` — no new indexes needed.

## Alternatives Considered

| Alternative | Rejected Because |
|-------------|------------------|
| Try/catch QueryException | Leaks 500 on any unexpected FK error; message not user-friendly; SQLite bypass means catch never triggers in tests |
| Export restore history then delete | Requires export pipeline, GDPR compliance, scheduled cleanup — out of v1 scope |
| Anonymize user (keep restores) | Referential integrity with anonymized FKs is complex; audit value of "who owned this restore" is lost |
| Soften RESTRICT to SET NULL | Loses audit trail; `restores.backup_id` is NOT NULLABLE |
| Allow deletion but soft-delete user | Cascades would still hit RESTRICT; adds `deleted_at` to all tables — scope creep |