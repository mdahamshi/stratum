## Phase 14c Security Hot-Spots Audit

### Bucket-Count Summary

| Bucket | Count |
|--------|-------|
| must-fix | 1 |
| should-fix | 1 |
| idea | 0 |
| clean, with evidence | 3 |

---

### P14C-1: Backup destination credentials stored plaintext

**Severity:** clean, with evidence  
**Overlaps phase-12 scope:** Yes — phase 12 item "- [x] Encrypt SSH keys, S3 credentials at rest" was accepted as complete. The `BackupDestination` model at `app/Models/BackupDestination.php:33-49` uses Laravel `encrypted` casts for `access_key`, `secret_key`, and `repository_password`, providing at-rest encryption via OpenSSL. The `StoreBackupDestinationRequest` (`app/Http/Requests/StoreBackupDestinationRequest.php:64-67`) and `UpdateBackupDestinationRequest` (`app/Http/Requests/UpdateBackupDestinationRequest.php:33`) require these fields as plain‑text input, which is functionally necessary for `ResticRepository::build()` to emit the corresponding `RESTIC_PASSWORD`, `AWS_ACCESS_KEY_ID`, and `AWS_SECRET_ACCESS_KEY` environment variables to restic containers. No write site bypasses the model's encrypted cast — every `BackupDestination` create/update goes through the model, and every read benefits from auto‑decryption. The threat model of "DB‑compromise exposes plaintext credentials" is mitigated by the encrypted cast; the credentials are only in plaintext transiently when the restic container runs, which is an inherent operational requirement of restic itself.

**Evidence:** `app/Models/BackupDestination.php:33-49` (Fillable + encrypted casts), `app/Http/Requests/StoreBackupDestinationRequest.php:64-67` (required access_key/secret_key/repository_password), `app/Services/Backup/ResticRepository.php:112-137` (reads decrypted values, emits as env vars)

**Remediation:** No code change needed. The encrypted cast already provides at‑rest encryption as the phase‑12 fix. If a different encryption mechanism is desired, replace the `encrypted` cast with a custom approach, but the current design is complete.

---

### P14C-2: User SSH keys private_key storage at rest

**Severity:** clean, with evidence  
**Overlaps phase-12 scope:** Yes — phase 12 item "- [x] Encrypt SSH keys, S3 credentials at rest" covers this area. The `UserSshKey` model at `app/Models/UserSshKey.php:25-26` has `private_key` in `Fillable` and `Hidden`, with a `casts()` entry `private_key => 'encrypted'`, providing at‑rest encryption identical in pattern to the backup‑destination credentials. `SshServerExecutor::privateKey()` (`app/Services/SshServerExecutor.php:197-206`) reads `$server->sshKey->private_key` which auto‑decrypts via the cast. `SshKeyGenerator::generate()` (`app/Services/SshKeyGenerator.php:33-45`) states the private key is never logged, serialized, or exposed beyond the `UserSshKey` column, which is encrypted at rest.

**Evidence:** `app/Models/UserSshKey.php:25-26` (Fillable + Hidden + encrypted cast), `app/Services/SshServerExecutor.php:197-206` (reads private_key via relationship), `app/Services/SshKeyGenerator.php:22-24` (key generation guarantees no logging/exposure)

**Remediation:** No code change needed. The encrypted cast provides at‑rest SSH key encryption as the phase‑12 fix. The design is complete.

---

### P14C-3: Horizon dashboard auth — gate defined but empty whitelist

**Severity:** should-fix  
**Overlaps phase-12 scope:** No — phase 12 did not address Horizon gate configuration. The `HorizonServiceProvider` at `app/Providers/HorizonServiceProvider.php:28-34` defines `Gate::define('viewHorizon', function ($user = null) { return in_array(optional($user)->email, []); });` with an **empty whitelist**. The parent Laravel Horizon gate allows Horizon access in the `local` environment; the child override with `[]` means that in **any non‑local (production) environment, no user can access Horizon**, because `in_array($email, [])` is always `false`. The gate IS defined and enforced, but the empty whitelist effectively blocks all production users unless intentionally populated. The threat model: an operator expecting Horizon monitoring/dashboard capabilities in production finds the service inaccessible, or conversely, an operator who adds emails to the whitelist without understanding the gate’s strict enforcement may create a false sense of access control.

**Evidence:** `app/Providers/HorizonServiceProvider.php:28-34` (gate definition with empty array `[]`)

**Remediation:** Populate the whitelist with intended user emails, or revise the gate logic to adopt a allow‑all or role‑based approach if Horizon should be openly accessible. Example: `Gate::define('viewHorizon', function ($user = null) { return true; });` for open access, or `return in_array(optional($user)->email, ['admin@example.com', 'ops@example.com']);` for restricted access.

---

### P14C-4: Sudoers surface — Disk Layout Advisor generated scripts contain sudo commands

**Severity:** clean, with evidence  
**Overlaps phase-12 scope:** Partially — phase 12 did not specifically address the sudoers surface, but the codebase’s design explicitly avoids writing to `/etc/sudoers` on target hosts (AGENTS.md #3). The `ScriptGenerator` at `app/Services/DiskLayout/ScriptGenerator.php:272-334` generates shell scripts that contain `sudo` commands (`sudo mkfs.ext4`, `sudo mkdir -p`, `sudo mount`, `sudo rsync`, `sudo mount --bind`, `sudo blkid`, `sudo tee -a /etc/fstab`). Per AGENTS.md #10, "Disk Layout Advisor output is a reviewable script, never an auto‑executed action." The scripts end with a "Continue? [y/N]" prompt and are meant to be reviewed by the user before manual execution. No command is written to `/etc/sudoers` automatically; the `sudo` usage is scoped to specific disk‑layout operations and is not a blanket `ALL=(ALL) ALL` rule. The `ConnectionProbe` (`app/Services/ConnectionProbe.php:90`) explicitly avoids sudo‑requiring commands (dmidecode) so no sudoers rule is needed.

**Evidence:** `app/Services/DiskLayout/ScriptGenerator.php:272-334` (sudo commands in generated guest scripts), `app/Services/ConnectionProbe.php:90` (avoids sudo-requiring commands), AGENTS.md #3 and #10 (execution abstraction and reviewable-script design)

**Remediation:** No code change needed. The reviewable‑script pattern is the established design. If automated execution is ever required, a separate `ServerExecutor`‑based approach would need to replace the generated‑script model.

---

### P14C-5: Audit‑log coverage gaps — destructive/credential actions missing audit rows

**Severity:** must-fix  
**Overlaps phase-12 scope:** No — phase 12 item "- [x] Audit log: user, action, resource, timestamp, IP, result" was accepted as complete, referring to the audit‑logging infrastructure (model, listeners for login/logout/failed/lockout) and the backup/restore verification audit rows. However, the enum `app/Enums/AuditAction.php` defines several destructive/credential actions that have **no business‑logic call sites** recording audit rows:

| Action | Enum value | Status |
|---|---|---|
| `SERVER_DELETE` | `'server.delete'` | No code found calling this |
| `SSH_KEY_GENERATE` | `'ssh_key.generate'` | `SshKeyGenerator` generates keys but does not record an audit row |
| `SSH_KEY_REVOKE` | `'ssh_key.revoke'` | No code found calling this |
| `DESTINATION_CREATE` | `'destination.create'` | No code found calling this |
| `DESTINATION_UPDATE` | `'destination.update'` | No code found calling this |
| `DESTINATION_DELETE` | `'destination.delete'` | No code found calling this |

The recorded audit actions (from `grep \->record\(`) are: `AUTH_LOGIN`, `AUTH_LOGOUT`, `AUTH_LOGIN_FAILED`, `AUTH_LOCKOUT`, `BACKUP_RUN` (SUCCESS/FAILURE), `RESTORE_RUN` (SUCCESS/FAILURE), `VERIFICATION_RUN` (all paths in RestoreTestRunner, failure-only in RunVerificationJob). The gap means a server deletion, SSH key generation/revocation, or destination create/update/delete cannot be reconstructed from audit logs, violating the "user, action, resource, timestamp, IP, result" contract that phase 12 claimed was complete.

**Evidence:** `app/Enums/AuditAction.php:7-16` (enum definitions with no corresponding `->record\(` calls in business logic), `grep \->record\(` result showing only auth + backup/restore/verification actions, missing: SERVER_DELETE, SSH_KEY_GENERATE, SSH_KEY_REVOKE, DESTINATION_* actions

**Remediation:** Add `AuditLogger::record()` calls for the missing actions at the appropriate sites:
- **Server delete**: In the server deletion controller/action, record `AuditAction::SERVER_DELETE` with the server ID, user ID, and result.
- **SSH key generate**: In the SSH key generation service/action, record `AuditAction::SSH_KEY_GENERATE` with the user ID, key fingerprint, and result.
- **SSH key revoke**: In the SSH key revocation service/action, record `AuditAction::SSH_KEY_REVOKE` with the user ID, key fingerprint, and result.
- **Destination create/update/delete**: In the backup destination controller/actions, record `AuditAction::DESTINATION_CREATE`, `DESTINATION_UPDATE`, `DESTINATION_DELETE` with the destination ID, user ID, and result.

---

### Additional Findings

**Tokens in command lines / secrets in logs:** No exposure found. All credential values (`access_key`, `secret_key`, `repository_password`, `private_key`) are funneled through Laravel `encrypted` casts or passed as environment variables to restic/Docker containers via `ResticRepository::build()`. The `SshServerExecutor::privateKey()` method reads the auto‑decrypted key from the DB relationship. No `echo`‑style logging of secret values was found in error paths or exception handlers. The `CommandResult` contract and `SshConnection` usage avoid embedding secrets in stdout/stderr. **Verdict:** clean, with evidence.

**`.env` values echoed in error context:** No `.env` values are embedded in error messages or exception outputs. The `ResticJsonParser::tailErrorOutput()` at `app/Services/Backup/ResticJsonParser.php` strips error tails but does not echo configuration values. Verification‑run error paths log via `Log::error()` and `Log::warning()` without including sensitive configuration. **Verdict:** clean, with evidence.

### End of Report