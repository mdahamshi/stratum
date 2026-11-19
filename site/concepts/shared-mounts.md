# Shared mounts

A **shared mount** is a storage item whose bytes live on another host (e.g. NFS/CIFS/sshfs export) and is mounted on the discovered server as a consumer. Discovery records this as the host fact `mount_scope = shared_remote` (vs `local`).

## Detection (host fact)

- `docs/classification-model.md` §2.1 describes `mount_scope` detection during discovery from `findmnt` fstype: network/remote types such as `nfs`, `nfs4`, `cifs`, `smb2`/`smb3`, `9p`, `virtiofs`, `fuse.sshfs` → `shared_remote`; the exporting host's own dataset stays `local`. Like `is_tmpfs`, `mount_scope` does not set `data_nature` or `tier` by itself (`docs/classification-model.md` §2.1, lines 143–145).
- `mount_scope` is stored on `StorageItem` and read by the planner/resolver as a host fact (`app/Services/SharedMountPolicyResolver.php:58-60`, `app/Services/BackupPlanBuilder.php:79-82,165-166`).

::: info Verification pending — discovery implementation detail
The exact `findmnt`/fstype parsing that populates `mount_scope` (and the "failed/empty findmnt fails the scan" behavior stated in the spec) lives in the discovery layer and is not documented on this page; spec reference: `docs/classification-model.md` §2.1. `SharedMountPolicyResolver` consumes the planned server's `HostFact.disk_layout['findmnt']` via `MountSourceResolver` (`app/Services/SharedMountPolicyResolver.php:51-56,66-67`).
:::

## Planner behavior (verified)

Shared mounts are handled as a **planner early step keyed on `mount_scope`**, before the `(data_nature, tier)` matrix, and they do not block finalization as SKIP items (`docs/backup-model.md` §1, line 18).

`SharedMountPolicyResolver` (`app/Services/SharedMountPolicyResolver.php:11-81`):

- **Non-shared item:** returns `null` (matrix/normal flow decides). (`:58-60`)
- **`shared_remote`, no personal-correction override:** returns `Policy::SKIP` with reason
  - `shared mount from <source host> — host-managed; skipped from this consumer — back up at the host` when a source host resolves, else
  - `shared mount — host-managed; skipped from this consumer — back up at the host`. (`:66-79`)
- **`shared_remote` with personal-correction override flag:** returns `null` so the normal `(data_nature, tier)` matrix decides (the gate stands down). (`:62-64`)

`BackupPlanBuilder` applies this gate with important precedence (`app/Services/BackupPlanBuilder.php:129-189`):

- **`NOT_BACKABLE` wins:** if the latest classification's `data_nature` is `NOT_BACKABLE`, the shared gate is skipped so the matrix `EXCLUDE` result stands (`:150,165-167,170-173`; `docs/backup-model.md` §1).
- **Manual `plan_skip` wins over shared auto-skip:** a manual skip stands the shared gate down but forces `SKIP`/not-included (`:139-148,161-172`).
- **Personal correction opt-in:** a `PERSISTENT` × `EXPLICIT` classification whose reason starts with `EXPLICIT via personal correction:` sets the override flag; when the gate stands down, the matrix decides (a PERSISTENT correction yields `REQUIRED`) and the builder can annotate `shared mount — personally classified; prefer backing up at the host` (`:133-139,156-159,167-172,353-355`; reason prefix format evidenced in `app/Services/Classification/UserClassificationCorrectionLookupMatcher.php:57-59`).
- **App-declared EXPLICIT metadata does not opt in** to stand down the shared gate by itself; only the personal-correction path above does (`app/Services/SharedMountPolicyResolver.php:52-54`, `app/Services/BackupPlanBuilder.php:133-139`).
- **Default outcome:** shared items are `SKIP` and not included (`:174-175,178-184`), so they do not block finalization as ASK blockers (contrast with [Why UNKNOWN blocks finalization](./why-unknown-blocks-finalization.md)).

The resolver is pure (caller passes item, findmnt table, override flag); it performs no shell/SSH and no writes (`app/Services/SharedMountPolicyResolver.php:51-56`).

## See also

- Spec sources (summarized): [`docs/classification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/classification-model.md) §2.1; [`docs/backup-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/backup-model.md) §1.
- [The policy matrix](./policy-matrix.md) · [NOT_BACKABLE](./not-backable.md)
