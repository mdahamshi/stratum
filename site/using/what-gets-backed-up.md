# What gets backed up

Storvanta classifies and backs up the storage it discovers on connected hosts — and it is deliberate about what it does not touch. This page states the boundary: what Storvanta covers, and what stays with the host's own tooling.

## What Storvanta covers

Storvanta discovers and classifies Docker container storage: every container's mount paths and compose-project data are enumerated during discovery, classified by data nature and confidence tier, and planned before anything is backed up. Discovery enumerates containers via `docker ps -q` (app/Services/StorageDiscoveryService.php:202); an empty-but-successful enumeration stales the fleet — all of the server's storage items are marked stale (documented in the same file's header comment near line 80).

## Shared mounts

Storage whose bytes live on another host — NFS, NFSv4, CIFS, SMB2/SMB3, 9P, virtiofs, or fuse.sshfs — is detected during discovery as `mount_scope = shared_remote` (docs/classification-model.md §2.1). These items are skipped by default: the planner marks them SKIP with the reason "back up at the host" (app/Services/SharedMountPolicyResolver.php:66-79, docs/backup-model.md §1). The exporting host owns this data, so the backup belongs there — not on the consumer. A personal classification correction (docs/classification-model.md §3.1) is the per-mount opt-in: it stands the shared gate down and lets the normal `(data_nature, tier)` policy matrix decide; the correction-reason prefix evidence is app/Services/Classification/UserClassificationCorrectionLookupMatcher.php:57-59.

## What stays with the host

**Plain host folders** that no container consumes have no storage-item subject, so Storvanta does not back them up in this version. With no containers to enumerate, discovery produces no storage items for that server.

**Proxmox host images** (VM and LXC disks) stay with native tooling — vzdump or Proxmox Backup Server. The Disk Layout Advisor generates a reviewable script and never executes against a live host (docs/roadmap.md, "Deliberately deferred"; docs/architecture.md, "Non-goals for v1").

**ZFS datasets** — an exporting host's own dataset reads as `mount_scope = local` (docs/classification-model.md §2.1, the findmnt fstype paragraph). Dataset-level snapshots and replication stay with the host's native tooling (PBS, sanoid-style replication); Storvanta does not replace them.

## Who backs up what

| Data | Who backs it up |
|---|---|
| Docker container / compose storage | Storvanta |
| Shared mount bytes (NFS / CIFS / SMB / 9P / virtiofs / sshfs) | the exporting host |
| Host folders with no consuming container | the host's own tooling |
| Proxmox VM / LXC images | the host (vzdump / PBS) |
| ZFS dataset snapshots & replication | the host's replication tooling |

## See also

- [Shared mounts](/concepts/shared-mounts) — the shared-mount mechanism and policy resolver
- Spec sources (summarized): [docs/classification-model.md](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md), [docs/backup-model.md](https://github.com/mdahamshi/stratum/blob/main/docs/backup-model.md), [docs/roadmap.md](https://github.com/mdahamshi/stratum/blob/main/docs/roadmap.md)