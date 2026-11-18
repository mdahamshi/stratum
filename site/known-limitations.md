# Known limitations (v0.1)

This page documents the limitations that exist in Stratum v0.1 after the pre-release drift audit. Each item was re-verified against live code at the time of writing — no claims are transcribed from the audit without a fresh code read.

## Open limitations

### Classification & backup policy

| Limitation | Code cite | User-visible consequence |
|------------|-----------|--------------------------|
| **Hostname validation accepts loopback/link-local/metadata IPs** | `app/Http/Requests/StoreServerRequest.php:65` | No IP validation on `hostname` field — SSRF-ish probing possible. Deferred to pre-launch checklist (phase-17:20). Fix before any user other than you exists. |

### Proxmox / Disk Layout Advisor

| Limitation | Code cite | User-visible consequence |
|------------|-----------|--------------------------|
| **Generated advisor scripts use double-quoted contexts for host paths** | `app/Services/DiskLayout/ScriptGenerator.php:349-365` (template), `:245` (escaping) | Source path escaped for single-quoted strings but injected into double-quoted shell contexts. Paths containing spaces, `$`, `` ` ``, `\` may break the generated migration script. |

### SSH & remote execution

| Limitation | Code cite | User-visible consequence |
|------------|-----------|--------------------------|
| **Host key verified only after authentication (TOFU window)** | `app/Services/SshServerExecutor.php:62-70` | phpseclib4 has no pre-KEX hook; host key is captured/verified immediately *after* `authPublicKey`, before any command runs. Brief window where a MitM could present a different key. |
| **SSH output capped at 10 MB; `find -printf` can still OOM on huge mounts** | `app/Services/SshConnection.php:35,210,290`; `app/Services/StorageDiscoveryService.php:155` | 10 MB cap enforced at read point. A single `find -printf` over a mount with millions of files can exceed this, causing the discovery worker to fail the command (capped output treated as failure). |

### Recovery Score & verification

| Limitation | Code cite | User-visible consequence |
|------------|-----------|--------------------------|
| **ADR numbers each used twice** | `docs/adr/0001-image-app-slug-mapping.md` vs `docs/adr/0001-orphan-reaper-and-create-queued-before-dispatch.md`; `docs/adr/0005-backup-run-deletion-remote-snapshot.md` vs `docs/adr/0005-one-click-migration-deploy.md` | The audit's doc-wording fixes have landed; the remaining residue is F-1's numbering collision — two ADR numbers are each used twice. Renumbering is still owed. |

## Fixed in v0.1 (audit leads resolved)

The following §G items were **found fixed** during live re-verification and are **not** limitations in the shipped code:

| Audit ID | Finding | Fix cite |
|----------|---------|----------|
| A-4 / B-2' | Advisory STALE/reopen ran in the render path | `app/Jobs/ServerDiscoveryJob.php:209-218` (STALE transitions on re-scan, not render) |
| P2-1 | REQUIRED items with null `host_path` silently dropped from backup | `app/Services/Backup/BackupRunner.php:613-629` (recorded as `skipped_items` in manifest `:313`) |
| P2-2 | Failed/empty `docker inspect` parsed as container exited | `app/Services/RemoteContainerProbe.php:205-210` (treated as indeterminate, retried) |
| P2-18 | Mailer exception after COMPLETED rewrites row to FAILED | `app/Services/Backup/BackupRunner.php:364-371` (try/catch + `afterCommit`) |
| P3d | Free-space gate probes `/` when `base_dir` missing | `app/Services/Restore/RestoreRunner.php:383-386`; `app/Services/Verification/RestoreTestRunner.php:1282-1285` (RootTree pre-creates base dir) |
| P2-14 | Advisory pick for scoring uses `->first()` without deterministic order | `app/Services/Verification/RecoveryScoreCalculator.php:189-196`, `:372-379` (`orderBy created_at,id desc`) |
| A-3 | Provisioning-on-assignment unimplemented | **False positive** — call existed at `⚡edit.blade.php:231` at audit base |
| P3a | `$image` interpolated raw into `docker run` | `app/Services/Verification/RestoreTestRunner.php:1036` (`ShellQuote::quote($image)`) |
| P3g | `docker inspect` id list unquoted | `app/Services/StorageDiscoveryService.php:220` (`ShellQuote::paths(...)`) |
| P3j | DB dumps world-readable (0644) during run window | `app/Services/Backup/DatabaseDumpEngine.php:179` (`chmod 0600`) |
| P3e | ScratchRetentionSweeper only at next test start | `bootstrap/app.php:57` (`SweepScratchRetentionJob` daily at 03:50) |
| P3c | Stack ps-loop not drop-tolerant | `app/Services/Verification/StackRestoreTester.php:162-178` (catches `TimeoutException`, retries) |
| P2-19 | `forget --prune` no lock on cleanup path | `app/Jobs/CleanupBackupRepositoryJob.php:46-54`; `app/Jobs/PurgeBackupRepositoryJob.php:62-70` (both use `BackupRepositoryPurgeLock`) |
| P2-10 | No `withoutOverlapping` on contention-prone scheduler jobs | `bootstrap/app.php:36,51` (`CreateBackupJob`, `CleanupOldBackupsJob`) |
| P3l | CuratedRuleMatcher silently returns no match when `application` not eager-loaded | `app/Services/Classification/CuratedRuleMatcher.php:99-101` (lazy-loads relation) |
| P4e | Connection cache key omits hostname/port for persisted rows | `app/Services/SshServerExecutor.php:186` (identity includes `hostname:port`) |
| P4d | `:` in host paths breaks docker `-v` mounts | `app/Services/Backup/ResticWrapper.php:144-146` (validates, throws) |

## Deliberately deferred (non-features)

These are **not bugs** — they are explicit product decisions from `docs/roadmap.md` "Deliberately deferred (backlog, not roadmap)" and `AGENTS.md` "Things explicitly out of scope":

| Non-feature | Rationale |
|-------------|-----------|
| **Go agent (`AgentServerExecutor`)** | SSH-only until continuous monitoring or SSH latency is a *proven* bottleneck. Abstraction (`ServerExecutor`) exists for painless swap. |
| **Community/crowdsourced classification rules** | Curated list (~18 apps, 19 keys) covers v1 need. User corrections logged separately (`UserClassificationCorrection`) for future growth. |
| **Teams / RBAC / SSO** | Only after Business-tier customers actually ask. |
| **Kubernetes support** | Technically a different domain; well-served by CloudCasa/Velero at the tier that would pay. Not a good entry point for a solo builder. |
| **Live Proxmox API execution** (disk creation, automated migration) | Phase 4.5 ships generated reviewable script + documented restore procedure. Automate execution only once people use the manual version. |
| **Managed/hosted control plane** | Only after self-hosted Pro tier proves willingness to pay. |

## Version note

This page reflects the state at v0.1 pre-release (audit base `0b9cd35b`, re-verified against worktree `foreman/task-1119`). Limitations marked **Fixed in v0.1** are resolved in the shipped code; the others are known and documented for users and future work.