# Docker sizing (bind vs named volume)

Docker's mount `Type` (`bind`, `volume`, `tmpfs`) fundamentally changes how Storvanta measures size — because bind mounts and named volumes have different filesystem permission profiles, a single `du` strategy cannot work for both.

## Mount types and how Storvanta sizes them

| `docker inspect` `Type` | Sizing method | Key detail |
|---|---|---|
| `bind` | `du -sb <host_path>` (SSH user) | Works for ordinary host paths. **Exception:** bind mounts whose `Source` is exactly `/var/lib/docker/volumes/<name>` or `/var/lib/docker/volumes/<name>/_data` are root-locked volume roots in disguise — sized via `docker system df -v` instead. |
| `volume` | `docker system df -v` (Docker daemon) | Keyed by volume **name** (`StorageItem.docker_volume_name`), never the host path. Runs **once per discovery run** when at least one named volume or bind-to-volume-root exists; parsed name→bytes map shared by all volume rows. |
| `tmpfs` | Unsized (`size_bytes` = `null`) | Ephemeral RAM-backed storage; no filesystem or Docker-API measurement is meaningful. |

## Why the split exists

- **Bind mounts** (`Type: "bind"`) — `Source` is a host path the operator chose explicitly. Ordinary filesystem permissions govern it, so the non-root SSH user can usually `du` it directly (per `AGENTS.md` rule 3: never SSH as root by default).
- **Named volumes** (`Type: "volume"`) — `Source` lives under Docker's own tree at `/var/lib/docker/volumes/<name>/_data`, usually `root:root` mode `710`. `docker` group membership grants **daemon-socket access** (`docker ps`/`inspect`), **not** filesystem read access under Docker's data directory. The asymmetry is what matters: `docker inspect` still answers over the daemon socket, but a non-root SSH user's `du` against that root-locked path yields nothing usable — silent failure or empty output.
- **Bind mount to a Docker volume root** — A compose file can bind-mount the volume directory directly (`/var/lib/docker/volumes/<name>:/container/dest`). Docker reports this as `Type: "bind"`, but the path is root-locked just like a named volume. Storvanta detects it via `DockerVolumePath::volumeName()` (`app/Services/StorageDiscovery/DockerVolumePath.php:23-54`) and sizes it via the once-per-run `docker system df -v` map — never `du`. The derived name is only a lookup key; `docker_volume_name` is **not** written for bind items. Deeper subpaths (e.g. `.../_data/sub`) are not the whole volume and stay unresolved as `DOCKER_INTERNAL_PATH`.

## Implementation pointers

- Mount type detection: `app/Enums/MountType.php`, `app/Services/StorageDiscovery/MountTypeDetector.php:1-43` (Docker `tmpfs` type + `findmnt` fallback for host tmpfs bind mounts).
- Volume path → name mapping: `app/Services/StorageDiscovery/DockerVolumePath.php:23-54` (`volumeName()` for exact root/`_data`; `hintVolumeName()` for any subpath).
- `docker system df -v` parsing: `app/Services/StorageDiscovery/DockerVolumeSizeParser.php:1-95` — parses the "Local Volumes space usage:" table only; human-readable sizes (`36 B`, `11 MB`, `632.1 kB`) converted base-1024.
- Bind-mount sizing: `app/Services/StorageDiscovery/DuSizeParser.php`.
- Container mount parsing (produces `type`, `name`, `source`, `destination`): `app/Services/StorageDiscovery/ContainerMountParser.php:39-89`.
- Discovery orchestration: `app/Services/StorageDiscoveryService.php` (branches per `MountTypeDetector` + `DockerVolumePath` result).

## Summary for operators

- If a mount shows `Type: "bind"` and its source is a normal host path (e.g. `/srv/data`), `du` runs as the SSH user and returns bytes.
- If a mount shows `Type: "volume"`, size comes from `docker system df -v` keyed by the volume **name** (persisted as `StorageItem.docker_volume_name`).
- If a mount shows `Type: "bind"` but the source is `/var/lib/docker/volumes/<name>` or `/var/lib/docker/volumes/<name>/_data`, it is treated as a named volume for sizing (uses the `df -v` map); deeper subpaths are not sized.
- `tmpfs` mounts are never sized.

See also: [`docs/architecture.md`](https://github.com/mdahamshi/stratum/blob/main/docs/architecture.md) §Storage sizing: bind mounts vs. named volumes (lines 74–88).