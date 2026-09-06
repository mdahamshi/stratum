---
paths:
  - 'resources/views/pages/servers/**'
---

# Servers

## Servers UI: sync add, guarded mount, edit skips connectivity on rename, per-user keys
Add Server is synchronous: pre-save HostConnectionTester → save → ConnectionProbe::probe → StorageDiscoveryService::discover in the same request (first-time add wants immediate feedback; both services disconnect their own session at batch end). Edits re-run the connectivity check ONLY when hostname/ssh_port/ssh_user/ssh_key_id changed — a rename alone must not require reachability. SSH key is selected from the user's keypairs via a `ssh_key_id` dropdown (label + fingerprint), never a raw private-key textarea; the private key lives on `UserSshKey.private_key` (encrypted cast), selected through the `Server::sshKey` relation, with a legacy `Server.ssh_key` fallback for pre-1.8 rows. Page components authorize in mount() (show=view, edit=update, re-scan/delete=update) plus scoped queries — so a non-owner is blocked at page render; test non-owner access via HTTP GET assertForbidden, never a Livewire::test()->call() (mount throws before any action, breaking the snapshot). Delete goes through a Flux confirm modal; the server row cascades via DB cascadeOnDelete FKs. Revoking a UserSshKey in use is blocked, listing dependent servers.
