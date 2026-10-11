## Method and searches

Scope: **dead configuration and dependencies** — keys in `config/*.php` never read
via `config('…')` / `Config::get('…')`, entries in `.env.example` with no consumer,
unused `composer.json` / `package.json` dependencies, and database columns or tables
that nothing reads. `app/Models`, `app/Services`, `app/Enums`, `app/Support`,
`app/Providers` and the UI/framework layers were audited separately (siblings
`docs/audits/2026-10-11-cleanup/01-dead-code-domain-service.md` "AUD-01" and
`02-dead-code-ui-framework.md` "AUD-02"); no AUD-01/AUD-02 finding is re-reported
here.

Searches run (against `app/ resources/ routes/ config/ database/ bootstrap/ .env.example
composer.json package.json composer.lock package-lock.json Dockerfile* Jenkinsfile*
bin/ docs/`, with `tests/` counted separately so production references can be
distinguished from test-only ones; `vendor/`, `node_modules/` and `graphify-out/`
excluded as generated/third-party unless the third-party package is the *consumer*
being proven):

1. **Config-key sweep (nested)** — every nested key of the project config files
   (`config/alerts.php`, `backup.php`, `restore.php`, `ssh.php`, `verification.php`)
   checked against `config('…')` and `Config::get('…')` call sites across
   `app/ resources/ routes/ config/ bootstrap/`. AUD-01 checked only the *top-level*
   keys of these files (AUD-01 method item 8), so nested keys were swept afresh.
2. **Dynamic-key check** — searched for interpolated config keys
   (`config("parent.{$…}")`, `Config::get("….{$…}")`) that would make a literal grep
   undercount.
3. **`.env.example` reverse sweep** — each declared variable matched to an
   `env('VAR'…)` in `config/` / `bootstrap/`, or to an external consumer
   (`docker-compose.yml`, `phpunit.xml`, `vite.config.js`, and the framework's own
   base configs under `vendor/laravel/framework/config/`).
4. **Composer sweep** — every `require` / `require-dev` package name grepped across
   `app/ config/ routes/ resources/ bootstrap/ Dockerfile* Jenkinsfile* bin/ docs/`;
   `vendor/bin/` listed for a package-provided binary; `composer.json` `scripts`
   inspected; `composer.lock` inspected to see whether another package depends on it.
5. **package.json sweep** — every `dependencies` / `devDependencies` /
   `optionalDependencies` name grepped in `resources/` and `vite.config.js`, then
   cross-checked against the code that actually consumes it: the framework's
   `Illuminate\Foundation\Console\DevCommand` (dynamic `artisan dev` process runner),
   `@laravel/multiplex`, `@laravel/passkeys` package `exports`, and Vite's bundled
   watcher.
6. **DB column sweep** — every column name extracted from `database/migrations/**`
   and counted across production paths (`app/ resources/ routes/ config/ bootstrap/`,
   excluding `app/Models/` fillable/casts annotations) versus `tests/`. Every column
   with zero or ≤2 production hits was inspected individually.
7. **Read-form check** — for suspicious columns, searched raw-SQL / query-builder
   access (`DB::table('…')`, `select(`, `->value(`, `->pluck(`) and Eloquent relation
   reachability (`->relation`, `with('…')`, `load('…')`, `whereHas('…')`) to decide
   whether a written column is ever read.
8. **Table sweep** — every table in `database/migrations/**` checked for a model and
   any reader, and checked against the dropped-table migrations.
9. **Read-only guard** — `git status --porcelain` before and after.

Findings from prior audits are referenced by ID in the final section and are **not**
re-reported as new.

---

## Findings

### ID AUD-03-01 · bucket SHOULD-FIX · category: dead-config / nested key never read · location: config/alerts.php:69 · evidence: `'min_contributors' => 1` inside `disk_usage` is never consumed. Its only occurrence in the repo is the definition itself; `App\Services\Alerts\AlertEvaluator` reads the sibling keys `used_pct_threshold` (config/alerts.php:63), `max_contributors` (:70), `window_hours` (:74) and `dedup_hours` (:79) but never `min_contributors` (grep for the literal across `app/ resources/ routes/ config/ bootstrap/ tests/` returns one line — the config file). No dynamic `config("alerts.disk_usage.{$…}")` read exists · impact: The key describes a "minimum number of contributors included in the named-cause breakdown" (its own docblock, config/alerts.php:64-68) that no code enforces; a contributor-count floor is silently absent, so the docblock promises behaviour the engine does not implement. `min_contributors` and `max_contributors` also read as a symmetric pair, making the dead one easy to trust · proposed fix: Delete `min_contributors`, or actually apply it as a lower bound when building `contributions` in `AlertEvaluator` · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-03-02 · bucket SHOULD-FIX · category: dead-env / no consumer · location: .env.example:76 · evidence: `VITE_APP_NAME="${APP_NAME}"` has no consumer. There is no `import.meta.env.VITE_APP_NAME` or `VITE_APP_NAME` reference anywhere in `resources/` (grep for `import.meta.env` under `resources/` returns nothing) and no `env('VITE_APP_NAME')` in `config/` / `bootstrap/`; `vite.config.js` reads only `VITE_HMR_HOST` (vite.config.js:27). The app's display name comes from `config('app.name')` (`env('APP_NAME')`, config/app.php:19) · impact: A dead Laravel-starter variable that implies the frontend consumes the app name; a reader may assume renaming `VITE_APP_NAME` changes UI text when only `APP_NAME` does · proposed fix: Delete the `VITE_APP_NAME` line from `.env.example` · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-03-03 · bucket SHOULD-FIX · category: unused-dependency / package.json · location: package.json:25 (`devDependencies.chokidar`) · evidence: `chokidar` is declared as a direct devDependency but nothing in the repo imports it (no `chokidar` reference in `resources/`, `vite.config.js`, or any config; `npm ls chokidar` lists it only as the root's own dependency, with no dependents). Vite 8 no longer depends on the package — `node_modules/vite/package.json` has no `chokidar` dependency, and `node_modules/vite/dist/node/chunks/node.js` inlines its own patched watcher (`require_chokidar`, chokidar 3.6.0) rather than importing the hoisted copy; `@voidzero-dev/vite-plus-core` likewise neither depends on nor imports it · impact: Dead direct dependency (a stale Vite<6-era convention) that pins and installs an unused 5.x package; it makes the dependency graph claim a watcher coupling that does not exist · proposed fix: Remove `chokidar` from `devDependencies` · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-03-04 · bucket SHOULD-FIX · category: write-only column · location: database/migrations/2026_09_14_000001_create_alerts_table.php:17 (`context` json column), app/Services/Alerts/AlertEvaluator.php:86,159,254 (writer), app/Models/Alert.php:29,58 (fillable + `array` cast) · evidence: every alert is persisted with a structured `context` payload — `growth_bytes`, `window_hours`, `used_pct`, `mount`, `contributions` (the named-cause list), `data_nature`, `threshold_bytes` / `threshold_pct` — but no production code reads it: `resources/views/pages/alerts/⚡index.blade.php:95-102` renders only `alert_type`, `message` and `created_at`, and there is no `->context` / `['context']` read in `app/` or `resources/` (the only occurrences are the writer and the model's fillable/cast). The page even advertises "Named-cause alerts" (blade:63) while the structured causes it stores are never surfaced · impact: A JSON column is written on every alert and cast on every read for no consumer; because `AlertEvaluator::formatDiskUsageMessage()` already folds the contributions into `message`, the structured payload is pure redundancy today and drifts from the prose as the two evolve independently · proposed fix: Either render `context.contributions`/`threshold_pct` in the alerts table (using the column as designed), or stop writing/casting `context` and drop the column · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-03-05 · bucket IDEA · category: unused-dependency / composer prod require · location: composer.json:14 (`"laravel/chisel": "^0.1.0"`) · evidence: `laravel/chisel` is a **production** `require` (not `require-dev`) but has zero references outside `composer.json` / `composer.lock`: no `use` of any `Laravel\Chisel\…` class in `app/ config/ routes/ resources/ bootstrap/`, no `config/chisel.php` or `chisel.json`, no `vendor/bin/chisel` binary (see `vendor/bin/` listing), and no `chisel` invocation in `Dockerfile*`, `Jenkinsfile*`, `bin/` or the deploy runbook. Nothing else in `composer.lock` depends on it (it appears only as the root-required package at composer.lock:1211). The only mention of its purpose is the CI docs: "`laravel/chisel` … remains a dependency for its actual purpose (code-stripping scripts)" (docs/build-order/phase-15-cicd.md:23-24) — but no such script exists · impact: A code-stripping tool that pulls `nikic/php-parser` into the production image while never being invoked; the docs claim a use (CI code-stripping) that the repo does not implement, so the dependency and its documentation disagree · proposed fix: Add the intended code-stripping script to the CI pipeline, or move `laravel/chisel` to `require-dev` (or drop it) and correct phase-15-cicd.md · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-03-06 · bucket IDEA · category: latent-dependency / OS-specific fallback · location: package.json:12 (`dependencies.concurrently`) · evidence: `concurrently` is consumed only by the framework's `artisan dev` process runner, and only on Windows: `Illuminate\Foundation\Console\DevCommand::handle()` dispatches `'Windows' => runViaConcurrently()` and `default => runViaMultiplex()` (vendor/laravel/framework/src/Illuminate/Foundation/Console/DevCommand.php:60-63). On this Linux/Docker/Jenkins project the `default` branch always runs `@laravel/multiplex` (also present in `optionalDependencies`), so `concurrently` is unreachable in the project's actual environments; `artisan dev:list` confirms the dev processes (horizon, server, pail, vite) are wired through the multiplex path · impact: A non-dev-tool dependency present solely for a Windows-only code path this repo never runs; harmless on Linux but redundant in `dependencies` (not even `devDependencies`) · proposed fix: Move `concurrently` to `devDependencies` (or drop it if Windows development is not supported) · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-03-07 · bucket IDEA · category: write-only column · location: database/migrations/2026_09_01_000014_create_disk_layout_advisories_table.php:16 (`script_path`), app/Models/DiskLayoutAdvisory.php:19,34, database/factories/DiskLayoutAdvisoryFactory.php:27,42 · evidence: `script_path` is nullable, is in the model's `#[Fillable]` and is set by the factory (both to `null` and to a real-looking path), but nothing reads it: the only other occurrences in the repo are the migration and the model docblock. The live UI and services use `script_content` / `host_script_content` / `guest_script_content` (`resources/views/pages/servers/⚡show.blade.php`, `app/Services/…`) — the actual advisor output is stored in a *content* column, not a path · impact: A vestigial column (and matching fillable + factory noise) left over from a path-based draft of the advisor; it suggests the generator writes scripts to disk, which it does not · proposed fix: Drop `script_path` (and remove it from fillable and the factory) in a follow-up migration · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-03-08 · bucket IDEA · category: write-only columns · location: database/migrations/2026_09_16_020416_create_audit_logs_table.php:15-16 (`resource_type`, `resource_id`), app/Services/AuditLogger.php:34-35 (writer) · evidence: `AuditLogger::record()` persists `resource_type` and `resource_id` on every entry, but no production code reads either. The audit-log page renders only `action`, `resource_label`, `result` and `created_at` and filters only by action/result/user/date (`resources/views/pages/settings/⚡audit-log.blade.php:47,51,194-207`); the sole references to `resource_type`/`resource_id` outside the writer are `app/Models/AuditLog.php` fillable/docblock and tests. `resource_label` — not `resource_type`/`resource_id` — is the field actually shown · impact: Two audit columns written but never consumed (no filtering, linking or display). Unlike `resource_label`, they are the machine-readable half of the reference, so the data that would support "show me every action on this server" is captured but unreachable · proposed fix: Use `resource_type`/`resource_id` for an audit-log filter/target link, or stop writing them; if kept deliberately as provenance, note that nothing consumes them yet · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-03-09 · bucket IDEA · category: write-only provenance FK + dead relation · location: database/migrations/2026_09_01_000008_create_backup_plan_items_table.php:15 (`classification_id`), app/Services/BackupPlanBuilder.php:291 (writer), app/Models/BackupPlanItem.php:44 (`classification()` relation) · evidence: `BackupPlanBuilder` sets `classification_id` on every plan item, and `BackupPlanItem` declares a `classification()` `BelongsTo` relation (app/Models/BackupPlanItem.php:44), but neither is read: there is no `->classification` / `with('classification')` / `load('classification')` call site anywhere in `app/ resources/ tests/`, and `classification_id` appears outside the writer only in tests and the model's fillable/docblock. The FK does carry `->constrained()->nullOnDelete()`, so it still enforces a cascade on classification deletion · impact: Plan items store which classification produced their policy, but the provenance is never shown to the user and the accessor relation is dead — a reader cannot tell why a given item was included. The `nullOnDelete` cascade is the only functional effect today · proposed fix: Either surface the source classification on the plan view (making the relation live and the provenance useful), or drop the unused relation and, if the cascade is not needed, the column · size: M · depends-on: none · confidence: VERIFIED

---

## Referenced prior findings (not re-reported)

- **Config/`.env`/dependency sweep over the event-dispatch and classification layers** — AUD-01's method item 8 covered the *top-level* keys of `config/{alerts,backup,restore,ssh,verification,classification_rules}.php`; AUD-01/02 covered the corresponding code. The nested `alerts.disk_usage.min_contributors` key (AUD-03-01) is the only nested dead key found and is reported here because AUD-01's sweep did not descend into nested keys.
- **`reason` field in `config/classification_rules.php`** — already known (AUD-01 "Referenced prior findings"; `docs/build-order/phase-16-post-audit-improvements.md:177-179`). The `classification_rules` table itself was already dropped by `database/migrations/2026_10_02_000001_drop_classification_rules_table.php`, and the `ClassificationRule` model/factory are absent (AUD-01). No action; not re-reported.
- **Framework-scaffold `config/services.php` (postmark/resend/ses/slack) and `config/*.php` defaults** — deliberately **not** reported. Although no `app/` code reads them, the keys are consumed by third-party code that is part of the framework/mailer stack: `Illuminate\Mail\MailManager` reads `services.ses`, `services.resend` and `services.postmark` (vendor/laravel/framework/src/Illuminate/Mail/MailManager.php:260,282,323,397-398). They are framework scaffolding, not project config, so they are outside "keys nothing reads".
- **Framework tables/columns (`jobs`, `failed_jobs`, `password_reset_tokens`, `sessions`, `cache`, `job_batches`, `passkeys`, Fortify `two_factor_*`)** — the `payload`, `attempts`, `failed_jobs`, `two_factor_*`, `last_used_at` and similar columns surfaced by the DB sweep all belong to framework/package migrations and are read by their packages; excluded.

---

## Bucket-count summary

**MUST-FIX: 0 · SHOULD-FIX: 4 · IDEA: 5.** No MUST-FIX findings — nothing here
causes data loss, false recoverability, an invariant violation, a security gap, or
false assurance; every item is unused or write-only surface with no correctness
impact. The four SHOULD-FIX items are unambiguous, no-downside removals or
one-line corrections: the unread nested config key `alerts.disk_usage.min_contributors`
(AUD-03-01), the consumerless `.env.example` variable `VITE_APP_NAME` (AUD-03-02),
the unused `chokidar` devDependency that Vite 8 no longer needs (AUD-03-03), and the
write-only `alerts.context` payload whose "named-cause" data the alerts UI never
renders (AUD-03-04). The five IDEA items need a judgement call rather than a
mechanical delete: the production `laravel/chisel` dependency whose documented CI
code-stripping script does not exist (AUD-03-05); the Windows-only `concurrently`
fallback that the Linux/multiplex path never reaches (AUD-03-06); the vestigial
`disk_layout_advisories.script_path` column (AUD-03-07); the unread
`audit_logs.resource_type`/`resource_id` provenance columns (AUD-03-08); and the
write-only `backup_plan_items.classification_id` plus its unused `classification()`
relation (AUD-03-09). The `reason` config field, the dropped `classification_rules`
table, and the framework/service scaffold config (`config/services.php`, `jobs`,
`sessions`, etc.) are referenced, not re-reported. Every other config key, `.env`
entry, `composer.json` / `package.json` dependency, domain table and column checked
in this sweep is actively consumed.
