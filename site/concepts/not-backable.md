# `NOT_BACKABLE`

`NOT_BACKABLE` means the path **cannot be copied**. It is a certainty about the mount root's filesystem object type — not `UNRESOLVED` (a knowledge gap). Its policy is always `EXCLUDE`.

## What qualifies

`NOT_BACKABLE` covers mount roots that are not directories: **device nodes, sockets, pipes, or single-file bind mounts** (e.g. `/var/run/docker.sock`, `/etc/localtime`). Nothing copyable exists to back up; including such a path would fail or waste the run (`docs/classification-model.md` §0.1, lines 21, 25, 27).

## Host-fact origin (not a rule or heuristic)

- `NOT_BACKABLE` comes from a **host fact gathered during discovery**, not from a curated app rule or a heuristic (`docs/classification-model.md` §0.1, line 25).
- The spec states this is recorded via a batched `stat -Lc '%F|%n'` probe (GNU coreutils), parsed on the Laravel side — never on the target host (AGENTS.md rule 2) — and stored on the `StorageItem` (`docs/classification-model.md` §0.1, line 25).
- Live discovery code issues `stat -Lc '%F|%n'` for batched and single paths via the executor (`app/Services/StorageDiscoveryService.php:168-178`: `BATCHED_FILE_TYPE_COMMAND` / `FILE_TYPE_COMMAND`), consistent with the "stat on the Laravel side" host-fact model.

::: info Verification pending — discovery parse/write path
The parsing of the `stat -Lc '%F|%n'` output into `StorageItem.is_not_backable` is not yet documented on this page. The authoritative classification and planner behavior below is evidenced; confirm the discovery-to-field mapping in the discovery parsing/population code (see `app/Services/StorageDiscoveryService.php` around file-type probing) before documenting implementation internals.
:::

## Classification behavior (step 0, highest-precedence EXPLICIT)

`NotBackablePathMatcher` is resolution **step 0** and runs before all other matchers, including app-declared EXPLICIT metadata:

- Returns `EXPLICIT` + `NOT_BACKABLE`, confidence 100, reason `EXPLICIT via host fact: mount root is not a directory (device/socket/pipe/single-file bind mount)` when `StorageItem.is_not_backable` is true; otherwise `null` (`app/Services/Classification/NotBackablePathMatcher.php:37-55`).
- Called first by `ClassificationEngine::resolve` (after the stale-item guard) so a device/socket/single-file bind-mount root wins over Docker labels or `.backup-policy` declarations (`app/Services/ClassificationEngine.php:64-79`; `docs/classification-model.md` §3.1, line 237).

## Policy and planner behavior

- **Always `EXCLUDE`.** `BackupPolicyResolver` maps `NOT_BACKABLE` to `EXCLUDE` for every tier (`app/Services/BackupPolicyResolver.php:99-105`; `docs/backup-model.md` §1 table).
- **Wins over early-step overrides.** In the plan builder, `NOT_BACKABLE` stands the shared-mount gate down (so matrix EXCLUDE applies) and is not treated as a manual skip target — `NOT_BACKABLE` still wins first (`app/Services/BackupPlanBuilder.php:141-148,150,162-173`; `docs/backup-model.md` §1).

## See also

- Spec sources (summarized): [`docs/classification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/classification-model.md) §0.1, §3.1; [`docs/backup-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/backup-model.md) §1.
- [data_nature vs tier](./data-nature-vs-tier.md) · [Rule resolution order](./rule-resolution-order.md) · [Shared mounts](./shared-mounts.md)
