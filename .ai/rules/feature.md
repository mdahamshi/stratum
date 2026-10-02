---
paths:
  - 'tests/Feature/Servers*Test.php'
  - 'tests/Feature/**'
---

# Feature

## Server add/re-scan tests run on QUEUE_CONNECTION=sync — Queue::fake() or the job runs inline
phpunit's `QUEUE_CONNECTION=sync` means a dispatched ServerDiscoveryJob executes inline the moment a create/reScan test calls `save()`/`reScan()` — that would hit the real (mocked) probe + discovery paths mid-request. Any test that triggers an async scan must call `Queue::fake()` first, then assert with `Queue::assertPushed(ServerDiscoveryJob::class, fn ($job) => $job->server->is($server))`, and assert the row's `connection_status` is `CONNECTING`. Guard/no-op behaviors (reScan while already scanning, FAILED retry via retryScan) assert `Queue::assertNothingPushed()`. The pre-save connectivity check stays synchronous: exactly ONE `'true'` executor round trip per saved server (assert via a captured `$executed` array).

## Executor mocks in fixtures need disconnectAll, toast asserts use dataset/slots keys
Every Mockery mock of ServerExecutor in these feature tests must stub disconnectAll() too: AppServiceProvider's terminating listener calls app(SshServerExecutor::class)->disconnectAll(), and an unstubbed method throws. When asserting Flux::toast dispatch, use assertDispatched('toast-show', callback) and read $params['dataset']['variant'] and $params['slots']['text'] — the associative keys, NOT numeric indexes (dispatch splats an assoc array, so params arrive keyed).

## Mockery mocks are STRICT — stub every method the exercised path calls
A Mockery mock fails on any unstubbed method the code under test actually invokes, not only the
ones you asserted on: it throws `BadMethodCallException`, or fails an exact count expectation
("should be called 1 times but called 0"). These feature tests repeatedly paid for this — the
`ServerExecutor::disconnectAll()` terminating-listener stub above, a stubbed `ClassificationRunner`
missing `run()`/`build()`, and `StorageMeasurementCollector::collect()` failing because the test
expected the factory-created `Server` instance while the job passed a DB-fresh one. Stub the full
call surface of the path under test, and match object arguments with `Mockery::on(fn ($s) => $s->id === $server->id)`
(or `->is($server)`), never a bare identical-instance expectation.

## Livewire Testable actingAs() is not chainable
In Livewire 4 (Livewire\Features\SupportTesting\Testable), `Livewire::test(...)->actingAs($user)` returns null — the chain breaks with "Call to a member function set() on null". Set auth on the test case first with `$this->actingAs($user);` then call `Livewire::test(...)`; the component sees the authenticated user. Same pattern already used in tests/Feature/Settings/SecurityTest.php.

## Page SFC filters don't hydrate from GET query params — test via Livewire::test()->set()
Livewire page single-file components (resources/views/pages/**) do NOT populate public properties from URL query string on initial HTTP GET unless the property has #[Url]. So `$this->get(route(...))` with `?tier=unknown` won't filter. In feature tests, drive filters with `Livewire::test('pages::foo')->set('property', 'value')` + assertions. (Component name = `pages::` + path minus ⚡prefix/ext, e.g. pages::classifications.index.)

## Livewire action auth/validation assertions: assertHasErrors for ValidationException, assertForbidden for AuthorizationException
A `ValidationException` thrown inside a Livewire action is caught by SupportValidation::exception() and folded into the component's error bag — it never propagates. Assert it with `Livewire::test('pages::…')->call('action', …)->assertHasErrors(['field'])`, never `expect(fn() => …)->toThrow(ValidationException::class)`. Conversely, `AuthorizationException` from `$this->authorize()` in an action DOES surface as a forbidden HTTP response, and `->assertForbidden()` on a Livewire::test() works (Testable.__call forwards to the underlying TestResponse; SubsequentRender keeps the non-OK response state).

## Application factory's backup=daily label fires step-1 EXPLICIT — use empty labels to test step 2 through the engine
Application::factory()->create() ships metadata.labels.backup=daily, which makes ExplicitMetadataMatcher fire step 1 as "EXPLICIT via docker label: daily" and SHADOW any step-2 (UserClassificationCorrection) re-match assertion. When a test must reach the step-2 correction path through the real ClassificationEngine, create the app with 'metadata' => ['labels' => []]. Same factory-default trip applies to any engine/full-resolution test that expects a non-metadata source to win.

## Tests that drive a poll loop must shrink the intervals — never wait in real time
`ResticWrapper::pollContainer` and `RestoreTestRunner::pollHealth` wait on real wall-clock, and
`backup.poll_interval_ms` defaults to 5000 — two polls × two iterations is ~20s per test, so a
filtered run exceeds the 120s single-command cap and looks hung (str-051). Override the
intervals in `beforeEach`, precedent `RestoreRunnerTest`:
`config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 1])` (plus
`verification.poll_interval_ms` / `verification.health_check_timeout_seconds` where relevant).
Never `sleep`/`usleep` in a test; make a timeout real only in the single test that asserts it,
  and keep the rest instant. A test that asserts REAPING pins
  `backup.reap_threshold_seconds` (its own knob, null → follows `backup.max_run_seconds`) — never
  `backup.max_run_seconds` alone, which only proves the tracking default. Straddle the two
  (threshold 2s, budget 10s, stale row 5s) so the test fails if either consumer drifts onto the
  other's knob; a low reap threshold no longer starves the live run's poll loop, so the budget can
  stay generous and the `docker kill` flake stays gone.

## Never run the big feature test files inline — filter or use the gates deck
`tests/Feature/BackupRunnerTest.php` and `tests/Feature/PlanFinalizationScreenTest.php`
(each ~1.5–7k lines, dozens of poll-loop tests) exceed the 120s single-command cap when
run as whole files — the command dies mid-run with no output and looks like a hang
(str-171 burned 4 worker rounds this way). Run them with `--filter='<single regex>'`
for the tests you touched, or verify via the detached gates deck. Never chain two big
files in one inline pest invocation.

## Top-level functions in test files are global to the pest process — reuse, never redeclare
A `function createUserWithKey()` declared at the top level of one feature test file is visible
to the whole suite run, not scoped to its file: declaring the same name in a sibling file is a
PHP fatal at suite load (`Cannot redeclare function … (previously declared in …)` — str-076
declared it in both `tests/Feature/ServersCreateTest.php` and
`tests/Feature/ServersEditTest.php`). Before adding a
top-level helper, grep the sibling test files and reuse an existing declaration
(`createUserWithKey()` lives in `tests/Feature/ServersCreateTest.php`); only declare a helper
where no declaration exists. Remember the cross-file dependency at the call site is real —
rename/remove a shared helper only by touching every file that uses it.
