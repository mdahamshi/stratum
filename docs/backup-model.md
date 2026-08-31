# Backup Model

## 1. Backup planner (Phase 5)

Consumes classification output directly — the planner has no classification logic of its own:

```
Application
     ├── persistent ──► BACKUP
     ├── cache ───────► SKIP
     └── unknown ─────► ASK
```

Output is a manifest, reviewable before the first run:

```
Backup plan
Included:  318 GB
Excluded:  541 GB
Unknown:    23 GB
```

UNKNOWN paths block plan finalization by default — the plan can be saved as "review pending," but a scheduled backup shouldn't silently start excluding or including data no rule has confirmed.

## 2. Backup engine (Phase 6)

Wrap restic; don't reinvent dedup/encryption/destination handling:

```
Classification → Backup manifest → restic → S3-compatible destination
```

Supported destinations: S3, B2, R2, Wasabi, MinIO, Hetzner (whatever restic already speaks).

Database handling: `pg_dump`/`mysqldump` run for any detected database **before** the volume snapshot, so the dump is consistent and small, rather than relying on a raw data-directory snapshot. This dump is what `verification-model.md`'s "DB dump integrity" score component checks.

## 3. Schedules & retention (Phase 7)

```
Every day, 02:00
Retention: 7 daily / 4 weekly / 12 monthly
```

Standard Horizon job queue: `CreateBackupJob`, `CleanupOldBackupsJob`. Nothing classification-specific here — this is plumbing.

## 4. Restore (Phase 8)

Selective and always into a fresh location alongside the original — never in-place:

```
☑ Database   ☑ Persistent files   ☐ Cache (never backed up anyway)
```

"Cache" is greyed out / unavailable by design, not just unchecked — reinforces to the user that excluded data was never a restore option, which matters for the Proxmox restore-safety conversation below.

## 5. Relationship to the Disk Layout Advisor (Phase 4.5)

The Disk Layout Advisor is not a separate backup path — it's a **script generator** that acts on classification output to change where cache data physically lives, so restic/vzdump never sees it in the first place:

```
CACHE path flagged (see classification-model.md §4)
        │
        ▼
Disk Layout Advisor generates a reviewable shell script:
  1. Create new disk (scsi1), mark backup=0
  2. mkfs + mount at /mnt/cache
  3. Stop affected containers
  4. rsync cache paths to new mount, bind-mount back into containers
  5. Restart containers
        │
        ▼
User reviews and runs manually — never automatic (Phase 4.5 v1 scope)
```

This changes the *input* to Phase 6 (smaller vzdump backups) but doesn't change the backup engine itself — restic still only ever sees what the planner tells it to see. The migration script is generation-only in v1; live Proxmox API execution is explicitly deferred.

The restore-side procedure this creates an obligation for (recreating the excluded disk empty, remounting, letting the app regenerate cache) is documented and scored in `verification-model.md`, not here — this file only covers the forward backup path.
