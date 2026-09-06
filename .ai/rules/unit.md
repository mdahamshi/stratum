---
paths:
  - tests/Unit/SshConnectionTest.php
---

# Unit

## Mocked SSH2 in SshConnectionTest needs an isTimeout() stub
Mockery mocks of SSH2 are STRICT here: any SSH2 method you don't stub throws BadMethodCallException. Since SshConnection::exec() now calls isTimeout() after every command, the success-path tests ('assembles CommandResult fields...', 'preserves non-zero exit codes') MUST stub `isTimeout()->andReturnFalse()`. The silent-internal-timeout test stubs it true and expects app TimeoutException 'SSH command timed out: <cmd>'.
