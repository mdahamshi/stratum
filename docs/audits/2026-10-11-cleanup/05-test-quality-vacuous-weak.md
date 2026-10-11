## Method and searches

Scope: **test quality** — the `tests/` tree (Pest). Hunted for tests with no real
assertion, tests asserting only on a mock, tests that mock the unit under test,
tautological tests (assert the input back), tests whose name promises more than the
body checks, skipped / `->todo` / risky tests, duplicate coverage (two tests, one
behaviour), brittle-on-incidental-detail assertions, and helper functions redeclared
across test files.

Read-only: this slice names defects and (for suspects) mutation-proves them; it fixes
nothing. `bin/ci/test-postgres.sh` was used only to run individual tests, never to
change them. The **Mutation proofs** section records the red-state runs; the working
tree was reverted before this report was written (`git status --porcelain` clean).

Dedupe: `.scratch/test-audit-2026-10-08.md` (task-006) bucketed the whole suite — 160
files, 6 duplicate, 4 weak, 0 obsolete, 0 wrong. Those findings are **referenced, not
re-reported**; everything below is new. Also consulted and not re-reported:
`docs/build-order/phase-16-post-audit-improvements.md`, `.scratch/phase-14a-findings.md`,
`.scratch/phase-14b-findings.md`, `.scratch/phase-14c-findings.md`,
`docs/build-order/phase-17-engineering-review-remediation.md`,
`docs/build-order/phase-18-backup-pipeline-review.md` and
`docs/reviews/backup-pipeline-review-2026-10-03.md`.

Searches run (all against `tests/`, plus the two `resources/` files a suspect renders):

1. **No-assertion sweep** — AST-body scan of every `test(` / `it(` block for any
   `expect(` / `assert*` / `$this->assert*` token, flagging bodies that contain none.
2. **Assertion-only-on-a-mock sweep** — `->shouldReceive(`, `->shouldNotReceive(`,
   `->expects(` bodies cross-checked for a non-mock `expect(...)`/`assert*`.
3. **Mock-the-unit-under-test sweep** — `Mockery::mock(` / `->mock(` / `partialMock` /
   `Mockery::spy`; each mocked type compared against the test's subject class.
4. **Tautology sweep** — `expect(true)`, `assertTrue(true)`, `assertNull(null)`,
   `toBeTrue()` (bare), `addToAssertionCount(`, `markTestIncomplete`,
   `expect(config(...))` compared against `config(...)`.
5. **Name-vs-body sweep** — test names containing `never appears` / `cannot see` /
   `does not` / `never` cross-checked against the assertion really made.
6. **Duplicate-body sweep** — normalised (whitespace-collapsed) body of every
   `test(`/`it(` block hashed; identical hashes across files reported.
7. **Duplicate-filename sweep** — `basename` of all `*Test.php` files, `uniq -d`.
8. **Helper-redeclaration sweep** — every top-level `function name(` across `tests/`,
   names `uniq -d` (also a tokenizer depth-0 pass to reject false positives from
   methods).
9. **Skipped / todo / risky sweep** — `->skip(`, `->todo(`, `->group(`, `markTest*`.

Results of the negative searches (nothing to report, recorded so the gaps are not
re-audited):

- **No vacuous test found.** Every test body carries at least one real assertion or a
  Mockery expectation; the only no-`expect()` bodies use `addToAssertionCount(1)`
  (AUD-05-04) and those do real work via `->once()` expectations.
- **No test mocks its own unit under test.** All `Mockery::mock(...)` targets are
  collaborators — `ServerExecutor`, `SshConnection`, `BackupRunner`, `MetricsCollector`,
  `RestoreTreeSweeper` — never the class named by the test.
- **No true helper *redeclaration*.** The global-`function` and depth-0 scans returned
  empty; `skipUnlessFortifyHas()` is a `TestCase` method (`tests/TestCase.php:26`), not a
  duplicated global function.
- **No skipped/todo items are NEW.** The one `->skip` (`BackupSchedulingE2ETest.php:271`)
  and the two `->todo` (`BackupRetentionRestoreScoreE2ETest.php:193,311`) are the
  intentional Tier-A proofs for **B2E-4**, **P2-18**, **P2-19**, all tracked and
  STILL-OPEN in `docs/reviews/backup-pipeline-review-2026-10-03.md:59-61,216-217,764`.

---

### ID AUD-05-01 · bucket SHOULD-FIX · category: duplicate coverage (whole file)

· location: `tests/Unit/PlanDiffServiceTest.php:1-497` and
`tests/Feature/PlanDiffServiceTest.php:1-417`

· evidence: the two files are two copies of one test suite. All **12** `test(` blocks
present in the Feature file are **byte-identical** (whitespace-normalised) to the first
12 in the Unit file — same names, same bodies — confirmed by a normalised-body hash sweep
and by `diff` of `Unit` lines 16-417 against `Feature` lines 13-418 (no differences). The
Unit file adds **3** further tests (`:423`, `:458`, `:474`) that the Feature file lacks;
apart from those, `Feature` is a strict subset. Both files declare the same `beforeEach`
and both are DB-backed: `Unit` via `uses(TestCase::class, RefreshDatabase::class)` (`:14`),
`Feature` via the global `tests/Pest.php` binding. Only file-name and the 3 extras differ
(dup-filename sweep: `PlanDiffServiceTest.php` is the **only** duplicated basename in the
suite).

· impact: the same `PlanDiffService::diff()` / `unknownPileOverTime()` contract is proven
twice on every run (12 redundant DB-booted tests); a change to the expected diff shape
must be edited in two files, and the next person to "fix" one copy will silently leave the
other asserting stale behaviour. The prior audit missed this because it scored each file in
isolation (`.scratch/test-audit-2026-10-08.md:284` and `:376` both read
"Not suspicious").

· proposed fix: keep one file — move `Feature`'s 12 tests plus `Unit`'s 3 extras into a
single `tests/Feature/PlanDiffServiceTest.php` (it is DB-backed), delete
`tests/Unit/PlanDiffServiceTest.php`.

· size: M · depends-on: none · confidence: VERIFIED

---

### ID AUD-05-02 · bucket SHOULD-FIX · category: weak — name promises more than the body checks

· location: `tests/Feature/AlertsIndexPageTest.php:212-238`

· evidence: the test is named *"the list user-scoped so another user's servers and
alerts never appear"* and seeds an alert with a distinctive message (`Owner alert`,
`:222`), but its only assertion is `->assertDontSee('Owner Server')` (`:237`). It never
asserts the alert message is absent, so half of what the name claims is unverified. The
sibling test at `:68` (`a user cannot see another user server alerts`) covers the **same
behaviour** and asserts **both** `assertDontSee('Owner Server')` **and**
`assertDontSee('Secret alert')` (`:78-79`). The body at `:212-238` also still carries
leftover exploratory comments (`// Let's test user cannot access server they don't own`).

· impact: false assurance on a tenancy/authorization boundary — a regression that leaked
the *alert* of another user's server while still hiding the server name would leave this
test green, and it duplicates a test that would catch it. Should have asserted the seeded
alert message (`assertDontSee('Owner alert')`).

· proposed fix: delete the redundant `:212` test (the `:68` test already covers
server + alert scoping), or add `->assertDontSee('Owner alert')` and a `403` assertion if
a distinct case was intended.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-05-03 · bucket IDEA · category: brittle-on-incidental-detail

· location: `tests/Feature/SparklineComponentTest.php:18` (assertion inside the
`it('single-point series renders placeholder div')` test at `:15`)

· evidence: the test pins the placeholder `<div>`'s **exact Tailwind class string**:
`expect($html)->toContain('w-full h-full flex items-center justify-center text-zinc-400 dark:text-zinc-500 text-xs')`.
That literal is copied from `resources/views/components/sparkline.blade.php:22`. A
behaviour-preserving restyle — reordering the classes to
`flex w-full h-full items-center ...` (same computed layout) — turns the test red, proven
by mutation (see **Mutation proofs**), while the component renders identically.

· impact: the assertion guards CSS authoring order, not the component's contract (a
single-point series renders a placeholder and no `<polyline>`). Any future restyle breaks
a test that proves nothing about the behaviour; the distraction deters the exact tidy-up
the audit is proposing.

· proposed fix: assert the observable contract — e.g.
`expect($html)->toContain('<div')->not->toContain('<polyline')` (or `toContain('text-xs')`
for the placeholder marker) — instead of the full class list.

· size: S · depends-on: none · confidence: VERIFIED (mutation-proven)

---

### ID AUD-05-04 · bucket IDEA · category: tautological assertion used to silence the risky-test heuristic

· location: `tests/Unit/SshServerExecutorTest.php:353,385,420,454` (tests declared at
`:326,356,388,423`) and `tests/Feature/Restore/SweepRestoreTreesJobTest.php:36,70`

· evidence: six tests carry a literal no-op assertion whose only effect is to make
PHPUnit count the test as "asserted": four `expect(true)->toBeTrue();` in
`SshServerExecutorTest` and two `$this->addToAssertionCount(1);` in
`SweepRestoreTreesJobTest`. Each test's real verification is a Mockery expectation
(`->once()` / `->twice()` / `->times(2)`, asserted at `Mockery::close()`); the tautology
asserts nothing about behaviour. `expect(config(...))`-vs-`config(...)` and
`assertTrue(true)`/`assertNull(null)` were swept and found nowhere else.

· impact: low — the tests are not vacuous (the mock expectations are load-bearing; a
production mutation that changes call counts or throws goes red). But the pattern hides
that PHPUnit does not count Mockery expectations toward the assertion total, and it invites
"add `expect(true)` to get green" as a fix. `SweepRestoreTreesJobTest` at least documents
its mutation in a file-level docblock (`:10-13`).

· proposed fix: replace each placeholder with a real assertion about the observable
outcome (e.g. the returned value / log context) or `Mockery::close()`-style explicit
expectation counting, rather than a tautology.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-05-05 · bucket IDEA · category: helper duplicated across test files

· location: `tests/Feature/Jobs/RecordDailyMetricsJobTest.php:23-26` and
`tests/Feature/Measurements/CollectStorageMeasurementsJobTest.php:14-17`

· evidence: two top-level helper functions with **byte-identical bodies** under different
names:

```php
function metricsServerMatches(Server $expected): Closure   // RecordDailyMetricsJobTest.php:23
{
    return fn (Server $actual): bool => $actual->id === $expected->id;
}
function serverMatches(Server $expected): Closure          // CollectStorageMeasurementsJobTest.php:14
{
    return fn (Server $actual): bool => $actual->id === $expected->id;
}
```

· impact: a shared Mockery matcher copied per file; a change to server-identity matching
(e.g. also comparing the owning user) must be made twice or the two job tests start
matching servers by different rules. The name divergence (`metrics*` vs bare
`serverMatches`) makes the copy non-obvious to a search.

· impact note: matches the pattern already flagged as redundancy in
`.scratch/test-audit-2026-10-08.md` (duplicate bucket), but this specific helper pair is
not among the six it named.

· proposed fix: hoist one `serverMatches(Server): Closure` into a shared test support
file (e.g. `tests/Pest.php` helpers or `tests/Support/`) and import it in both suites.

· size: S · depends-on: none · confidence: VERIFIED

---

### ID AUD-05-06 · bucket IDEA · category: duplicate coverage (identical guest-redirect test)

· location: `tests/Feature/BackupPlanReviewScreenTest.php:23` and
`tests/Feature/PlanDiffViewTest.php:21`

· evidence: the test `guests are redirected to login when visiting backup plans` is
**byte-identical** (whitespace-normalised) in both files — the only cross-file duplicate
body the sweep found besides the PlanDiff pair (AUD-05-01).

· impact: trivial (guest-redirect tests are cheap and idiomatic as per-page smoke
tests), but the two files assert the *same* route/key behaviour under two different
page-test umbrellas; one is redundant.

· proposed fix: keep the guest-redirect assertion in one of the two page tests (or a
shared `requires-auth` data provider) and drop the copy.

· size: S · depends-on: none · confidence: VERIFIED

---

## Mutation proofs

Two suspects were mutation-proven in this worktree; both mutations were reverted and
`git status --porcelain` was clean afterwards.

1. **`SweepRestoreTreesJobTest` is NOT vacuous** (falsifies a weak-test suspicion;
   supports AUD-05-04's "low severity" framing). Added `throw $e;` to the catch in
   `app/Jobs/SweepRestoreTreesJob.php` (the docblock at `tests/Feature/Restore/SweepRestoreTreesJobTest.php:10-13`
   predicts exactly this). Result: both tests in
   `tests/Feature/Restore/SweepRestoreTreesJobTest.php` ran **red** — `errors: 2`, message
   `ssh: connection refused`. Reverted; both green again. The `->once()` mock
   expectations, not the `addToAssertionCount(1)`, are what fail.

2. **`SparklineComponentTest` single-point test is brittle** (AUD-05-03). Changed the
   placeholder div's class order in `resources/views/components/sparkline.blade.php:22`
   from `w-full h-full flex ...` to `flex w-full h-full ...` — a layout-preserving
   restyle. Result: `tests/Feature/SparklineComponentTest.php` went **red** (1 failed / 3,
   failure at `:18`), the other two tests stayed green. Reverted; all 3 pass.

---

## Bucket-count summary

**MUST-FIX: 0** — no vacuous test, no mock-of-unit-under-test, and no skipped/todo item
is new or un-tracked; the skipped/TODO suite (B2E-4, P2-18, P2-19) is all documented and
STILL-OPEN in `docs/reviews/backup-pipeline-review-2026-10-03.md`. **SHOULD-FIX: 2** —
`tests/Unit/PlanDiffServiceTest.php` is a whole-file duplicate of 12 tests in
`tests/Feature/PlanDiffServiceTest.php` (AUD-05-01), and `AlertsIndexPageTest.php:212`
asserts less than its name and duplicates the stronger `:68` test on the tenancy boundary
(AUD-05-02). **IDEA: 4** — the Sparkline placeholder pins an exact Tailwind class string
(AUD-05-03, mutation-proven); six placeholder tautologies (`expect(true)->toBeTrue()` /
`addToAssertionCount(1)`) that only silence the risky-test heuristic (AUD-05-04); a
duplicated `serverMatches` helper lambda across two job tests (AUD-05-05); and one
duplicated guest-redirect test across two page tests (AUD-05-06). No MUST-FIX: the two
mutation proofs show the suite's suspects are falsifiable, not false-assurance on a
critical path. Deliberately **not** reported: the 6 duplicate / 4 weak tests already
bucketed by `.scratch/test-audit-2026-10-08.md`; the B2E-4 `->skip`, P2-18/P2-19 `->todo`
(tracked); and `tests/Unit/PestBootstrapTest.php` (tests the `bindProbeTester()` helper —
called out here as noticed, but it verifies a container binding the authz probe depends
on, so it is not a quality defect).
