# Proxmox Disk Layout Advisor

The Disk Layout Advisor is **not a separate backup path** — it is a **script generator** that acts on classification output to move cache/regeneratable data off the disk that `vzdump`/`PBS` backs up, so disposable bytes never bloat hypervisor-level incrementals in the first place (`docs/backup-model.md` §5, lines 250–267).

> **v1 scope:** Detect → generate a reviewable shell script → document the restore procedure. **No live Proxmox API integration** — the platform has no established connection to the hypervisor (`AGENTS.md` rule 10; `docs/architecture.md` non-goals, line 162). The output is a reviewable script, never an auto-executed action.

## When it triggers

An advisory is generated for a `StorageItem` when **all** of the following are true (`docs/classification-model.md` §4, lines 244–248; `app/Services/DiskLayout/EscalationResolver.php:51-96`):

1. The item's **effective** `data_nature` is `DERIVED` or `REGENERATABLE` (accounting for `UserClassificationCorrection` overrides).
2. The host fact `is_proxmox_guest` is `true` (gathered once during connection probe via `cat /sys/class/dmi/id/sys_vendor` + `cat /run/systemd/container` — `app/Services/ConnectionProbe/ProxmoxGuestDetector.php`).
3. The item's backing block device **shares a physical disk** with the `vzdump` system disk (detected via `lsblk`/`findmnt` in `HostFact.disk_layout`; `app/Support/DiskLayoutDiskMapper.php`).

The host's `proxmox_guest_type` (`vm` | `lxc`) and `proxmox_storage_pools` (ZFS/LVM pool names visible from inside the guest, e.g. `["pve", "rpool"]`) are cached on `HostFact` and never re-derived per classification run (`docs/architecture.md` lines 56–73).

## Two-script output (hypervisor vs. guest)

Because the platform's `ServerExecutor`/SSH connection reaches **only the Docker guest** — not the Proxmox hypervisor — the advisor emits **two separate scripts** (`docs/backup-model.md` §5.1, lines 271–289; `app/Services/DiskLayout/ScriptGenerator.php:75-113`):

| Script | Where it runs | What it does |
|---|---|---|
| **Hypervisor script** | Proxmox PVE host (user runs manually) | Allocates a new disk on the chosen storage pool, attaches as `scsi1`/`virtio1` with `backup=0`, confirms attach. |
| **Guest script** | Inside the VM/LXC (over the platform's existing SSH) | `mkfs.ext4`, mounts at `/mnt/cache`, stops affected containers, `rsync`s cache paths, bind-mounts new location back, restarts containers, writes fstab (VM) or flags LXC manual step. |

**Sequencing gate:** The UI gates the guest script behind explicit host confirmation (`DiskLayoutAdvisory.host_confirmed_at`, set by a `confirmHostRun` action). The guest script's `mkfs` target device won't exist until the hypervisor step runs.

## Dynamic inputs (never hardcoded)

Per `docs/backup-model.md` §5.2:

- **Disk size** — computed from the flagged path's measured `size_bytes` × 1.4 headroom, rounded up to the nearest 1 GiB (`ScriptGenerator::computeDiskSize()`, `app/Services/DiskLayout/ScriptGenerator.php:119-127`). Emitted as a CLI token (e.g. `14G`) for verbatim `zfs create -V 14G` / `lvcreate -L 14G`.
- **Storage pool name** — sourced from `HostFact.proxmox_storage_pools` (gathered during Proxmox-guest detection) or provided at generation time. **Never** falls back to `local-lvm`/`local-zfs`. UI behavior (`docs/backup-model.md` §5.2 follow-up):
  - Non-empty pool list → dropdown (`<flux:select>`).
  - Empty pool list (VM guests with non-LVM/ZFS disks) → required free-text input; **Generate button disabled until filled**.

## Guest-type differences

| Aspect | VM (`qm`) | LXC (`pct`) |
|---|---|---|
| Hypervisor attach command | `qm set <id> --scsi1 <volid>,backup=0` | `pct set <id> --scsi1 <volid>,backup=0` |
| Persistent mount | UUID-based `/etc/fstab` entry (with duplicate/conflict guards) | **Not via fstab** — script emits visible warning: `MANUAL STEP REQUIRED: Add a mount entry in the LXC container configuration (pct set <id> --mp0 ...)` |
| Device derivation | `scsi1` → `/dev/sdb`, `virtio1` → `/dev/vdb` (deterministic map in `ScriptGenerator::ATTACH_DEVICE_MAP`, lines 43–64) | Same device map |

## Restore-safety reminder (both scripts)

Both generated scripts end with the same reminder (`docs/backup-model.md` §5.3; `ScriptGenerator.php` lines 212–215, 330–333):

> If you ever restore from backup, the excluded disk is NOT recreated automatically.
> You must re-create the excluded disk, remount at `/mnt/cache`, and let the application regenerate its cache data. See `verification-model.md` §3 for the full restore procedure.

This exists because the restore-safety documentation matters more than the migration script: an excluded disk is not recreated from an empty state automatically or consistently across VM vs. LXC, and LXC mount points can be wiped on restore (`verification-model.md` §3, lines 84–96).

## Advisory lifecycle (`DiskLayoutAdvisory` model)

`docs/architecture.md` lines 196–215; `app/Models/DiskLayoutAdvisory.php`:

| Status | Meaning |
|---|---|
| `DETECTED` | EscalationResolver flagged the item; no script yet. |
| `SCRIPT_GENERATED` | `ScriptGenerator::generate()` produced `host_script_content` + `guest_script_content`. |
| `USER_CONFIRMED_RUN` | User confirmed they ran the hypervisor script (`host_confirmed_at` set); guest script now available in UI. |
| `RESTORE_VERIFIED` | A subsequent verified restore test exercised and confirmed the restore-safety procedure against this advisory (`last_restore_safety_result_id` set). |
| `STALE` | Set on re-scan when the item no longer meets the escalation condition (classification changed, host no longer Proxmox guest, path no longer on included disk). Advisory needs re-review before trust. A later re-scan that re-escalates reopens at `DETECTED` (scripts/timestamps kept). |

## Verification integration

The restore-safety check runs **only** as part of a verified restore test on a host with an escalated cache path (`verification-model.md` §3). Pass condition branches on `proxmox_guest_type`:

- **VM:** No excluded path leaked into restored tree AND stack's application service health check passed.
- **LXC:** No excluded path leaked AND mount outcome is `SURVIVED` (mount present) or `RECREATED_PER_PROCEDURE` (mount absent but stack booted healthy); mount absent + unhealthy = `SILENTLY_WIPED`.

The `DiskLayoutAdvisory.last_restore_safety_result_id` FK points to the `VerificationRun` outcome — the score reads this directly rather than re-deriving pass/fail (`verification-model.md` §3, line 100; `architecture.md` line 214).

## Implementation pointers

- Escalation evaluation: `app/Services/DiskLayout/EscalationResolver.php:51-96` — pure function, reads `HostFact`, `StorageItem` (with eager-loaded `application` + `classifications`), and user corrections.
- Script generation: `app/Services/DiskLayout/ScriptGenerator.php:75-370` — `generate()` returns `['hypervisor' => string, 'guest' => string]`.
- Disk/pool mapping: `app/Support/DiskLayoutDiskMapper.php` — `systemDisk()`, `backingDevice()`, `samePhysicalDisk()`.
- Proxmox guest detection: `app/Services/ConnectionProbe/ProxmoxGuestDetector.php`, `app/Enums/ProxmoxGuestType.php`.
- Advisory model: `app/Models/DiskLayoutAdvisory.php` (fields per `architecture.md` lines 201–215).

See also: [`docs/backup-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/backup-model.md) §5; [`docs/classification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/classification-model.md) §4; [`docs/verification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/verification-model.md) §3; [`site/trust/restore-safety.md`](../trust/restore-safety.md).