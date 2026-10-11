## Method and searches

Scope: the domain and service layers — `app/Models`, `app/Services`, `app/Enums`,
`app/Support`, `app/Rules` (absent), `app/Providers`, and the sibling domain
directories `app/Jobs`, `app/Exceptions`, `app/Contracts`, `app/Concerns`,
`app/Policies`, `app/Actions`. UI layers (`app/Http`, `app/Livewire`) were treated as
out of scope.

Searches run (against `app/ resources/ routes/ config/ database/ bootstrap/`, with
`tests/` counted separately so production references can be distinguished from
test-only ones):

1. **Whole-class reference sweep** — for every `app/**/*.php` class, count references
   outside its own file, split prod vs test. (→ no production-dead class except the
   items below; `EnumCheckConstraints` is production-unreferenced.)
2. **Method name split** — for every declared method, count prod files vs test files
   that reference the name. Narrowed with a **call-form** grep
   `(->|::)method\s*\(` to exclude docblock/string mentions and same-file internal
   calls. (→ 5 production-unused public methods.)
3. **Eloquent relation reachability** — whole-repo grep for each relation name plus
   the dynamic forms `with(`, `load(`, `whereHas(`, `has(`. (→ 3 dead inverse
   relations.)
4. **Enum-case sweep** — `EnumName::CASE` across prod. (→ every case referenced in
   prod; `AuditAction` reaches only Blade label maps — see Referenced prior findings.)
5. **Constant sweep** — `self::CONST` / `Class::CONST` / bare const-name grep in prod
   and tests. (→ 1 dead const.)
6. **Policy-method sweep** — each policy method name vs `authorize('method'` /
   `Gate::` call sites. (→ `viewAny` defined once, never authorized.)
7. **Container bindings** — every `AppServiceProvider` binding checked against
   `app()`, constructor injection and facade use. (→ all resolved.)
8. **Config consumption** — every top-level key of `config/{alerts,backup,restore,ssh,
   verification,classification_rules}.php` checked against `config('…')` /
   `Config::get('…')`. (→ all consumed.)
9. **Wiring sweep** — jobs vs `bootstrap/app.php` schedule + `::dispatch(`; listeners vs
   `Event::listen(`; notifications vs `->notify(`; console commands (none);
   route→Livewire targets.
10. **Unused-import sweep** — each `use` import checked for a second occurrence of its
    short name in the same file.

Findings from prior audits are referenced by ID in the final section and are **not**
re-reported as new.

---

## Findings

### ID AUD-01-01 · bucket SHOULD-FIX · category: dead-code / unused Eloquent relations · location: app/Models/StorageItem.php:82, app/Models/BackupPlan.php:72, app/Models/VerificationRun.php:54 · evidence: `StorageItem::backupPlanItems()`, `BackupPlan::nextPlans()` and `VerificationRun::restoreSafetyResults()` are declared but never referenced anywhere in production or tests — not as a property access, and not through the dynamic loaders `with()`/`load()`/`whereHas()`/`has()`. Each is the unused inverse of a relation that *is* used (`BackupPlanItem::storageItem`, `BackupPlan::previousPlan`/`previous_plan_id`, `DiskLayoutAdvisory::lastRestoreSafetyResult`) · impact: Dead public API on core models; invites accidental use of the inverse instead of the canonical direction and adds surface area to every model change. · proposed fix: Delete the three relation methods. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-01-02 · bucket SHOULD-FIX · category: dead-code / unenforced policy method · location: app/Policies/BackupDestinationPolicy.php:10 · evidence: `viewAny()` returns `true` unconditionally and is the only `viewAny` in the repo; no `authorize('viewAny', …)`, `Gate::` call or Blade `@can` references it (the destinations page authorizes `view`/`create`/`update`/`delete` — `resources/views/pages/backups/⚡destinations.blade.php:215,222,245,328`). The other 15 policies do not define `viewAny` at all · impact: A policy method that looks like an access control but is never consulted; a future reader may believe listing is gated when it is not. · proposed fix: Delete `viewAny()` from `BackupDestinationPolicy` (or wire the list action through it if a list-level gate is intended). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-01-03 · bucket SHOULD-FIX · category: dead-code / unused constant · location: app/Support/DiskLayoutDiskMapper.php:19 · evidence: `DiskLayoutDiskMapper::SYSTEM_DISK_METHOD = 'largest_non_dm'` is the only occurrence of both the constant name and the string `largest_non_dm` in `app/ tests/ resources/ database/` (the behaviour it names is described prose-only in the class docblock and `docs/build-order.md` §4) · impact: Misleads readers into thinking the method is selectable/configurable when it is hard-coded in `systemDisk()`; dead constant. · proposed fix: Remove the constant (or reference it in `systemDisk()`/docs if it is meant to be the named heuristic). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-01-04 · bucket IDEA · category: production-unused public methods (TEST-ONLY) · locations: app/Services/PlanFinalization.php:28 (`canFinalize`), app/Support/CronSchedule.php:90 (`describe`), app/Support/ByteSize.php:55 (`isNull`), app/Support/ByteSize.php:63 (`raw`), app/Services/Backup/DestinationCheckResult.php:41 (`succeeded`) · evidence: each method is exercised only from `tests/`; no `->method(` / `::method(` call site exists in production. Prod uses the alternatives instead: `PlanFinalization::finalize()` (resources/views/pages/plans/⚡index.blade.php:217) re-implements the same gate, `CronSchedule` UI renders `->diffForHumans()`/raw cron instead of `describe()`, and `DestinationCheckResult` consumers branch on `$result->status` directly (resources/views/pages/backups/⚡destinations.blade.php:454-455). `ByteSize` itself is heavily used via `from()/toHuman()/toNullableHuman()` · impact: Low — a public method with no production caller is drift risk and test surface with no consumer; `canFinalize()` duplicates the `finalize()` gate, so the two can diverge. · proposed fix: Decide per method — delete `canFinalize()`, `describe()`, `isNull()`, `raw()`, `succeeded()` if not intended as a public API, or wire them; otherwise mark them `@internal`/add a "used by tests as specification" note. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-01-05 · bucket IDEA · category: production-unused helper class (TEST-ONLY / LATENT) · location: app/Support/Database/EnumCheckConstraints.php:48 · evidence: zero production references. The only migration that touches these CHECK constraints (`database/migrations/2026_09_30_000001_harden_domain_schema.php:57,193-219`) re-implements `constrainedColumns()`/`checkClauses()`/`checkExpression()`/`constraintName()` as private methods instead of calling the helper. The class is consumed only by `tests/Feature/Database/EnumCheckConstraintsTest.php` and `tests/Feature/Database/SchemaHygieneTest.php` (via `refresh()` to reset schema). Its own docblock states it is "the one canonical way a migration touches the domain enum CHECK constraints" — i.e. a future-migration helper that no migration yet uses · impact: The canonical helper and the migration's private copy can drift; today only the tests reconcile them. · proposed fix: Either have the migration call `EnumCheckConstraints` (removing the private duplicate), or annotate the class as test/future-migration infrastructure so it is not mistaken for live prod code. · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-01-06 · bucket IDEA · category: dead imports · locations: app/Jobs/RunBackupPlanJob.php:9 (`use App\Models\Server;`), app/Jobs/RunVerificationJob.php:6 (`use App\Models\Server;`), app/Services/DiskLayout/EscalationResolver.php:6 (`use App\Models\Classification;`), app/Services/DuePlanScheduler.php:17 (`use Illuminate\Support\Facades\Notification;`) · evidence: each imported short name occurs exactly once in its file (the `use` line) — verified by second-occurrence grep · impact: Noise; can trip "unused import" tooling and mislead about dependencies. · proposed fix: Remove the four unused `use` statements. · size: S · depends-on: none · confidence: VERIFIED

---

## Referenced prior findings (not re-reported)

- **`reason` field in `config/classification_rules.php` — ALREADY KNOWN** (`docs/build-order/phase-16-post-audit-improvements.md:177-179`, "Dead code / drift … ignored per-rule `reason` fields"). Not a new finding. **New evidence added by this audit:** the field is ignored not only where classification is produced but also where rules are *generated* — `CuratedRuleSnippetGenerator::generate()` emits a `'reason' => '…'` key into every promoted snippet (`app/Services/Classification/CuratedRuleSnippetGenerator.php:46,55`), so the promote-correction flow keeps writing a field nothing reads; and `CuratedRuleMatcher::classificationFromRule()` always substitutes its own string, `"CONFIDENT via curated rule: {$slug}:{$match}"` (`app/Services/Classification/CuratedRuleMatcher.php:203`). The config currently carries 23 `'reason' =>` entries. Consumer fact: the `reason` attribute on the `Classification` model/table *is* live; only the config-rule input is dead.
- **`AuditAction` cases without business-logic call sites — ALREADY KNOWN** as `P14C-5` in `.scratch/phase-14c-findings.md:58-80` (`SERVER_DELETE`, `SSH_KEY_GENERATE`, `SSH_KEY_REVOKE`, `DESTINATION_*`). This audit's enum sweep reproduces it and confirms those cases appear in prod only inside Blade label maps; not re-reported.
- **`App\Models\ClassificationRule` + factory — RESOLVED** (phase-16 "Can defer" list); the model and factory are absent and the dead `classification_rules` table was dropped by `database/migrations/2026_10_02_000001_drop_classification_rules_table.php`. Verified absent; no action.

---

## Bucket-count summary

**MUST-FIX: 0 · SHOULD-FIX: 3 · IDEA: 3.** No MUST-FIX findings — nothing here causes data loss, false recoverability, an invariant violation, a security gap, or false assurance; every item is unused/duplicated surface with no runtime impact. The three SHOULD-FIX items are unambiguous removals: three dead inverse Eloquent relations (AUD-01-01), an unconsulted `viewAny()` policy method (AUD-01-02), and an unreferenced `SYSTEM_DISK_METHOD` constant (AUD-01-03). The three IDEA items need a judgement call rather than a mechanical delete: five production-unused public methods that are currently only test-exercised, one of which (`canFinalize()`) duplicates the `finalize()` gate (AUD-01-04); the `EnumCheckConstraints` helper that is production-unreferenced because the migration keeps a private copy of its logic (AUD-01-05); and four dead imports (AUD-01-06). The previously-reported `reason` config field, the `P14C-5` `AuditAction` gaps, and the already-deleted `ClassificationRule` model/factory are referenced, not re-reported. All other classes, enum cases, container bindings, config keys, jobs, listeners, notifications and routes checked in this sweep are actively referenced.
