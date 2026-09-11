---
paths:
  - 'app/Services/StorageDiscovery/**'
---

# Storage Discovery

## Storage discovery: facts only, mount_path vs host_path split, tmpfs skip
Storage discovery parsers only turn raw host output into facts — they never judge. No data_nature/tier/policy anywhere under StorageDiscovery/. mount_path = container destination (what Phase 2 curated rules match), host_path = host-side volume/bind Source for du/find; tmpfs mounts have host_path null and are skipped by Steps 2-4. Require the parenthesized find form (-type d \( -name cache -o -name .cache -o -name tmp \)) - the un-parenthesized -o drops the type filter.

## Step 4: .backup-policy declaration is a single raw-fact column, not a judgment
The .backup-policy file at a mount root is read by StorageDiscoveryService Step 4 — batched as one `for p in {paths}; do echo "[P:$p]"; cat "$p/.backup-policy" 2>/dev/null || true; done` (BATCHED_POLICY_FILE_COMMAND); BackupPolicyDeclarationParser::parseBatched() folds the `[P:<path>]` sentinel-delineated sections back onto each StorageItem.backup_policy_declaration — ONE nullable string column, never a has_/value bool pair (presence is IS NOT NULL). Raw trimmed content is stored as-is; validating persistent/cache and mapping to data_nature is the classification engine's job, never this parser's. Applies to non-tmpfs non-host_path-null items only (items where the batched find-timeout path fell back to per-item `populateBackupPolicy` use the same `cat` + parse() semantics), and the command's `2>/dev/null || true` must stay so an absent file reads as empty success, not failure.

## Stale marking and app-disambiguated upsert key
StorageItems are keyed (server_id, application_id, mount_path), never (server_id, mount_path) alone — two containers can share a destination path backed by different volumes, and collapsing them is the documented upstream bug. Rows absent from the latest docker inspect set are soft-marked is_stale = true (never deleted); reappearance un-stales. A failed docker ps stales nothing.

## mount_type is the raw Docker mount Type fact; is_tmpfs is the detector decision
StorageItem.mount_type (App\Enums\MountType: bind/volume/tmpfs, plain nullable string column + enum cast per models.md, migration 2026_09_07_000001) persists ContainerMountParser's already-parsed lowercase Type from upsertMount(). It is the sizing-branch key (bind→du, volume→docker system df -v, tmpfs→unsized). Do NOT derive or replace it with is_tmpfs: that boolean also fires for a bind of a host tmpfs (/dev/shm), so is_tmpfs=true does not imply Type==tmpfs. The raw Type is a separate fact about how Docker attached the mount. Never convert the column to a native DB enum.

## Volume sizing keys on docker_volume_name, never the overloaded display `name`
The `docker system df -v` lookup keys on StorageItem.docker_volume_name (nullable string, raw Name fact from docker inspect, populated only when mount_type === VOLUME), NOT on StorageItem.name — name is human-facing display text (rendered in server/classification views) that only means "volume name" when mount_type === VOLUME and equals basename(source)/basename(destination) otherwise. Sizing code (DockerVolumeSizeParser, the Step-2 volume branch) must read docker_volume_name and treat null as "not a volume". Do not read name as a machine-key; do not localize/truncate docker_volume_name.

## docker system df -v: --format has no effect, tabular parse is the only path
docker system df --format json only structures the summary rows (per-category totals, no per-volume data), and the format flag is ignored when --verbose is passed (official Docker docs). There is no JSON/structured form of `docker system df -v` — the default tabular output is the only parseable source for per-volume sizes. DockerVolumeSizeParser parses it; don't re-litigate --format support in future sizing work.

## Local Volumes SIZE is human-formatted base-1024, unit suffix required
The Local Volumes table SIZE column comes from Docker units.HumanSizeWithPrecision: human-formatted, base-1024, lowercase units (`36 B`, `632.1 kB`, `77.68MB`, `1.5 GB`). Docker always prints a unit (even `0 B`), so the parser requires a `B`/`kB`/…/`PB` suffix anchor at end-of-line — this keeps the whitespace-split LINKS integer from being misparsed as a SIZE when a SIZE is absent. Fractional values allowed; round to nearest integer byte.

## Step-2 volume sizing: docker system df -v once per run, never per item
discover() runs `docker system df -v` ONCE per discovery run — only when the run has a named-volume item — parses with DockerVolumeSizeParser::parseAll(), and threads the name→bytes map into batchSizes()/populateVolumeSize(). Never per volume item: the command is resource-intensive (Docker traverses every image/container/volume's filesystem) and per-item invocation would issue N identical SSH round-trips. A df-v TimeoutException fails soft (all volume sizes unresolved for the run, bind/tmpfs sizing unaffected).

## Sizing a VOLUME row: df-v map only, du forbidden, key on docker_volume_name
batchSizes() VOLUME branch → populateVolumeSize() looks up $item->docker_volume_name in the once-per-run df-v map and leaves the row unresolved (never falls back to du) when absent — a volume's host_path /var/lib/docker/volumes/<name>/_data is root-locked and un-du-able. Never du a VOLUME row, never key on StorageItem.name (display text), and guard a null docker_volume_name defensively (leave unresolved, never throw). Bind/null-mount_type rows keep the batched du path (or the per-item `du -sb` fallback when the batch times out); tmpfs and the is_tmpfs guard skip unchanged.

## size_unresolved_reason: per-run fact set only on unresolved branches
`StorageItem.size_unresolved_reason` (plain string + `App\Enums\SizeUnresolvedReason` enum cast, never a native DB enum) records WHY a size is unresolved — a fact, never a data_nature/tier/policy judgment. `upsertMount()` nulls it at the top of every run; each unresolved sizing branch sets a reason and saves. The seven reasons and meanings: `docker_internal_path` — a Docker-internal dir bind (`/var/lib/docker/volumes/*`) permanently unreadable by the non-root SSH user (there is no non-root data source; it must NEVER be escalated to sudo — out of scope, leave unsized but say why); `du_no_data` — path unreadable or du reported nothing; `du_timed_out` — the batched multi-path `du -sb` timed out and even the per-item `du -sb` fallback exceeded the SSH read deadline on that path; `df_timed_out` — the once-per-run `docker system df -v` exceeded the deadline; `volume_missing_from_df` — a VOLUME row whose docker_volume_name is absent from the df-v map; `volume_name_null` — a VOLUME row with a null/empty docker_volume_name (defensive guard, never throws); `tmpfs` — tmpfs/ephemeral, never sized. `volumeSizesFor()` returns null ONLY when df-v timed out (distinct from [] = no volume item needed df-v); populateVolumeSize() maps null → DF_TIMED_OUT. `docker_volume_name` remains the only machine key — never read `name` for the lookup. The UI must never render a bare `—` without an explanation once a reason exists (a resolved reason is always shown visibly, never hover-only).
