# Architecture decision records (ADRs)

`docs/adr/` holds Stratum's ADRs. This page indexes and links them; it does not restate
or fork their content.

## Current set (verified against `docs/adr/` at the time of writing)

Nine files, seven numbers (0001–0007). Statuses are taken from each file's own
`Status:`/`## Status` line; where a file records none, the table says so.

| Number | ADR | Title | Status |
|---|---|---|---|
| 0001 | [0001-image-app-slug-mapping.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0001-image-app-slug-mapping.md) | Stable image to app slug mapping for curated rules | — (no Status line recorded) |
| 0001 | [0001-orphan-reaper-and-create-queued-before-dispatch.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0001-orphan-reaper-and-create-queued-before-dispatch.md) | Orphan-run reaper and create-QUEUED-before-dispatch on all backup paths | Accepted (`docs/adr/0001-orphan-reaper-and-create-queued-before-dispatch.md:4`) |
| 0002 | [0002-account-deletion-policy.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0002-account-deletion-policy.md) | Account deletion policy — cascade owned resources, restrict on restore history | Accepted (`docs/adr/0002-account-deletion-policy.md:4`) |
| 0003 | [0003-postgres-for-write-model.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0003-postgres-for-write-model.md) | PostgreSQL for write model | — (no Status line recorded) |
| 0004 | [0004-backup-run-deletion-policy.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0004-backup-run-deletion-policy.md) | Backup run deletion policy — explicit in-code cascade, record-only semantics | Superseded by ADR 0005 (backup-run-deletion-remote-snapshot) (`docs/adr/0004-backup-run-deletion-policy.md:4`) |
| 0005 | [0005-backup-run-deletion-remote-snapshot.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0005-backup-run-deletion-remote-snapshot.md) | Backup run deletion forgets the remote snapshot | Accepted (`docs/adr/0005-backup-run-deletion-remote-snapshot.md:4`) |
| 0005 | [0005-one-click-migration-deploy.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0005-one-click-migration-deploy.md) | One-click migration deploy — compose stack redeploy from captured files | Accepted (`docs/adr/0005-one-click-migration-deploy.md:4`) |
| 0006 | [0006-backup-repositories-per-server.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0006-backup-repositories-per-server.md) | One restic repository per server | Accepted (`docs/adr/0006-backup-repositories-per-server.md:4`) |
| 0007 | [0007-stack-level-verified-restore.md](https://git.l/mdahamshi/stratum/src/branch/main/docs/adr/0007-stack-level-verified-restore.md) | Stack-level verified restore test | Accepted (`docs/adr/0007-stack-level-verified-restore.md:3-5`) |

Counts: 6 Accepted, 1 Superseded, 2 without a recorded Status line — from a grep of
`docs/adr/*` at the time of writing.

## Numbering collision (known residue only)

`site/known-limitations.md:30` documents the residue: number 0001 is used twice
(`0001-image-app-slug-mapping.md` vs `0001-orphan-reaper-and-create-queued-before-dispatch.md`)
and number 0005 is used twice
(`0005-backup-run-deletion-remote-snapshot.md` vs `0005-one-click-migration-deploy.md`).
The audit's doc-wording fixes have landed; renumbering is still owed. This page records
the collision only as far as `site/known-limitations.md` documents it and does not
re-audit it here.

## How to read an ADR

Each ADR file carries its own context, decision, status, date, and amendment history.
Link to the file; do not summarize its content here, since a summary drifts from the
frozen record.
