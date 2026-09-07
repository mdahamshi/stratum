---
paths:
  - 'app/Services/StorageDiscovery/**'
---

# Storage Discovery

## Storage discovery: facts only, mount_path vs host_path split, tmpfs skip
Storage discovery parsers only turn raw host output into facts — they never judge. No data_nature/tier/policy anywhere under StorageDiscovery/. mount_path = container destination (what Phase 2 curated rules match), host_path = host-side volume/bind Source for du/find; tmpfs mounts have host_path null and are skipped by Steps 2-4. Require the parenthesized find form (-type d \( -name cache -o -name .cache -o -name tmp \)) - the un-parenthesized -o drops the type filter.

## Step 4: .backup-policy declaration is a single raw-fact column, not a judgment
The .backup-policy file at a mount root is read by StorageDiscoveryService Step 4 (`cat {host_path}/.backup-policy 2>/dev/null || true`) into StorageItem.backup_policy_declaration — ONE nullable string column, never a has_/value bool pair (presence is IS NOT NULL). Raw trimmed content is stored as-is; validating persistent/cache and mapping to data_nature is the classification engine's job, never this parser's. Applies to non-tmpfs non-host_path-null items only, and BACKUP_POLICY_FILE_COMMAND's `2>/dev/null || true` must stay so an absent file reads as empty success, not failure.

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
discover() runs `docker system df -v` ONCE per discovery run — only when the run has a named-volume item — parses with DockerVolumeSizeParser::parseAll(), and threads the name→bytes map into populateSize(). Never per volume item: the command is resource-intensive (Docker traverses every image/container/volume's filesystem) and per-item invocation would issue N identical SSH round-trips. A df-v TimeoutException fails soft (all volume sizes unresolved for the run, bind/tmpfs sizing unaffected).

## Sizing a VOLUME row: df-v map only, du forbidden, key on docker_volume_name
populateSize() VOLUME branch looks up $item->docker_volume_name in the once-per-run df-v map and leaves the row unresolved (never falls back to du) when absent — a volume's host_path /var/lib/docker/volumes/<name>/_data is root-locked and un-du-able. Never du a VOLUME row, never key on StorageItem.name (display text), and guard a null docker_volume_name defensively (leave unresolved, never throw). Bind/null-mount_type rows keep the byte-for-byte du path; tmpfs and the is_tmpfs guard skip unchanged.
