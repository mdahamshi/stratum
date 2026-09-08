# Backup Model

## 1. Backup planner (Phase 5)

Consumes classification output directly — the planner has no classification logic of its own. The policy for each path is a pure function of the classification's `data_nature` and `tier` (see `classification-model.md` §0), resolved fresh whenever a plan is built rather than stored as a separate persisted "recommendation" record:

```
                        EXPLICIT     CONFIDENT     LIKELY        UNKNOWN
PERSISTENT              REQUIRED     REQUIRED      REQUIRED      REQUIRED
DERIVED                 EXCLUDE      EXCLUDE       ASK           ASK
REGENERATABLE           REVIEW       REVIEW        ASK           ASK
UNRESOLVED              — *          ASK           ASK           ASK
```

\* `UNRESOLVED×EXPLICIT` cannot occur: every path to EXPLICIT tier (docker label §2.1, `.backup-policy` file §2.1, `UserClassificationCorrection` §3.1) also sets a concrete `data_nature`. The resolver throws if this combination is reached.

The originally documented rows and the inferred additions:

| Combination | Policy | Rationale |
|---|---|---|
| PERSISTENT + any tier | REQUIRED | Original user data — always backed up (`classification-model.md` §0.1) |
| DERIVED + CONFIDENT | EXCLUDE | Known cheap-to-rebuild path, matched by curated rule |
| DERIVED + LIKELY | ASK | Heuristic-only match — confirm before excluding |
| REGENERATABLE + CONFIDENT | REVIEW | Expensive to rebuild — surface rebuild cost, default INCLUDE (`classification-model.md` §0.1) |
| REGENERATABLE + LIKELY | ASK | Heuristic match, rebuild cost potentially significant but classification uncertain |
| UNRESOLVED + any tier (except EXPLICIT) | ASK | No signal on what the data is — always ask |
| DERIVED + EXPLICIT | EXCLUDE | User declared disposable via label/file — respect intent |
| DERIVED + UNKNOWN | ASK | No rule, no confirmation |
| REGENERATABLE + EXPLICIT | REVIEW | EXPLICIT doesn't override the rebuild-cost argument — REVIEW is why REGENERATABLE exists separately from DERIVED |
| REGENERATABLE + UNKNOWN | ASK | No rule, no confirmation |

`REGENERATABLE` defaulting to include-with-a-warning rather than silent exclude is the point of splitting it out from `DERIVED` in the first place — data that's technically re-creatable but expensive to lose (large-library thumbnails, re-encoded transcodes, ML embeddings) shouldn't be dropped from a backup plan with the same confidence as a `.next/cache` directory. This distinction lives entirely in the classification model; the planner just reads it.

Output is a manifest, reviewable before the first run:

```
Backup plan
Required (persistent):        318 GB
Excluded (derived, confident): 541 GB
Review (regeneratable):         38 GB
Unknown:                        23 GB
```

UNKNOWN paths block plan finalization by default — the plan can be saved as "review pending," but a scheduled backup shouldn't silently start excluding or including data no rule has confirmed. `REGENERATABLE` paths default to included but are flagged for review; they don't block finalization the way UNKNOWN does, since a safe default (keep it) already exists. Review pending is persisted as `finalized_at` null, with blocking ASK items recorded in `blocked_reason`.

### 1.1 Plan item provenance

Every line in the manifest carries its own reasoning, not just an in/out flag:

```
BackupPlanItem
├── storage_item_id
├── classification_id
├── policy        (REQUIRED | EXCLUDE | REVIEW | ASK)
├── included
├── size_bytes
└── reason         e.g. "Jellyfin /cache/transcodes — DERIVED / CONFIDENT — rule: jellyfin-transcode"
```

This is what answers "why wasn't this 180 GB directory backed up?" directly from the plan, and it's the same data the Recovery Score's "cache correctly excluded" component checks against — no separate recommendation-history table needed for v1; the plan item's `reason` string is the audit trail.

### 1.2 Plan diffing

`BackupPlan` as specified only stored aggregate totals, which is enough to display one plan but not enough to answer "what changed since last time" or to inspect UNKNOWN paths across a plan's history without re-deriving everything. This doesn't need a new entity — `BackupPlanItem` already carries per-path detail (§1.1). It needs two small additions so items are diffable across runs:

```
BackupPlanItem: add a unique constraint on (plan_id, storage_item_id)
BackupPlan:     add previous_plan_id  (nullable FK → BackupPlan)
```

A diff between the current plan and its predecessor is then a join on `storage_item_id` between `current_plan.items` and `previous_plan.items`, comparing `policy`/`included`/`reason` per row — no separate diff table, no snapshot duplication. This also gives UNKNOWN-path inspection over time for free: querying every `BackupPlanItem` with `policy = ASK` across a chain of `previous_plan_id` links shows how the UNKNOWN pile has moved (or hasn't) between plan runs, which is one of the beta metrics in `roadmap.md` ("Classification accuracy — UNKNOWN rate trending down over time"). The diff is implemented as `PlanDiffService::diff()` returning `PlanItemChange` rows joined on `storage_item_id`, and `unknownPileOverTime()` gives per-plan UNKNOWN counts/sizes along the `previous_plan_id` chain.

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
DERIVED/REGENERATABLE path flagged (see classification-model.md §4)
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
 
### 5.1 Two-script split (hypervisor vs. guest)
 
The Disk Layout Advisor's output is **two separate scripts**, not one, because the platform's `ServerExecutor`/SSH connection reaches the Docker guest only — it has no established connection to the Proxmox hypervisor itself (no live Proxmox API integration in v1, per `architecture.md` non-goals). Presenting one combined script implies an access level the platform doesn't have and invites a user to try running hypervisor commands inside the guest shell, where they'll simply fail.
 
```
HYPERVISOR SCRIPT                          GUEST SCRIPT
(user runs manually on PVE host,           (user runs manually inside the VM/LXC,
 platform has no access here)               over the platform's existing SSH connection)
─────────────────────────────              ─────────────────────────────
1. Allocate disk on chosen storage         1. mkfs + mount new disk
   pool, size = classified path size       2. Stop affected containers
   + headroom, attach as new scsi/         3. rsync cache path to new mount
   virtio device, backup=0                 4. Rebind mount into containers
2. Confirm attach                          5. Restart containers
```
 
**Sequencing:** the UI must gate the guest script behind explicit confirmation that the hypervisor script ran — the guest script's `mkfs` target device won't exist otherwise. This is a hard dependency, not a suggestion order.
 
### 5.2 Inputs the Advisor must source dynamically (not hardcode)
 
Two values in the hypervisor script can't be placeholder constants:
 
- **Disk size** — computed from the flagged path's actual measured size (from `du`, already gathered in discovery, §3) plus headroom (e.g. current size × 1.3–1.5, rounded up), not a fixed guess like `20G`.
- **Storage pool name** — Proxmox pool naming varies (`local-lvm`, `local-zfs`, custom). This must come from a host fact gathered during Proxmox-guest detection (see `architecture.md`'s `host.proxmox_storage_pools` fact) or be asked of the user at Advisor-generation time — never hardcoded to `local-lvm`.
### 5.3 Restore-safety warning placement
 
Both scripts should end with an explicit restore-safety reminder, not just the guest script — since a user may run the hypervisor step, get interrupted, and come back later having forgotten the guest step exists. The reminder text should point at the same restore-safety documentation `verification-model.md` §3 scores against.