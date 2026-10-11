## Method and searches

Scope: **test quality C — behaviour masked by the test database.** The suite now
runs on PostgreSQL (`phpunit.xml:34-40`, `DB_CONNECTION=pgsql`, `DB_FOREIGN_KEYS=true`;
gate = `bin/ci/test-postgres.sh`; ADR `docs/adr/0003-postgres-for-write-model.md`).
The hunt is for tests whose *pass* comes from the backend rather than the behaviour
they claim: assertions sensitive to physical row order without an explicit `orderBy`;
tests whose setup only works because Postgres silently applies an `ON DELETE` rule or
dirty-check; tests that re-implement the production query inline and assert on their
own copy; and driver-conditional branches that are now dead.

Read-only: this slice names defects and mutation-proves the load-bearing ones. No
production or test file was edited by the final tree; the two mutation proofs below
were reverted and `git status --porcelain` is clean apart from this file.

Dedupe: `.scratch/test-audit-2026-10-08.md`, `docs/audits/2026-10-11-cleanup/05-test-quality-vacuous-weak.md`
(**mocks-the-unit-under-test** and **name-vs-body** were swept there and are not
re-reported as their subjects), `docs/audits/2026-10-11-cleanup/06-test-quality-fixtures.md`,
`docs/build-order/phase-16-post-audit-improvements.md`, `.scratch/phase-14a|14b|14c-findings.md`,
`docs/build-order/phase-17-engineering-review-remediation.md`,
`docs/build-order/phase-18-backup-pipeline-review.md`, and
`docs/reviews/backup-pipeline-review-2026-10-03.md`. ADR 0002 (account-deletion /
cascade) and ADR 0003 (Postgres cutover, NULLS LAST / `LIKE`) are referenced, not
re-litigated.

Searches run (all `tests/`, cross-checked against the production code each test pins):

1. **Row-order sweep** — every assertion whose expected value is a literal array
   (`->toBe([...])`, `->all())->toBe(`, `->toEqual(`) compared against the query that
   produced it; each producing query checked for `orderBy`/`sort`.
2. **Unordered read sweep** — `->get()`, `->pluck(` without a following
   `orderBy`/`sort`/`->values()`/`->unique()`, then indexed (`[0]`, `->first()`).
3. **Query-log sweep** — every `DB::enableQueryLog()` / `getQueryLog()` site; the
   captured SQL compared against the production method the test names.
4. **Inline-query sweep** — test bodies containing `orderByRaw(`/`->query()`/`->where(`
   on a table the production method under test also queries; flagged when the test
   never invokes the production method.
5. **Driver-branch sweep** — `getDriverName()`, `PRAGMA`, `information_schema`,
   `sqlite`, `:memory:` across `tests/`, each branch checked for reachability under the
   current `pgsql`-only configuration.
6. **Cascade / FK sweep** — `delete()`, `->delete()` combined with count/`find()`
   assertions; each traced to whether the delete is enforced by the DB (`ON DELETE`) or
   by an explicit application pre-check.
7. **Dirty-check sweep** — test setup lines that call `$model->update([...])` with the
   value the model already holds in memory, after a DB write that changed the same
   column.
8. **SQL-dialect coupling sweep** — assertions on `nulls last`, `"double quoted"`
   identifiers in captured SQL.

Negative results (recorded so the gaps are not re-audited): the `is_stale` / boolean
assertions (`StorageDiscoveryServiceTest.php:686,746-747,793,803`, `ServerDiscoveryJobTest.php:165`)
are safe because `StorageItem::casts()` maps the column to `boolean`
(`app/Models/StorageItem.php:115`), so both drivers yield a PHP `bool`;
`StorageMeasurementCollectorTest.php:330` and `StorageDiscoveryServiceTest.php:599,641`
call `->sort()` or compare two identical unordered reads; the enum-CHECK tests
(`EnumCheckConstraintsTest.php`, `SchemaHygieneTest.php:46-72`) are genuine DB-level
assertions; `BackupDestinationsPageTest.php:361-386` deliberately seeds a QUEUED row and
proves the observable nulls-last behaviour rather than asserting SQL text; and
`StorageMeasurementStoreTest.php:223` pins the deliberate Postgres case-sensitive `LIKE`
(ADR 0003) with an observable assertion.

---

### ID AUD-07-01 · bucket SHOULD-FIX · category: test passes for a wrong reason (setup is a silent no-op)

· location: `tests/Feature/RestoreRunnerTest.php:772-773` (test `it('deleted target server: throws and flips row to FAILED')` at `:738`)

· evidence: the test deletes the target server, then "manually" re-points the restore at
the deleted id:

```php
$targetServer->delete();
$restore->update(['target_server_id' => $targetServer->id]); // Manually set to deleted server's ID
```

`restores.target_server_id` is `constrained('servers')->nullOnDelete()`
(`database/migrations/2026_09_14_000002_add_target_server_id_to_restores_table.php:12`),
so `$targetServer->delete()` leaves the **DB** row with `target_server_id = NULL`. The
following `update()` sets the attribute to the value the in-memory model already holds
(the factory value), so Eloquent's dirty check finds nothing to write — `performUpdate`
only issues an UPDATE when `count($dirty) > 0`
(`vendor/laravel/framework/src/Illuminate/Database/Eloquent/Model.php:1515-1518`).
Mutation-proved (see **Mutation proofs**): an added assertion that the DB column is
`NULL` at that point passes. The guard trips only because the *in-memory* `$restore`
still carries the stale non-null id, so `$restore->targetServer` resolves to `null`
while `$restore->target_server_id !== null`
(`app/Services/Restore/RestoreRunner.php:122-128`).

· impact: the test advertises a DB-level "dangling target_server_id" state that the FK
rule makes impossible; it actually verifies the guard only against a stale in-memory
model. A future change that reloads/refreshes the restore before running (a common
defensive pattern) would make `target_server_id` read as `NULL`, skip the guard
entirely, and the test would no longer exercise the branch. It also means the
`nullOnDelete` rule itself is never directly asserted (see AUD-07-05).

· proposed fix: build the dangling-reference state without relying on a no-op —
e.g. force the column with `DB::table('restores')->where('id',$restore->id)->update(['target_server_id'=>$targetServer->id])` inside a SAVEPOINT, or assert the guard through a stale model explicitly and document that refresh is intentionally not called.

· size: S · depends-on: none · confidence: VERIFIED (test green; DB NULL mutation-proved)

---

### ID AUD-07-02 · bucket SHOULD-FIX · category: test does not invoke the unit under test (inline copy of the production query)

· location: `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php:350-415` (describe `'RestoreTestRunner nulls-last ordering'`, tests at `:351` and `:388`)

· evidence: both tests claim to prove the nulls-last ordering of
`RestoreTestRunner::run()`'s backup selection (`app/Services/Verification/RestoreTestRunner.php:75-80`),
but neither calls the runner. They re-issue the query by hand and assert on the query
*they* just ran:

```php
$query = $this->server->backups()
    ->where('status', BackupStatus::COMPLETED)
    ->whereNotNull('snapshot_id')
    ->orderByRaw('completed_at desc nulls last, id desc')   // :367
    ->first();
...
expect($capturedSql)->toContain('nulls last');   // :383 — the test's own SQL
expect($query->id)->toBe($backup->id);           // :385 — the test's own result
```

The `getQueryLog()` capture (`:362-381`) therefore contains the test's inline query, not
the runner's. The companion `tests/Feature/Verification/RestoreTestRunnerTest.php` only
ever seeds a **single** COMPLETED backup per server (`createRestoreTestFixtures()`, no
`Backup::factory` there), so no test anywhere exercises the runner's actual ordering
choice between competing COMPLETED/RUNNING rows.

· impact: if `RestoreTestRunner::run()` regressed to `latest('completed_at')` (the exact
PostgreSQL NULLS-FIRST bug GF-28b fixed), the entire suite stays green — the only test
that claims to cover it asserts a copy of the correct query, not the production one. This
is the DB-masking case where the *test's* query behaves correctly on Postgres while the
production query is unobserved.

· proposed fix: drive the real path — seed two COMPLETED backups (newer/older) plus a
RUNNING sibling with `completed_at = null`, call `$runner->run($run)` with the mocked
executor already used by `RestoreTestRunnerTest`, and assert the selected `snapshot_id`.
Delete the inline query.

· size: M · depends-on: none · confidence: VERIFIED

---

### ID AUD-07-03 · bucket SHOULD-FIX · category: assertion depends on physical row order with no `orderBy`

· location: `tests/Feature/StorageDiscoveryServiceTest.php:682-685` (test `keeps two containers sharing a mount_path as separate items, not collapsed`); same class at `:588-599` and `:628-641`

· evidence:

```php
$items = StorageItem::where('server_id', $this->server->id)->where('mount_path', '/data')->get();  // :682
expect($items)->toHaveCount(2)
    ->and($items->pluck('application_id')->all())->toBe([$alpha->id, $beta->id])   // :685
```

The query has no `ORDER BY`; the assertion pins `[alpha, beta]`. It currently passes
because PostgreSQL returned the two rows in heap/insertion order. Mutation-proved (see
**Mutation proofs**): adding `->orderByDesc('application_id')` to the *test's* read flips
it red — the assertion is order-coupled. The sibling comparisons at `:599` and `:641`
(`pluck('id')->all())->toBe($discoveredIds)`) compare two *different* unordered reads and
pass only because the second query happens to return the same physical order as the
first.

· impact: the behaviour under test ("two containers sharing a mount_path are two items,
not one") is order-independent and correctly asserted by the surrounding `:688-695`
lookups; the `:685` array assertion is incidental-order brittle. Any change that inserts
or updates rows differently (a seq-scan order shift, a rewrite) turns it red for a
reason unrelated to the contract, and — worse — it can pass while the service inserts the
two items in the opposite order, hiding a real regression in discovery ordering.

· proposed fix: assert set membership, e.g.
`expect($items->pluck('application_id')->sort()->values()->all())->toBe(collect([$alpha->id,$beta->id])->sort()->values()->all())`,
or add an explicit `->orderBy('application_id')` to the read and to the `$discoveredIds` capture.

· size: S · depends-on: none · confidence: VERIFIED (mutation-proven order-sensitivity; pass-reason = heap order)

---

### ID AUD-07-04 · bucket SHOULD-FIX · category: ordering tiebreaker asserted as SQL text (and one test names an impossible outcome)

· location: `tests/Feature/PlanLatestBackupOrderingTest.php:113-155` and `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php:242-282`

· evidence: both "tiebreaker" tests assert only that the captured SQL contains `id desc`
and never observe which row won. On PostgreSQL the tiebreaker is fully observable:
all rows share `started_at = NULL` / `completed_at = NULL`, so `id desc` alone decides.
`RecoveryScoreNullsLastOrderingTest.php:242` is additionally mis-named — *"picks the
higher-ID RUNNING run when all runs are RUNNING"* — while the production method it calls
filters `status = COMPLETED` (`app/Services/Verification/RecoveryScoreCalculator.php:24-31`),
so no RUNNING row can ever be picked; the test itself asserts `score === 0` (`:263`),
contradicting its own title.

· impact: the second sort key of the two most tiebreaker-sensitive queries
(`latestBackup`, `backupCompletedScore`) is only verified by string-matching the SQL the
test-dialect emits; it is not verified that the higher id is actually selected. The
misleading name invites a future reader to trust coverage that does not exist, and the
`toContain('nulls last')`/`toContain('id desc')` assertions are coupled to PostgreSQL
identifier quoting (`"backups"`, `:64`/`:147`), so they silently depend on the backend's
SQL renderer.

· proposed fix: create two QUEUED (or two RUNNING) rows and assert the *selected* id via
the observable surface (the plans page's rendered latest run, or the returned score's
`verification_run_id` / the runner's chosen backup) instead of the SQL string; rename the
`:242` test to describe the COMPLETED-filter behaviour it actually checks.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-07-05 · bucket IDEA · category: test name promises a DB rule the body never checks (stale SQLite workaround)

· location: `tests/Feature/RestoreTargetServerTest.php:20-34` (test `adds target_server_id as nullable FK with nullOnDelete`)

· evidence: the test verifies only column presence and `nullable === true`; the comment
(`:29`) still reads *"SQLite doesn't expose FK delete_rule via information_schema; verify
nullability instead."* The suite now runs on PostgreSQL, where the delete rule is
introspectable (`reference_option` in `information_schema.referential_constraints`, or
`pg_constraint.confdeltype`), and the migration does set `nullOnDelete`
(`database/migrations/2026_09_14_000002_add_target_server_id_to_restores_table.php:12`).
A repo-wide check found **no** test that deletes a server and asserts
`restore.target_server_id` becomes `NULL` (the closest, `RestoreRunnerTest.php:772`,
does not assert the column — see AUD-07-01).

· impact: the FK's real guarantee — deleting the target server detaches (not cascades,
not restricts) every restore that pointed at it — is unverified, while a test named for
it gives the false assurance that it is. The comment also documents a constraint that no
longer exists for the default driver.

· proposed fix: replace the nullability-only body with an observable delete: create a
restore with `target_server_id`, delete the server, assert
`$restore->fresh()->target_server_id` is `null`; drop the stale SQLite comment.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-07-06 · bucket IDEA · category: driver-conditional branch is dead; name promises index coverage that is absent

· location: `tests/Feature/AuditLogModelTest.php:16-54`

· evidence: the schema check branches on the driver (`:34-43`): a `pgsql`
`information_schema.columns` query, else `PRAGMA table_info`. Under the `pgsql`-only
configuration the `else` branch is unreachable, and the test name claims
`..._with_all_columns_and_indexes` (`:16`) yet no index is ever inspected — only column
names via `assertContains`. The same file's `assertDatabaseHas` deliberately omits
`context` because of a Postgres JSON-comparison note (`:30`).

· impact: low — the pgsql column assertion is real. But the branch keeps a driver the
project no longer runs, suggesting to a reader that SQLite is still a supported test
target, and the "indexes" half of the name is not implemented.

· proposed fix: collapse to the single `information_schema` path (or use
`Schema::getColumnListing`/`getIndexes`), and either add an index assertion or drop
"indexes" from the name.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-07-07 · bucket IDEA · category: documentation still instructs SQLite-specific, non-observable test patterns

· location: `.ai/rules/general.md:45` and `:66-70`

· evidence: the rule file still states *"The Pest suite runs on `sqlite :memory:`"*
(`:45`) and prescribes SQLite falsifiability patterns — "FK assertions use pre-check +
raw-SQL pattern … never assert live FK-violation expectations on SQLite" and
"Driver-dependent ordering assertions assert SQL text … rather than relying on
observable ordering" (`:66-70`). The suite is PostgreSQL now (ADR 0003) and those
behaviours *are* observable, which is exactly why AUD-07-02/AUD-07-04 chose inline-query
and SQL-text assertions. `.ai/rules/laravel.md:36-38` still describes the SQLite
table-rebuild branch of the enum-constraint helper.

· impact: agents loading these rules are told to write the weaker, backend-coupled
assertions this audit is flagging, so the defect class will keep being re-introduced.

· proposed fix: update `.ai/rules/general.md` to the Postgres reality (observable FK and
NULLS-ordering assertions on the default suite; SQLite probe connections only for the
helper's own driver branches), noting the probe exception for `SchemaHygieneTest`.

· size: S · depends-on: none · confidence: VERIFIED

---

## Mutation proofs

Two mutations were applied to prove the load-bearing findings; both were reverted and
`git status --porcelain` was clean afterwards.

1. **AUD-07-03 is order-coupled.** Added `->orderByDesc('application_id')` to the test's
   own read at `tests/Feature/StorageDiscoveryServiceTest.php:682`. Result: the test
   `keeps two containers sharing a mount_path as separate items, not collapsed` ran
   **red** (`failed: 1`, `Failed asserting that two arrays are identical … 0 => 1, 1 => 2`
   vs `0 => 2, 1 => 1` at `:685`). Reverted; green again.

2. **AUD-07-01's setup is a no-op.** Added
   `->and(\DB::table('restores')->where('id',$restore->id)->value('target_server_id'))->toBeNull()`
   to `tests/Feature/RestoreRunnerTest.php` (test `deleted target server`, after the
   `$restore->update(['target_server_id' => $targetServer->id])` line). Result: the
   assertion **passed** (`7` assertions), proving the DB column is `NULL` — the
   "manually set it back" update never wrote. Reverted; green again.

## Bucket-count summary

**MUST-FIX: 0** — no test proves a shipping-path defect invisible; every reported item is
false assurance or brittleness, not a masked production bug on a critical path.
**SHOULD-FIX: 4** — `RestoreRunnerTest.php:772` builds its "deleted target server" state
with a silent no-op and depends on a stale in-memory model (AUD-07-01); the
`RestoreTestRunner` nulls-last describe block never calls the runner and asserts an inline
copy of the production query, leaving the runner's ordering entirely unverified
(AUD-07-02); `StorageDiscoveryServiceTest.php:685` asserts row order with no `ORDER BY`
(AUD-07-03, mutation-proven); and the two tiebreaker tests assert SQL text instead of the
observable winner, one under a name that describes an impossible outcome (AUD-07-04).
**IDEA: 3** — `RestoreTargetServerTest.php:20` promises the `nullOnDelete` FK rule but
checks only nullability, and no test asserts the rule directly (AUD-07-05); the
driver-conditional schema check in `AuditLogModelTest.php:34` has a dead SQLite branch and
a name that over-promises indexes (AUD-07-06); and `.ai/rules/general.md:45,66-70` still
teaches the SQLite-era non-observable patterns that produce findings AUD-07-02/04
(AUD-07-07). Deliberately **not** reported: the boolean/`is_stale` and case-sensitive
`LIKE` assertions (safe/correct on Postgres), the `->sort()` and two-identical-read
comparisons, the genuine DB-level enum-CHECK and nulls-last observable tests, and anything
already bucketed by audits 05 / 06 or `.scratch/test-audit-2026-10-08.md`.
