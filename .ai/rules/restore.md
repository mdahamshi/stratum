---
paths:
  - 'app/Services/Restore/**'
---

# Restore

## Restore is never in-place; component includes from snapshot paths
Restores always land in a fresh dir under restore.base_dir (RESTORE_BASE_DIR, default /var/tmp/stratum/restores) at {base}/{server_id}/{backup_id}/{restore_id}. ResticWrapper::restore() must only ever receive that --target. The snapshot stores each absolute mount path + the db-dump staging dir; Database-only restores --include the dump dir, Persistent-only restores all snapshot paths minus the dump dir, both restores the whole snapshot (empty include list). Only a COMPLETED backup with a non-empty snapshot_id is restorable (R7). Cache is never a restore option — the wizard shows it greyed out/disabled, never checkable.

## Explicit include_paths mode
When Restore.include_paths is non-null, it REPLACES the component-preset include derivation (resolveIncludes). Semantics:
- include_paths === [] throws InvalidArgumentException — an explicit selection of nothing is an error, never "restore everything".
- include_paths === null → existing component-preset behavior byte-identical.
- Every path is validated against the SNAPSHOT, not the user's string: must be absolute (starts with '/'), no '..' segments, and must exist as a listed node — the existence proof runs ResticWrapper::listDirectory on the path's PARENT and accepts it only when that listing succeeds and names the basename. Any path not named by a successful listing is rejected loudly (InvalidArgumentException listing the rejected paths), never best-effort; a listing that cannot run (repository locked/busy, timeout) propagates and fails the row rather than validating the path. The list is deduplicated.
- GLOB LITERAL: restic --include arguments are treated as glob patterns, so * ? [ ] can match more than intended. This runner backslash-escapes glob metacharacters (\,*,?,[,]) in each validated path BEFORE shell-quoting, so restic receives literal paths. Proven live against pinned restic/restic (0.19.1): a sibling path that merely matches the unescaped glob is restored, while the escaped form restores only the literal path. `--include-file` is globbed the same way, so the same escaping applies when writing an include file.
- --target stays buildTargetPath() always; a user-supplied target_path is never used (P2-13); selecting paths never changes the target.
- Audit: include_paths_count (int) is added to the restore.run audit context in BOTH the SUCCESS and FAILURE arms — count only, no paths, no secrets.
- Restic materializes the parent directory chain of an included path under the target (e.g. including /srv/app/data creates target/srv/app/data with all intermediate directories). This is restic's documented restore behavior and is relied upon here.
