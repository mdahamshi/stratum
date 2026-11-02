# ADR 0006: One restic repository per server.

Date: 2026-11-01
Status: Accepted

## Context

The current `BackupDestination` fuses the storage account (driver, endpoint, bucket, region, access key, secret key) with one restic repository. Every server that uses the destination writes to the same repository, snapshots tagged `--host stratum-<serverId>`, and retention prunes per host. Restic supports shared repositories and recommends them for dedup, but the repository is the unit of lock, password, and failure: restic's documentation states "During a prune operation, the repository is locked and backups cannot be completed"; P2-19 is the finding that one locked repository aborts retention for the other servers on the same destination; one repository password reads every server's snapshots; and `--host` is a snapshot label, not a boundary. The repository's `driver`, `endpoint`, `bucket`, and `region` are copied from the account at creation and never read from the account for the URL, so account location edits cannot change an existing repository's URL. Stratum's copy set is app data, not images: cross-server identical bytes are rare and within-server temporal dedup dominates, so the split loses little. The product is pre-launch and a reset is accepted.

## Decision

1. **`BackupDestination` becomes the storage account** (driver, endpoint, bucket, region, access key, secret key). A new `BackupRepository` is the restic repository with columns: `backup_destination_id`, `server_id`, `driver`, `endpoint`, `bucket`, `region` (backfilled from the account at creation), `path` (immutable path, stored as `<prefix>/server-<id>` or just `server-<id>`), `repository_password` (app-generated, encrypted cast), `retention` (`keep_daily`, `keep_weekly`, `keep_monthly` integer columns, defaults copied from account at creation), `initialized_at`, `last_checked_at`, `last_check_status`. `backups.destination_id` is **replaced by** a new non-null `backups.repository_id`; the old column is dropped in the contract, not renamed.

2. **One repository per (account, server)**. `server_id` is non-null. Unique constraint on `(backup_destination_id, server_id)`. No shared mode; cross-server deduplication is deliberately sacrificed.

3. **Server keeps `servers.preferred_backup_destination_id`** (the account). The repository is the unique (account, server) pair, auto-created on assignment and defensively at dispatch. Restic init is lazy/idempotent: probe with `restic cat config`; exit 0 → exists; non-zero → `restic init`.

4. **The account's `repository` field becomes `path_prefix`**. Repository path is `<prefix>/server-<id>` (or just `server-<id>`), stored immutably on the repository row. There is no user-editable repository name; editing the prefix affects only future repositories.

5. **App-generated per-repository password with encrypted cast**; audited reveal. Account-level recovery kit (JSON: endpoint, bucket, region, access key, secret key, repository path, password) generated on demand, never stored persistently, audited.

6. **Account retention values become defaults copied into each repository at creation**. The repository row is editable; the Retention card on the repository row prefilled from the repository's current keep values. Cleanup reads repository values and runs one job per repository, pruning the whole repository with no `--host` filter.

7. **Deletion is record-only by default**: server deletion cascades repository/backup/restore records with counts, a remote-remains statement, the server-scoped recovery kit download, a typed server name and an acknowledgment checkbox. Account deletion keeps its record-only audit, gains repository counts, and stays blocked while preferred or in flight. Repository-row deletion is record-only and blocked while the repository is the active repository for its server's preferred account — in the default hide/tombstone outcome the path and password are retained so that re-assigning the server to the account can resume the same repository. A separate explicit **Forget permanently** (hard-delete) outcome deletes the repository row entirely; the remote restic repository and its snapshots remain on the storage backend and must be removed manually or via the recovery kit. A separate explicit **Purge remote snapshots** action per repository, available while its server is CONNECTED, requires the typed repository path, runs `restic forget --prune` in a queued job, is blocked by in-flight backups/restores, fails closed, and is never part of server/account deletion; the repository record survives a purge. A new (account, server) pair over an existing remote repository is refused with purge-first guidance — the probe detects the existing repository and a different password, and init is blocked until the remote data is purged.

8. **UI: the Backups page keeps Destinations and Run History and adds a flat Repositories tab** (Server, path, Status, Last backup, Size, Retention, Actions), horizontally scrollable on small screens inside a focusable region with no separate mobile table. Statuses: Initialized (teal), Not initialized (gray), Preferred (blue), Historical (gray), Error (red). Brand tokens: Access Blue interactive, Recovery Teal verified/healthy states and the Initialized repository state, Instrument Sans UI, system mono technical values, dark pairs on every color, Flux free components, viewport-capped modals.

9. **No legacy migration**: pre-launch reset, no backfill or compatibility shim. The system launches with per-server repositories from day one. The contract migration deletes pre-contract orphan backups and restores (rows with no `repository_id`) and has an empty `down()` — this is a one-way change.

## Consequences

- **Dedup loss**: Cross-server restic deduplication is sacrificed — two servers with identical data store duplicate bytes across separate repositories.
- **Per-repository isolation**: A compromised repository password exposes only that server's snapshots, reducing the blast radius compared to the shared-repo model.
- **Honest per-server stored-byte attribution**: Stored-byte attribution is per-server rather than amortized across all servers under one account.
- **Shared bucket/provider failure still being shared**: If the S3/B2/R2 endpoint or bucket fails, all per-server repositories on that account are unavailable, since the destination (account) remains a single point of failure at the provider level.
- **Repository-pinned restores**: A restore anchors to the repository's stored path and password; the account may rotate its driver/endpoint/bucket credentials without breaking the pin.
- **Purge cutoff**: A repository purge (`purged_at`) makes backups completed at or before that time unrestorable (UI hides them); a backup completed after the purge remains restorable.
- **ADR 0005's record-only rule remains in force**: Server and account deletion leave remote repository data untouched; only the database record is affected, consistent with the established record-only semantics.

## Alternatives Considered

| # | Alternative | Rationale for rejection |
|---|---|---|
| 1 | Keep the shared repository | Repository-wide prune lock, one password, one failure domain, P2-19; the cross-server dedup gain is small. |
| 2 | Shared as an opt-in | A permanent second mode in every repository-scoped operation; the pre-launch reset removes the legacy justification. |
| 3 | Account-above-destination | "Destination" would keep meaning repository while the product needs it to mean storage. |
| 4 | Derived paths with no entity | Cannot provide per-repository password, retention, status, lifecycle, or storage attribution. |
| 5 | Detached repository records | The cascade-plus-strong-confirmation decision; the recovery kit preserves manual access. |
| 6 | Remote purge inside server deletion | The server may be the only reachable host and a mistaken delete destroys backups. |
| 7 | User-typed passwords | N repositories make typing untenable; generated plus kit is the recovery story. |
| 8 | Per-repository retention only | N forms; account defaults copied at creation preserve one-form UX. |
| 9 | Live-inherited retention | Changing account defaults would silently rewrite live servers' policy. |