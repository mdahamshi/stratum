# SSH keys

Storvanta connects to hosts over SSH with a per-user keypair that you deploy to each server. Connections use a dedicated non-root SSH user — never root by default — and that user needs Docker group access for discovery commands that query the daemon ([AGENTS.md:49-52](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L49-L52), [docs/architecture.md:31](https://github.com/mdahamshi/stratum/blob/main/docs/architecture.md#L31)).

Manage keys at **Settings → SSH Keys** (route `ssh-keys.index`, `routes/settings.php:10`; page `resources/views/pages/settings/⚡ssh-keys.blade.php:17,187-194`).

## Your default key

When you register, Storvanta creates an active keypair labeled `default` so the Add Server flow can select it immediately (`app/Actions/Fortify/CreateNewUser.php:45-65`).

## Generate a key

1. Enter a label and click **Generate** (`resources/views/pages/settings/⚡ssh-keys.blade.php:202-208`).
2. Storvanta validates the label, generates an Ed25519 keypair, and saves it for your account as active (`resources/views/pages/settings/⚡ssh-keys.blade.php:70-89`; `app/Services/SshKeyGenerator.php:36-47`, key type `Ed25519` at `:39`).
3. The public key and its fingerprint are shown once in the UI. Copy the public key and add it to `~/.ssh/authorized_keys` for the SSH user on each server you want this key to manage (`resources/views/pages/settings/⚡ssh-keys.blade.php:93,210-233,214-215`).

Storvanta stores the private key encrypted at rest and keeps it out of serialized/API responses (`database/migrations/2026_09_06_151137_create_user_ssh_keys_table.php:16-19`; `app/Models/UserSshKey.php:36,52-56`). You can reopen a saved public key later with **View public** (`resources/views/pages/settings/⚡ssh-keys.blade.php:48-56,261-263`).

## Use a key for host access

Each server stores which of your active SSH keys it uses (`app/Models/Server.php:23,35,47-51`). When adding a server, Storvanta lists your active keys (label and fingerprint) and auto-selects the key if you have exactly one active key; with multiple active keys you choose explicitly (`resources/views/pages/servers/⚡create.blade.php:73-79,87-93,261-269,272-277`). For the add-server and scan flow, continue with [Servers & discovery](./servers-and-discovery.md).

## Revoke a key

Revoking a key is a soft disable: Storvanta sets `is_active` to `false` and does not delete the key record (`resources/views/pages/settings/⚡ssh-keys.blade.php:149-150,315`; `app/Models/UserSshKey.php:55`). A key that is still referenced by servers cannot be revoked — the UI lists the dependent servers and blocks confirmation until you reassign them to another key (`resources/views/pages/settings/⚡ssh-keys.blade.php:138-147,159-169,289-329`).

## Audit trail

Key generation and revoke attempts are recorded as audit actions `ssh_key.generate` and `ssh_key.revoke` with success/failure outcomes (`app/Enums/AuditAction.php:11-12`; `resources/views/pages/settings/⚡ssh-keys.blade.php:91,141,153`).

## See also

- [Servers & discovery](./servers-and-discovery.md) — add a host and run the initial scan
- [Host connection & discovery flow](https://github.com/mdahamshi/stratum/blob/main/docs/architecture.md#L31) — probe/discovery pipeline (spec)
- [Non-negotiable rules](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L49-L52) — non-root SSH and ServerExecutor boundaries
