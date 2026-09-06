---
paths:
  - 'tests/Feature/Servers*Test.php'
---

# Feature

## Executor mocks in fixtures need disconnectAll, toast asserts use dataset/slots keys
Every Mockery mock of ServerExecutor in these feature tests must stub disconnectAll() too: AppServiceProvider's terminating listener calls app(SshServerExecutor::class)->disconnectAll(), and an unstubbed method throws. When asserting Flux::toast dispatch, use assertDispatched('toast-show', callback) and read $params['dataset']['variant'] and $params['slots']['text'] — the associative keys, NOT numeric indexes (dispatch splats an assoc array, so params arrive keyed).
