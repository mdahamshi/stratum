---
paths:
  - app/Contracts/ServerExecutor.php
---

# Contracts

## New executor needs: prefer interface extension over concrete type-hint
When a new consumer needs something from ServerExecutor beyond bare execute(), default to "does this belong on the interface?" before type-hinting the concrete SshServerExecutor. The whole point of the abstraction is that calling code never binds to SSH/agent specifics. ConnectionProbe got this wrong by type-hinting SshServerExecutor to call disconnect(); the fix was promoting disconnect() onto the ServerExecutor interface (2026-09-02). If a future consumer needs a capability that is genuinely SSH-specific and not part of the general contract, add it to the interface with a documented reason rather than coupling to the concrete class.
