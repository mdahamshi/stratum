# Domain Model

This document defines the core domain entities and their relationships for the Storage Intelligence & Verified Backup platform.

The domain model follows the product boundaries established in the roadmap:

```text
Discover
   ↓
Classify
   ↓
Plan Backup
   ↓
Back Up
   ↓
Restore
   ↓
Verify
   ↓
Monitor
```

The domain model must preserve the separation between **storage intelligence**, **backup orchestration**, and **backup execution**.

This file is a Phase 1 companion to `architecture.md`, `classification-model.md`, `backup-model.md`, and `verification-model.md` — it translates those specs into entities, not a replacement for any of them. Where this file and `classification-model.md` describe the same concept (the `classification`/`tier` split in particular), they must stay in sync; `classification-model.md` §0 is the source of truth for that split.

---

## 1. Core entities

The initial domain consists of:

```text
User
 └── Server
       ├── HostFact
       ├── Application
       └── StorageItem
              └── Classification

User
 └── ClassificationRule (user-scoped, optional)

Server
 └── BackupPlan
        └── BackupPlanItem
               └── Backup

Backup
 └── VerificationRun
        └── RecoveryScore

StorageItem
 └── DiskLayoutAdvisory

Server
 └── BackupDestination
```

The model should remain intentionally small in Phase 1. Entities required only by later phases should not be implemented prematurely unless their structure is needed to establish a stable domain boundary.

---

## 2. User

Represents the product user who owns and manages one or more Docker hosts.

### Responsibilities

* Own servers
* Own backup destinations
* Review classifications
* Resolve UNKNOWN storage
* Create and manage backup plans
* Own personal classification rules learned from their own corrections

### Relationships

```text
User
 ├── has many Servers
 ├── has many BackupDestinations
 └── has many ClassificationRules (user-scoped)
```

Authentication and teams/RBAC are outside the initial v1 scope.

---

## 3. Server

Represents a Docker host managed by the product.

A server is the primary domain boundary for discovery, classification, backup, restore, and verification operations.

### Core attributes

```text
id
user_id
name
hostname
port
username
ssh_key
status
last_connected_at
created_at
updated_at
```

Sensitive credentials such as SSH private keys must be encrypted at rest.

### Responsibilities

* Store connection information
* Provide the execution context for host operations
* Own discovered host facts
* Own discovered applications and storage
* Own backup plans and verification history

### Relationships

```text
Server
 ├── has many HostFacts
 ├── has many Applications
 ├── has many StorageItems
 ├── has many BackupPlans
 └── has many Backups through BackupPlans
```

All host interaction is performed through `ServerExecutor`.

The domain model must not depend directly on SSH.

---

## 4. HostFact

Represents facts discovered about a server during connection probing.

Host facts are distinct from storage classifications because they describe the **host**, not individual data.

### Examples

```text
OS
Kernel version
Docker version
Disk layout
Filesystem
Proxmox guest status
Proxmox guest type
```

### Core attributes

```text
id
server_id
key
value
discovered_at
```

Where practical, important facts may eventually receive typed columns rather than being stored as arbitrary key/value data.

### Proxmox-specific facts

```text
is_proxmox_guest
proxmox_guest_type
```

`proxmox_guest_type` may be:

```text
vm
lxc
null
```

Proxmox detection is a host-level fact gathered during connection probing.

The classification engine must consume this fact rather than rediscovering it.

---

## 5. Application

Represents an application discovered from Docker configuration and container metadata.

The application model exists to provide context for classification rules.

### Examples

```text
PostgreSQL
Jellyfin
Nextcloud
Immich
WordPress
n8n
Gitea
```

### Core attributes

```text
id
server_id
name
image
container_id
container_name
created_at
updated_at
```

An application may have multiple storage items.

```text
Application
 └── has many StorageItems
```

Application identification should remain separate from classification.

An application being recognized does not itself mean that all of its storage is persistent.

---

## 6. StorageItem

Represents a discovered storage location that may need classification.

This is the central entity connecting discovery with classification and backup planning.

A StorageItem may originate from:

* Docker named volumes
* Docker bind mounts
* container filesystem paths
* other relevant filesystem paths discovered by the system

### Core attributes

```text
id
server_id
application_id
name
path
mount_type
size_bytes
filesystem
disk
container_path
host_path
first_seen_at
last_seen_at
```

Additional discovery metadata may be added as implementation requires.

### Relationships

```text
Server
 └── has many StorageItems

Application
 └── has many StorageItems

StorageItem
 ├── has one current Classification
 └── has zero or one DiskLayoutAdvisory
```

Storage discovery must not decide whether something should be backed up.

It only discovers and describes the storage.

---

## 7. Classification

Represents the result of the classification engine for a StorageItem.

Classification is the core product/IP area.

Every classification must contain:

```text
classification
tier
confidence
reason
```

### `classification` vs. `tier`

These are two separate fields answering two separate questions — see `classification-model.md` §0 for the full rationale. Neither is derived from the other, and confidence never promotes one on its own.

```text
classification  →  WHAT the data is        (PERSISTENT / CACHE / UNKNOWN)
tier            →  HOW SURE we are,
                    and how we got there    (EXPLICIT / CONFIDENT / LIKELY / UNKNOWN)
```

Both values use the literal `UNKNOWN`, but they are modeled as two distinct enums (`ClassificationValue` and `ClassificationTier`) so application code can never accidentally compare one against the other.

For example:

```text
classification: CACHE
tier: CONFIDENT
confidence: 98
reason: Known Jellyfin cache path
```

Or:

```text
classification: CACHE
tier: LIKELY
confidence: 72
reason: Generic cache directory pattern
```

### Core attributes

```text
id
storage_item_id
classification
tier
confidence
reason
classification_rule_id
created_at
updated_at
```

`classification_rule_id` is nullable — a `tier: UNKNOWN` classification has no rule to point to.

The exact persistence strategy may evolve during implementation.

---

## 8. ClassificationRule

Represents a deterministic rule used by the classification engine.

Rules may be:

* explicit metadata rules
* curated application rules (global)
* generic heuristic rules (global)
* **user-scoped rules learned from a correction** (see below)

### Examples

```text
Jellyfin + /cache → CACHE
PostgreSQL + /var/lib/postgresql/data → PERSISTENT
/cache → CACHE
/tmp → CACHE
node_modules → CACHE
```

### Core attributes

```text
id
user_id
name
type
application
pattern
classification
enabled
created_at
updated_at
```

`user_id` is nullable:

```text
user_id = null   → global curated rule, shipped as versioned config (see classification-model.md §6)
user_id = <id>   → EXPLICIT-tier rule scoped to one user's account only,
                    created from a ClassificationResolution (see §9)
```

This is the fix for a gap in an earlier draft of this document: user corrections were logged (§9) but had nowhere to be re-applied. A user-scoped `ClassificationRule` is how a correction on one host actually changes classification behavior on a *different* host the same user manages, without ever becoming a global or cross-user rule. The classification engine checks user-scoped rules for the current user before falling through to the global curated table, per `classification-model.md` §3.

The global rule table is curated. v1 does not use ML for either the global table or user-scoped rule creation — a user-scoped rule is created deterministically (identical path signature, same user, prior manual resolution), never inferred.

### Important rule

A rule may determine a classification tier, but confidence numbers must never independently promote a path between tiers.

For example:

```text
LIKELY + 95%
```

does not become:

```text
CONFIDENT
```

unless a real CONFIDENT rule matches.

---

## 9. ClassificationResolution

When a user resolves an UNKNOWN or LIKELY classification, the decision must be recorded.

The resolution should preserve the original classification context.

### Core attributes

```text
id
storage_item_id
user_id
path
size_bytes
mount_type
host_os
application_context
original_classification
original_tier
resolved_classification
resulted_in_rule_id
created_at
```

`resulted_in_rule_id` is nullable and points at the user-scoped `ClassificationRule` (§8) created from this resolution, if any — not every resolution needs to become a standing rule (e.g. a genuinely one-off UNKNOWN path), but when it does, this field closes the loop between "user corrected this" and "the engine now knows it for next time."

This data is important because it becomes the raw material for improving the curated rule table later.

User-specific corrections may be reused as EXPLICIT-tier rules for that user's account, via `ClassificationRule.user_id` (§8).

They must not automatically become global rules.

---

## 10. BackupPlan

Represents the reviewable decision about what storage will be backed up.

The BackupPlan consumes classification output.

It does **not** contain classification logic.

```text
StorageItem
      ↓
Classification
      ↓
BackupPlan (via BackupPlanItem)
```

### Plan states

At minimum:

```text
REVIEW_PENDING
READY
ACTIVE
```

A plan containing unresolved UNKNOWN data must remain:

```text
REVIEW_PENDING
```

It must not silently exclude or include unknown data.

### Plan contents

The plan's totals (Included / Excluded / Unknown) are a rollup of its `BackupPlanItem` rows (§10.1), not a separately maintained figure.

Example:

```text
Backup plan

Included: 318 GB
Excluded: 541 GB
Unknown:   23 GB
```

### 10.1 BackupPlanItem

A gap in an earlier draft: the plan only stored totals, with no way to see which specific paths were excluded, or to detect that a path's inclusion/exclusion changed between two plan versions. `BackupPlanItem` is the per-path line item a plan is actually built from:

```text
id
backup_plan_id
storage_item_id
classification_id
decision
size_bytes
created_at
```

`decision` mirrors the classification at plan-build time:

```text
INCLUDED
EXCLUDED
UNKNOWN
```

`classification_id` is captured per item (not just looked up live from `StorageItem`) so that if a path's classification changes after the plan was built, the plan still reflects what was true when it was reviewed — the plan is a snapshot, not a live view.

```text
BackupPlan
 └── has many BackupPlanItems
        └── belongs to StorageItem
        └── belongs to Classification
```

---

## 11. BackupDestination

Represents the remote destination used by the backup engine.

The product wraps restic rather than implementing its own backup protocol.

### Supported destination types

```text
S3
Backblaze B2
Cloudflare R2
Wasabi
MinIO
Hetzner Object Storage
```

The exact supported set depends on what restic supports.

### Core attributes

```text
id
user_id
name
type
configuration
created_at
updated_at
```

Credentials must be encrypted at rest.

The domain model should not expose destination secrets to ordinary application code or UI responses.

---

## 12. Backup

Represents an executed backup operation.

A Backup is created from a BackupPlan (specifically, its included `BackupPlanItem` rows) and executed through the backup engine.

Conceptually:

```text
BackupPlan → BackupPlanItems (INCLUDED)
    ↓
Backup
    ↓
restic
```

### Core attributes

```text
id
backup_plan_id
backup_destination_id
status
started_at
completed_at
snapshot_id
bytes_processed
error
created_at
updated_at
```

Possible states:

```text
PENDING
RUNNING
SUCCEEDED
FAILED
```

Database dumps are produced before the relevant backup operation for detected databases.

The backup engine itself does not perform classification.

---

## 13. Database Backup

Database handling should remain logically distinct from raw persistent-volume backup.

For detected databases:

```text
PostgreSQL → pg_dump
MySQL/MariaDB → mysqldump
```

The resulting dump is included in the backup.

This allows verification to test database dump integrity independently of the raw filesystem data.

The initial implementation may represent database backup metadata as part of `Backup` rather than introducing a separate entity.

A dedicated entity should only be introduced if implementation complexity requires it.

---

## 14. Restore

Represents a restore operation from a completed Backup.

Restore is always safe by default.

### Core rule

Restores go into a **fresh location alongside the original**.

Never overwrite the original data in-place by default.

### Restore selection

```text
Database
Persistent files
```

Cache is not a restore option because cache data was intentionally excluded from backup.

### Possible states

```text
PENDING
RUNNING
SUCCEEDED
FAILED
```

### Core attributes

```text
id
backup_id
status
target
started_at
completed_at
error
created_at
updated_at
```

---

## 15. VerificationRun

Represents an actual test of whether a backup can be recovered.

Verification consists of two distinct concepts:

```text
Integrity check
Verified restore test
```

An integrity check verifies backup data integrity.

A verified restore actually restores the data into a scratch environment, starts the application, waits for health, and tears it down.

### Verification flow

```text
Backup
  ↓
Restore into scratch environment
  ↓
Start container
  ↓
Health check
  ↓
Tear down
  ↓
VerificationRun
```

For a Proxmox host with an associated `DiskLayoutAdvisory` (§17) in `EXECUTED` status, the restore-safety procedure check (`verification-model.md` §3) also runs as part of this flow.

### Core attributes

```text
id
backup_id
type
status
started_at
completed_at
recovery_time_seconds
restore_safety_passed
error
created_at
updated_at
```

`restore_safety_passed` is nullable — null when no `DiskLayoutAdvisory` applies to this host, true/false when it does. This is what lets `RecoveryScore` (§16) know whether to score that component at all.

Possible types:

```text
INTEGRITY
RESTORE
```

Possible states:

```text
PENDING
RUNNING
PASSED
FAILED
```

---

## 16. RecoveryScore

Represents the user-facing assessment of recovery readiness.

The score is derived from verification and backup state rather than being manually entered.

The initial weighted components are:

```text
Backup completed                    20
DB dump integrity                   20
Persistent volumes backed up        20
Cache correctly excluded            10
Restore-safety procedure verified   10
Verified restore test passed        20
```

The denominator remains 100 by folding the Proxmox-specific component into verified restore when it does not apply (i.e. no `DiskLayoutAdvisory` exists for this server).

### Modifiers

```text
Staleness cap
Unknown-data penalty
```

### Core attributes

```text
id
server_id
verification_run_id
score
unknown_penalty
staleness_capped
calculated_at
```

The score calculation should be implemented as a domain/service layer rather than scattered across controllers or UI components.

---

## 17. DiskLayoutAdvisory

The Disk Layout Advisor is not a separate backup system.

An earlier draft of this document described the advisory only narratively, with no persisted structure — but `RecoveryScore`'s restore-safety component (§16) needs to know, at scoring time, whether an advisory exists for a host and what state it's in. `DiskLayoutAdvisory` is a real entity for exactly that reason.

It is generated from classification output:

```text
CACHE
  +
Proxmox guest
  +
CACHE resides on backup-included disk
       ↓
DiskLayoutAdvisory generated
```

### Core attributes

```text
id
storage_item_id
server_id
status
estimated_size_reduction_bytes
script
generated_at
reviewed_at
executed_at
created_at
updated_at
```

### Status values

```text
GENERATED    the script has been produced but not yet reviewed by the user
REVIEWED     the user has viewed the script
EXECUTED     the user has confirmed they ran the migration manually
```

The v1 implementation generates a reviewable shell script and lets the user mark it executed once they've run it manually. It does **not** automatically modify Proxmox, and `status` never transitions to `EXECUTED` without explicit user confirmation.

### Generated procedure

```text
1. Create new disk
2. Mark disk backup=0
3. Format and mount disk
4. Stop affected containers
5. Move cache data
6. Bind-mount cache path
7. Restart containers
```

The advisory is therefore a downstream consumer of classification rather than another classification state, and its `status` is what `VerificationRun.restore_safety_passed` (§15) and `RecoveryScore` (§16) key off of — a `GENERATED`-but-not-`EXECUTED` advisory means the restore-safety component simply doesn't apply yet, the same as if no advisory existed.

---

## 18. Entity relationship summary

```text
User
 │
 ├── ClassificationRule (user-scoped)
 │
 ├── Server
 │    │
 │    ├── HostFact
 │    │
 │    ├── Application
 │    │      │
 │    │      └── StorageItem
 │    │
 │    ├── StorageItem
 │    │      │
 │    │      ├── Classification
 │    │      │
 │    │      └── DiskLayoutAdvisory
 │    │
 │    ├── BackupPlan
 │    │      │
 │    │      └── BackupPlanItem
 │    │             │
 │    │             └── Backup
 │    │                    │
 │    │                    ├── Restore
 │    │                    │
 │    │                    └── VerificationRun
 │    │                           │
 │    │                           └── RecoveryScore
 │    │
 │    └── (DiskLayoutAdvisory, shown above under StorageItem)
 │
 └── BackupDestination
```

---

## 19. Responsibility boundaries

The following boundaries should remain explicit.

### Discovery

Answers:

> What exists on the host?

```text
Server → HostFact
Server → Application
Server → StorageItem
```

### Classification

Answers:

> What kind of data is this, and how sure are we?

```text
StorageItem → Classification
ClassificationResolution → ClassificationRule (user-scoped)
```

### Backup planning

Answers:

> What should we back up?

```text
Classification → BackupPlan → BackupPlanItem
```

### Backup engine

Answers:

> How do we back it up?

```text
BackupPlanItem (INCLUDED) → restic → Backup
```

### Restore

Answers:

> How do we safely recover it?

```text
Backup → Restore
```

### Verification

Answers:

> Does recovery actually work?

```text
Restore → VerificationRun
DiskLayoutAdvisory → VerificationRun.restore_safety_passed
```

### Recovery Score

Answers:

> How confident should the user be in their recovery state?

```text
Backup + Classification + VerificationRun → RecoveryScore
```

---

## 20. Phase 1 implementation boundary

Phase 1 should establish the Laravel application and the domain foundation without implementing the complete product.

The initial implementation should prioritize:

```text
User
Server
HostFact
Application
StorageItem
Classification
ClassificationRule
```

Later entities can be introduced with their corresponding roadmap phases:

```text
Phase 2–3:
  Server
  HostFact
  Application
  StorageItem

Phase 4:
  Classification
  ClassificationRule
  ClassificationResolution

Phase 4.5:
  DiskLayoutAdvisory

Phase 5–6:
  BackupPlan
  BackupPlanItem
  BackupDestination
  Backup

Phase 7:
  Restore

Phase 8:
  VerificationRun
  RecoveryScore
```

The exact migration/model structure may change during implementation as real requirements emerge.

The domain model is a boundary, not a commitment to prematurely implement every future feature.

---

## 21. Architectural invariants

The following rules must remain true throughout implementation:

1. **Classification is independent from backup execution.**
2. **Backup planning consumes classification output; it does not classify data.**
3. **UNKNOWN data is never silently excluded.**
4. **Confidence numbers never determine classification behavior by themselves.**
5. **SSH is an implementation of `ServerExecutor`, not a domain dependency.**
6. **The backup engine uses restic rather than implementing a backup protocol.**
7. **Restore is non-destructive by default.**
8. **Cache classification does not automatically imply Proxmox behavior; host context determines whether a `DiskLayoutAdvisory` is generated.**
9. **Verification distinguishes integrity from actual restore testing.**
10. **Recovery Score is derived from observable backup and recovery state.**
11. **v1 classification is deterministic; no ML dependency exists, for either global or user-scoped rules.**
12. **The product remains a layer above Docker/PaaS platforms rather than becoming a deployment engine.**
13. **User-scoped classification rules are never promoted to global rules automatically.**
14. **A `DiskLayoutAdvisory` never reaches `EXECUTED` status without explicit user confirmation.**

These invariants should be treated as the architectural contract for subsequent phases.
