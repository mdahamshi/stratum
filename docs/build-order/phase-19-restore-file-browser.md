# 19 — Restore file browser + selective restore

Browse a snapshot's file tree one directory at a time and restore only selected
paths into the existing fresh target. Story decisions (user-ratified 2026-10-14):
escalation gate cleared (nullable `restores.include_paths` column + `backup-model.md`
§4 amendment); browse is a bounded-synchronous Livewire action (GF-26 precedent) —
NOT queued, NOT a persistent container (rejected: `docker exec` cannot do detached +
poll, and a stateless browse session has no row for a reaper to own), NOT native
restic on the host (rejected: version drift — `ls --json` needs restic ≥ 0.17, dual
runtimes with the Docker engine, a second poll/kill lifecycle for ~1–2s saved per
click); browse containers mount a persistent host restic cache
(`{backup.staging_dir}/restic-cache` via `RESTIC_CACHE_DIR`) so repeat clicks reuse
downloaded index data. Numbering: foreman task ids (task-132…task-138), umbrella
`restore-browser`. Read: AGENTS.md, docs/backup-model.md §2 (D1–D7) + §4,
docs/ui-foundations.md, .ai/rules/restore.md + backup-engine.md + general.md. (Amended 2026-10-15 — control-plane browse runtime; see the Amendments section.)

- [x] **19a — `ResticLsParser`** (task-132): pure parser for `restic ls --json` —
      snapshot header skipped, node lines → entries (path/name/type/size/mtime),
      direct-children depth filter (restic 0.19.1 verified live: `ls <snap> <dir>` is
      children-only, recursive without a dir arg), malformed lines throw loudly
      (never a silent empty list), entry cap → `truncated: true`.
- [x] **19b — `ResticWrapper::listDirectory()`** (task-133): detached `stratum-restic-ls-`
      container + `RemoteContainerProbe` polls; browse config keys
      (`browse_timeout_seconds` 60, `browse_poll_interval_ms` 2000, `browse_max_entries`
      1000, `browse_max_output_bytes` 2 MiB); raw-read + entry caps; restic cache mount;
      repository-lock stderr → `ResticRepositoryBusyException` (friendly busy, never a
      500); timeout kills + `rm -f` + friendly message; blank `snapshot_id` refused.
- [x] **19c — Migration + model** (task-134): append-only nullable json
      `restores.include_paths`; fillable + array cast + docblock; factory default null
      (null = component-preset behavior unchanged).
- [x] **19d — `RestoreRunner` explicit-path mode** (task-135): non-null `include_paths`
      replaces the component-preset include derivation; every path validated against
      the snapshot (absolute, no `..`, listed node) — reject loudly, never best-effort;
      glob-literal technique proven live against the pinned restic (tripwire: a sibling
      glob-match is NOT restored); target stays `buildTargetPath()` (never user
      `target_path`, P2-13); `include_paths_count` in the restore.run audit context;
      `backup-model.md` §4 + `.ai/rules` updated in the same task.
- [x] **19e — Browse UI component** (task-136): nested Livewire component — breadcrumb,
      per-row checkbox, `ByteSize::toNullableHuman()` sizes, truncated/loading/empty
      states, `browse_max_selected` cap enforced server-side, authorize-first +
      server-resolved ids + re-validated client-sent dirs (16c lesson), busy/timeout
      toasts. Cache greyed-out treatment untouched.
- [x] **19f — Wizard integration** (task-137): Browse-files step in `⚡create`; selection
      carried into the create-at-dispatch Restore row and the confirmation modal
      (count + first paths + exact target + parent-chain note); zero rows on abandon.
- [x] **19g — Adversarial + isolation sweep** (task-138): injection end-to-end
      (spaces/quotes/`$()`/`;`/backticks/`* [`), forged ids fail closed, payload
      bounding, credential-leak sweep, timeout leaves no container/row.

### Completion notes (19)

- (filled at phase close)

### Deferred (recorded, not built)

- Browser download of a restored file.
- No free-space pre-check for interactive restore (review failure-matrix row K);
  listing sizes could feed one later.
- A queued `ls` variant for slow/cold repositories, if browse latency ever proves out.
- ~~Pin a restic version tag~~ — RESOLVED 2026-10-15 (task-139): pinned to
  `restic/restic:0.19.1` (the live-verified version) across the config default,
  test fixtures, rules, and env example; `BACKUP_RESTIC_IMAGE` stays the operator
  override.
- Lower per-click overhead (persistent container / native restic): REJECTED by user
  decision 2026-10-14 — revisit only as Go-agent evidence (roadmap deferred list).

### Amendments (2026-10-15)

`RESTORE_BROWSE_RUNTIME` (config key `browse_runtime`) selects the browse runtime: the
value `target` keeps the phase-19 runtime built in 19b (SSH + detached restic-ls container
against the pinned `restic/restic:0.19.1` image); any other value, including unknown junk,
runs `ControlPlaneResticBrowser`, which spawns restic as a plain local process on the
control plane through `SymfonyResticProcessRunner` (no docker-run per browse, no SSH),
backed by the `SnapshotBrowser` seam with adapters `TargetHostResticBrowser` and
`ControlPlaneResticBrowser` and zero `ServerExecutor::execute` calls in control-plane mode;
the config default is `control_plane` and `.env.example` annotates the selector. There is no click-time fallback: the runtime is fixed at configuration time and a listing never switches modes in flight. The
control-plane spawn is context-proofed: restic receives an explicit `RESTIC_CACHE_DIR` built
from config `browse_cache_dir` (env `RESTORE_BROWSE_CACHE_DIR`, default `/var/tmp/stratum/restic-cache`);
the directory is prepared fail-closed before each restic call; this removes the
ambient-HOME dependence discovered on dev hosts and keeps the restic index cache warm
across browse clicks, carrying the phase-header cache-mount intent to the control-plane
path. Browse restic reads pass `--no-lock` and poll with a dedicated browse `PollOptions` at
`browse_poll_interval_ms` default 300 (300ms), decoupled from `backup.poll_interval_ms`.
The 2026-10-14 Deferred bullet 'Lower per-click overhead (persistent container / native
restic)' is not reopened — it rejected target-host approaches; control-plane mode runs
restic on the control plane, where the packaged image ships its own restic 0.19.1
(the `Dockerfile` copies it from the digest-pinned official `restic/restic:0.19.1` image), runtime selection is
configuration, and `target` mode stays exactly as built in 19b; the 'revisit only as Go-agent
evidence' clause stands. Point readers to `docs/build-order.md` Accepted-work ledger rows
for the full task list (task-140, task-141, task-142, task-143, task-144, task-145, task-146, task-147, task-148, task-149 - runtime + browse UX polish + test-rot repair + cache fix; one sentence, no per-task narrative).
