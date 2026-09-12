---
paths:
  - 'app/**'
---

# App

## No SSH outside SshServerExecutor, no executor stubs in app/
Phase 1.5 audits passed 2026-09-04; keep them green: (1) no raw SSH/socket/exec calls anywhere except app/Services/SshConnection.php and app/Services/SshServerExecutor.php — new remote-exec code must call ServerExecutor (verifiable with rg, see docs/build-order/phase-1-host-connection-discovery.md §1.5); (2) no ServerExecutor stub/mock/fake/Mockery in app/ — only the Contract, the single SshServerExecutor impl, DI wiring, and interface-injecting consumers (ConnectionProbe, StorageDiscoveryService). Stubs belong in tests/ only.
