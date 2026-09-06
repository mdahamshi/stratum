---
paths:
  - 'tests/Feature/Servers*Test.php'
  - 'tests/Feature/**'
---

# Feature

## Executor mocks in fixtures need disconnectAll, toast asserts use dataset/slots keys
Every Mockery mock of ServerExecutor in these feature tests must stub disconnectAll() too: AppServiceProvider's terminating listener calls app(SshServerExecutor::class)->disconnectAll(), and an unstubbed method throws. When asserting Flux::toast dispatch, use assertDispatched('toast-show', callback) and read $params['dataset']['variant'] and $params['slots']['text'] — the associative keys, NOT numeric indexes (dispatch splats an assoc array, so params arrive keyed).

## Livewire Testable actingAs() is not chainable
In Livewire 4 (Livewire\Features\SupportTesting\Testable), `Livewire::test(...)->actingAs($user)` returns null — the chain breaks with "Call to a member function set() on null". Set auth on the test case first with `$this->actingAs($user);` then call `Livewire::test(...)`; the component sees the authenticated user. Same pattern already used in tests/Feature/Settings/SecurityTest.php.
