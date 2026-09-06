---
paths:
  - 'resources/views/pages/servers/**'
---

# Servers

## Servers UI: sync add, guarded mount, edit skips connectivity on rename
Add Server is synchronous: pre-save HostConnectionTester → save → ConnectionProbe::probe → StorageDiscoveryService::discover in the same request (first-time add wants immediate feedback; both services disconnect their own session at batch end). Edits re-run the connectivity check ONLY when hostname/ssh_port/ssh_user/ssh_key changed — a rename alone must not require reachability. Page components authorize in mount() (show=view, edit=update, re-scan/delete=update) plus scoped queries — so a non-owner is blocked at page render; test non-owner access via HTTP GET assertForbidden, never a Livewire::test()->call() (mount throws before any action, breaking the snapshot). Delete goes through a Flux confirm modal; the server row cascades via DB cascadeOnDelete FKs.
