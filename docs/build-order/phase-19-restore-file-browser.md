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
docs/ui-foundations.md, .ai/rules/restore.md + backup-engine.md + general.md.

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
