# File browser & selective restore

Browse a restic snapshot's file tree one directory at a time, pick the paths you want, and restore only those into the fresh restore target. This is the phase-19 file browser (`restore-browser` umbrella, tasks task-132…task-138 — all checked, `docs/build-order/phase-19-restore-file-browser.md:1-15`).

## How browsing works

The nested Livewire component `App\Livewire\Restore\FileBrowser` mounts with an owned `serverId` and `backupId` (both `#[Locked]`) and re-resolves both through the same user-scoped queries the restore wizard uses — never a bare client-sent id (`app/Livewire/Restore/FileBrowser.php:44-48,96-126`). It authorizes first in every action and in every computed that touches a model, and re-validates any client-sent directory path server-side (absolute, no `..`, reachable from one of the snapshot's own path roots) — a forged path fails closed and never reaches `ResticWrapper::listDirectory` (`app/Livewire/Restore/FileBrowser.php:26-30,431-470`).

The listing itself comes from `SnapshotBrowser::listDirectory()` (`app/Services/Restore/SnapshotBrowser.php:37`), backed by `ResticLsParser` — a pure parser for `restic ls --json` output that skips the snapshot header, keeps node lines only, returns direct children of the requested directory, and throws loudly on malformed lines rather than returning a silent empty list (`app/Services/Backup/ResticLsParser.php:24-108`).

## Where restic runs

The browse runtime is configured by `restore.browse_runtime` (`RESTORE_BROWSE_RUNTIME`, default `control_plane`, `config/restore.php:201`):

- `target` → `TargetHostResticBrowser`: detached `stratum-restic-ls-` container on the target host via SSH, polled with `RemoteContainerProbe` (`docs/build-order/phase-19-restore-file-browser.md:27`).
- anything else → `ControlPlaneResticBrowser`: the local restic binary (pinned `restic/restic:0.19.1`) on the control plane, talking directly to the backup bucket — no container, no SSH, zero `ServerExecutor::execute` calls (`docs/build-order/phase-19-restore-file-browser.md:70-75`).

There is no click-time fallback: the runtime is fixed at configuration time (`docs/build-order/phase-19-restore-file-browser.md:76`).

## Browse limits and caps

All bounded, none blocking through the SSH read window:

- `restore.browse_timeout_seconds` (default 60) — hard ceiling on the detached container's wall-clock time; on timeout the container is killed and removed (`config/restore.php:134`).
- `restore.browse_poll_interval_ms` (default 300 in control-plane mode; 2000 ms in target mode per the phase-19 record) — poll interval for the container state (`config/restore.php:142`; `docs/build-order/phase-19-restore-file-browser.md:27`).
- `restore.browse_max_entries` (default 1000) — results truncate past this cap (`config/restore.php:151`).
- `restore.browse_max_output_bytes` (default 2 MiB) — raw `docker logs` read cap before parsing (`config/restore.php:159`).
- Repository-lock surfaces as `ResticRepositoryBusyException` → a friendly "repository busy — try again shortly" toast, never a 500 (`docs/build-order/phase-19-restore-file-browser.md:27`).

A restic cache dir (`{backup.staging_dir}/restic-cache` via `RESTIC_CACHE_DIR`, `docs/build-order/phase-19-restore-file-browser.md:12`) keeps the index warm across clicks; in control-plane mode the cache lives at `restore.browse_cache_dir` (`RESTORE_BROWSE_CACHE_DIR`, default `/var/tmp/stratum/restic-cache`, `config/restore.php:183`), prepared fail-closed before each restic call (`docs/build-order/phase-19-restore-file-browser.md:77-80`).

## Selection and the cap

Paths toggle via `toggleSelection()` / `toggleSelectAll()`; the `restore.browse_max_selected` cap (default 50) is enforced server-side — an over-cap selection is refused whole with a visible message, never silently trimmed or partially applied (`app/Livewire/Restore/FileBrowser.php:350-390`, `config/restore.php:172`). `applySelection()` re-asserts the cap on the outgoing selection, so a hostile client cannot inflate the restore with thousands of paths by setting the public `$selectedPaths` array directly (`app/Livewire/Restore/FileBrowser.php:412-418`).

Sizes render through `ByteSize::toNullableHuman()` — a directory's null size shows '—', never '0 B' (`app/Livewire/Restore/FileBrowser.php:476-479`).

## From selection to restore

The chosen paths become `Restore.include_paths` (nullable JSON, `app/Models/Restore.php:27`) and are carried into the Restore row at dispatch time. The confirmation modal shows the count, the first paths, the exact target, and a parent-chain note (`docs/build-order/phase-19-restore-file-browser.md:44-45`). Abandoning the browser leaves zero rows (`docs/build-order/phase-19-restore-file-browser.md:45`).

Explicit-path semantics: `null` = component-preset behavior byte-identical; `[]` throws `InvalidArgumentException`; non-empty paths are validated against the snapshot (absolute, no `..`, listed node via `ResticWrapper::listDirectory` on the parent), deduplicated, capped at 50, and glob-escaped so restic receives literal paths. The target is always `RestoreRunner::buildTargetPath()` — a user-supplied `target_path` is never used (`docs/backup-model.md:235-244`).

## What's deliberately out of scope (v1)

- Browser download of a restored file (deferred, `docs/build-order/phase-19-restore-file-browser.md:56`).
- A free-space pre-check for interactive restore; no queued `ls` variant (`docs/build-order/phase-19-restore-file-browser.md:57-59`).

## Links

- `docs/build-order/phase-19-restore-file-browser.md` (phase 19, 19a–19g)
- `docs/backup-model.md` §4.1 (include_paths mode)
- `app/Livewire/Restore/FileBrowser.php`, `app/Services/Restore/SnapshotBrowser.php`, `app/Services/Backup/ResticLsParser.php`
- `config/restore.php` (`browse_timeout_seconds`, `browse_poll_interval_ms`, `browse_max_entries`, `browse_max_output_bytes`, `browse_max_selected`, `browse_cache_dir`, `browse_runtime`)
- [Restore](../using/restore)
