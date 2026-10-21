# Shareable Stratum Reports — alpha plan

Generate a trustworthy, branded report from actual Stratum backup and recovery
results, and share it outside the installation. This document is the planning
record for the alpha: decisions, schema proposal, payload contract, and the
section map. Work proceeds one section per session; each session's master specs
its section into a `foreman task-add` (umbrella `shareable-reports`) and runs it
only on an explicit user instruction.

## Settled decisions (grilling round, 2026-10-20)

1. **Scope: one report = one server.** All sources (RecoveryScore, plans,
   backup runs, verification runs) are server-scoped. An all-servers aggregate
   stays possible later without rework.
2. **Public share links are deferred.** Alpha = authenticated preview + exports
   (HTML / JSON / Markdown). Section D below is built only on explicit user
   green light.
3. **Snapshot = structured sanitized JSON payload** stored on the report row.
   Every artifact (preview page, HTML export, JSON export, Markdown summary,
   future share page) renders from the payload, never from live queries.
4. **Sanitization is allowlist-structural.** The snapshot builder copies only
   explicitly mapped fields into the payload. Raw model attributes, `results`
   blobs, and error tails never pass through. Unmapped = nonexistent.
5. **Process:** this doc holds the map; foreman holds one runnable section at a
   time, added when its session starts.

## What exists to reuse (recon, 2026-10-20)

- `RecoveryScore` model (`recovery_scores` table): six component scores,
  `staleness_capped`, `unknown_data_penalty`, `total`, `calculated_at`,
  optional `verification_run_id`. Rendered on `servers/{server}/verification`
  via `<x-recovery-score-card>`.
- `RecoveryScoreCalculator` — component scoring + `latestCompletedBackup()` /
  `latestCompletedVerificationRun()` helpers (task-014).
- `VerificationRun` (restore-test + integrity kinds, PASSED/FAILED),
  `Restore` (component columns for RTO basis), `Backup` (restic summary stats
  parsed from real JSON keys, task-001; dump-loadable check, task-002).
- Latest finalized plan per server: `BackupPlan::latestFinalizedFor(Server)`
  (task-066); plan items carry live `classification_id` (task-119).
- Authorization: `OwnsViaServer` policy trait (task-075); server-nested
  Livewire routes under `pages::servers.*`.
- House copy-button pattern (task-130/131) for the Markdown copy action.
- No `Report*` naming collision anywhere. No version constant exists yet.

## Proposed schema changes (review before section A runs)

New table `reports` (model `App\Models\Report`, policy `ReportPolicy` via
`OwnsViaServer`), migration style matching existing `create_*_table` files:

```php
Schema::create('reports', function (Blueprint $table) {
    $table->id();
    $table->foreignId('server_id')->constrained()->cascadeOnDelete();
    $table->jsonb('payload');                       // frozen sanitized snapshot
    $table->unsignedSmallInteger('payload_schema_version')->default(1);
    $table->string('stratum_version')->nullable();  // config('stratum.version') at build time; omitted when unset
    $table->timestamps();
    // index: reports_server_id_created_at_index
});
```

- `created_at` is the labeled report generation time; no duplicate
  `generated_at` column.
- One new config file `config/stratum.php` with `'version' => null` (fill when
  a release constant exists) and `'attribution_url'` (attribution link
  rendered when non-empty; defaulted to `https://stratum.io` by the 2026-10-21
  polish round, task-190, env-overridable per deployment). Both read at build
  time only.
- Section D (deferred) would add `report_share_links`: `id`, `report_id`
  (cascade), `token` (40+ char high-entropy, unique), `revoked_at` nullable,
  `expires_at` nullable, `timestamps`. Not built in alpha.

No existing table is modified.

## Payload contract (v1)

`payload` is a versioned JSON document the builder produces in one read-only
pass over persisted rows. It embeds the measured values (not ids, not queries)
so it can never drift when later runs land. Shape:

```
{
  "score": { total, components: {backup, db_dump, persistent_volumes,
             derived_excluded, restore_safety, verified_restore},
             staleness_capped, unknown_data_penalty } | omitted
             (omitted entirely when no RecoveryScore row exists —
              a missing score is never rendered as 0),
  "latest_backup":       { status, finished_at } | omitted,
  "db_dump":             { status: verified|failed } | omitted
                         (derived from the frozen score row's
                          db_dump_integrity_score: null → omit,
                          0 → failed, 20 → verified — the calculator's
                          closed return domain; never re-measured here),
  "coverage":            { persistent, derived, unresolved } counts, no names,
  "derived_exclusion":   { count, nature: DERIVED } | omitted,
  "latest_restore_test": { status, finished_at, rto_seconds? } | omitted
                         (rto_seconds present only when the measured
                          rto_seconds column is non-null),
  "limitations":         [ mapped strings: staleness_cap, cadence,
                           no_restore_test, … ],
  "storage":             { backup_bytes?, transfer_bytes? }
                         — from the manifest snapshot keys bytes_added /
                           total_bytes only; no duration field exists in
                           the wire shape,
}
```

Mapping rules:

- Every field names its persisted source (exact column names pinned by section
  A's tests against the live models).
- "Unavailable" = key omitted (or explicit `null` where the distinction
  matters: a count of zero vs. not measured). Never invented, never defaulted
  to a plausible number.
- Identifying data is excluded by construction: no hostnames, IPs, filesystem
  paths, repository URLs, bucket names, database names, container or volume
  names, SSH users, destination names, raw `results` payloads, or error tails
  (even scrubbed ones). Coverage is counts only.
- Timestamps ISO-8601. No raw logs, no manifests.

Sanitizer guarantee, tested: the builder's output key set equals the allowlist
exactly (a strict key-set assertion catches accidental additions).

## Hard requirements (apply to every section)

- Rendering is separate from data preparation: renderers read only the frozen
  `payload` (+ row columns), never live domain queries.
- Generating or exporting a report triggers no backup, restore, verification,
  or any remote command — builder and exporters perform zero `ServerExecutor`
  calls and dispatch zero jobs. Tested in section A.
- Sharing is an explicit user action; generation and export are audit-logged
  (`AuditLog`, consistent with existing conventions).
- Exported HTML is self-contained: inline CSS, no external asset or network
  reference, usable offline.
- Alpha builds no hosted service, no auto-publication, no public endpoints.

## Section map (one per session, in order)

**A — Snapshot core** `blocked_by: —` — **LANDED 2026-10-20 (task-185, 2 runs)**
Migration + `config/stratum.php` + `App\Models\Report` + `ReportPolicy` +
`App\Services\Reports\ReportSnapshotBuilder` (allowlist payload builder).
Tests: allowlist key-set contract; unavailable metrics omitted; snapshot
consistency (a later backup + score recalculation leaves an existing report's
payload byte-identical); no remote execution / jobs dispatched; authorization
policy; `stratum_version` omitted when unset. Tests: none
`--tests`-exempt — this is a behavior task; name a Pest file
`tests/Feature/Reports/ReportSnapshotBuilderTest.php` (plus a migration/schema
assert where convention dictates). Routing: `tdd`.

**B — Preview page** `blocked_by: A`
Livewire page `servers/{server}/reports/{report}` (`pages::servers.report`),
rendering the exact payload. Authorization: owner-only via policy; foreign
ids 404. Locked 2026-10-20 (grilling rounds 1–3, user-ratified):
- "Generate report" on the verification page's score card — synchronous
  `ReportSnapshotBuilder::build()`, audit-logged, redirect to the new report.
- Verification page shows the LATEST report only (single read-only link with
  a generated-at label); no list, no pagination; older reports are
  direct-URL only.
- Preview header: server name + generated-at + `stratum_version` when set;
  body renders the frozen payload only.
- Unavailable markers: omitted score → "No score yet"; other omitted keys →
  "Not measured". Never a 0, never a blank.
- Delete on the preview page: plain confirm modal (no consent checkbox — the
  artifact is regenerable), inline Volt action (delete + audit-log + redirect
  to the verification page), no deleter service.
- ReportFactory default payload becomes contract-valid with `score` omitted.
Tests: `tests/Feature/Reports/ReportPreviewPageTest.php` — authorization,
measured values render, unavailable markers render, generate action
(audit-logged, redirect, no side effects), delete flow (auth, audit),
latest-report link.

**C — Exports** `blocked_by: B` — **LANDED 2026-10-20 (task-187, 4 runs; commit 6de780c)**
Three renderers over the same payload: self-contained HTML download (inline
CSS, offline-usable), sanitized JSON download (payload + metadata), copyable
Markdown summary via the house copy-button pattern. Export actions audit-logged.
Tests: `tests/Feature/Reports/ReportExportsTest.php` — no sensitive fields in
either export (reuse the key-set contract), HTML self-containment (no external
references), Markdown shape, export from a stale snapshot never re-queries
domain state.

**D — Public share links** `blocked_by: C — DO NOT BUILD until the user
green-lights it.`
`report_share_links` table (schema above), token generation + revocation UI,
public route serving a render of the frozen payload only. Tests: revocation,
token entropy/uniqueness, guests get only the snapshot, no authorization
bypass for underlying resources, rate limiting.

**UI redesign — LANDED 2026-10-21 (task-188 + task-189; commits 1e255e4 / d48c14e)**
User-ratified editorial redesign of the preview page and both presentation
exports: focal recovery status with four evidence states (Restore verified /
Not yet verified / Verification failed / No score yet), plain-language coverage
copy, `--color-report-blue-*` tokens scoped to report surfaces, `@media print`
rules (preview via app.css, export via inline stylesheet), attribution footer
(omitted while `attribution_url` is empty). Payload contract (v1) unchanged;
JSON export unchanged; Section D untouched.

## Open items for the user (non-blocking for A)

- Attribution link target: `config/stratum.php` `attribution_url` landed in
  section A with an empty default (link omitted when empty); a public URL is
  still to be chosen.
- Whether section D is ever built — say the word; the plan stands without it.
