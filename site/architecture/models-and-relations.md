# Models & relations

The authoritative map of Stratum's model layer is
[`docs/reference/models-and-relations.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/reference/models-and-relations.md).
That reference carries the full material: the per-model column table, all 32 enums with
exact case lists, every migration-level foreign key and its `onDelete` rule, the ER
diagrams, the lifecycle state machines, the invariants table and the recorded spec drift.

This page is the map, not a copy. It covers what the layer contains, the boundaries that
constrain new models, and the conventions you are expected to follow when adding one.

## What exists

- **28 Eloquent models** in `app/Models/`, plus **one concern trait** —
  `App\Models\Concerns\HasBackupRestoreCounts`, used by `BackupRepository`
  (`app/Models/BackupRepository.php:8`, `:58`) and `BackupDestination`
  (`app/Models/BackupDestination.php:6`, `:51`). It is not a model.
- **32 string enums** in `app/Enums/`, one per file. Enums are the source of truth for
  state sets; the same cases feed the database CHECK constraints through
  `app/Support/Database/EnumCheckConstraints.php` (reference §5.3).
- 17 models are frozen in the architecture doc (`docs/architecture.md:167-176`). The
  other 11 were added by later phases; the reference's §1 table lists each one with its
  declaring migration, including `ComposeStack` (renamed from `backup_exclusions`),
  `Deployment`, `Report` and the verification-run child rows.

Two things that look like models but are not:

- **There is no `BackupRecommendation`.** Policy is computed from
  `(data_nature, tier)` at plan-build time (`app/Services/BackupPolicyResolver.php:42`)
  and stored on the plan item, cast to the `Policy` enum
  (`app/Models/BackupPlanItem.php:67`).
- **`ClassificationResolution` is a service class**, not an entity; the similarly named
  `UserClassificationCorrection::sourceClassificationResolution()` is a `BelongsTo` to a
  `Classification` row (reference §1).

## The three boundaries

| Boundary | Model(s) | Answers | Never answers |
|---|---|---|---|
| Classification | `Classification` | *what* the data is (`DataNature`) and *how sure* (`Tier`) | include/exclude policy |
| Backup planning | `BackupPlan` / `BackupPlanItem` | which items are included, and why | classification |
| Recovery | `Restore`, `VerificationRun`, `RecoveryScore` | restore outcomes and the Recovery Score | mutating a plan or classification |

The boundary rule comes from the frozen architecture doc
([`docs/architecture.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md)
lines 180–192): discovery never judges, classification never decides policy, planning
never re-classifies. Two stored fields support it:

- `data_nature` and `tier` are separate columns — see
  [data_nature vs tier](../concepts/data-nature-vs-tier.md) and reference §5.2.
  `classification-model.md` §0.1 explains why the two "no signal" values intentionally
  do not share a name.
- Plans are frozen snapshots: each build creates a new `BackupPlan` row and links it to
  the previous one, never mutating an existing plan
  (`app/Services/BackupPlanBuilder.php:44-60`). Diffing walks that chain.

An unclassified path blocks plan finalization by setting `blocked_reason`
(`app/Services/BackupPlanBuilder.php:448-456`); REGENERATABLE paths do not. The
[UNKNOWN-blocking concept page](../concepts/why-unknown-blocks-finalization.md) explains
the product reason.

## Ownership and foreign keys

Every domain row is owned either directly by a `User` (`UserSshKey`,
`BackupDestination`, `UserClassificationCorrection`) or transitively through `Server`.
The conventions are uniform enough to state as a rule:

- **CASCADE** from the owning parent — `servers.user_id`
  (`database/migrations/2026_09_01_000017_add_user_id_to_servers_table.php:13`),
  server-owned children such as `host_facts.server_id`
  (`database/migrations/2026_09_01_000002_create_host_facts_table.php:13`).
- **SET NULL** for optional references — `servers.ssh_key_id`
  (`database/migrations/2026_09_06_151139_add_ssh_key_id_to_servers_table.php:15`),
  `servers.preferred_backup_destination_id`
  (`database/migrations/2026_09_11_123159_add_preferred_backup_destination_id_to_servers_table.php:15`)
  and `audit_logs.user_id`
  (`database/migrations/2026_09_16_020416_create_audit_logs_table.php:13`).
- **RESTRICT** where deleting a parent would destroy history — `restores.backup_id`
  and `alerts.storage_item_id`
  (`database/migrations/2026_09_30_000001_harden_domain_schema.php:55-56`). Account
  deletion is pre-checked in application code (ADR 0002); the constraints are the DB
  backstop (reference §3.2).

The full FK table and the six ER diagrams live in reference §2–§3. Do not add a column
table here — update the reference when the schema changes.

## Lifecycle state machines

Run rows share one shape, with one deliberate difference:

- `BackupStatus` and `RestoreStatus`: QUEUED, RUNNING, COMPLETED, FAILED, CANCELED
  (`app/Enums/BackupStatus.php:7-11`, `app/Enums/RestoreStatus.php:7-11`).
- `VerificationRunStatus`: QUEUED, RUNNING, **PASSED**, FAILED, CANCELED — a verification
  run passes rather than completing (`app/Enums/VerificationRunStatus.php:7-11`).

One-in-flight is **a database constraint, not an application check**. Partial unique
indexes cover the run types:

- backups on `(server_id, repository_id)` where status is queued/running
  (`database/migrations/2026_11_01_000009_contract_backup_repositories.php:33`, replacing
  the destination-keyed index dropped at `:32`);
- verification runs on `(server_id, kind)` and restores in two target/source variants
  (`database/migrations/2026_10_02_000002_partial_unique_indexes_in_flight_guards.php:35-52`).

Each state machine also has named writers and stale-in-flight reapers — for example
`Backup::createQueuedRow()` owns the canonical QUEUED shape
(`app/Models/Backup.php:93`), and stale rows are flipped to FAILED so the index can free
up. The per-state writer/reaper tables are reference §6. `Server.connection_status` and
`DiskLayoutAdvisory.status` are the other two state machines worth knowing (reference
§6.4–6.5).

## Policies

18 of the 28 models register an authorization policy in
`app/Providers/AppServiceProvider.php:231-251`; the rest are authorized transitively
through their `Server` or have no authorization boundary (reference §4). New user-facing
models should follow the transitive-ownership pattern rather than inventing a second
ownership column.

## See also

- [`docs/reference/models-and-relations.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/reference/models-and-relations.md) — the full reference: §1 inventory, §2 ERDs, §3 FKs, §4 per-model, §5 enums, §6 lifecycles, §7 invariants.
- [`docs/architecture.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md) — frozen domain model and the three boundaries.
- [Enums reference](../reference/enums.md) — the same 32 enums, grouped for readers.
- [Audit log](../reference/audit-log.md) — how `AuditLog` is written.
- [data_nature vs tier](../concepts/data-nature-vs-tier.md), [why UNKNOWN blocks finalization](../concepts/why-unknown-blocks-finalization.md).
- [Job / queue topology](./job-queue-topology.md) — which jobs drive these state machines.
