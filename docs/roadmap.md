# Storage-Aware Backup & Recovery Platform — Full Roadmap

## The product, one line

> A storage-intelligence layer that tells you what data on your host actually needs backing up, makes your existing backup tools (restic, vzdump/PBS) smaller and faster by excluding what doesn't, and proves you can recover it.

Not a PaaS. Not a restic GUI. Not a Proxmox competitor. The thing none of those touch: **classify storage before backing it up — at every layer that backs it up — and verify recovery before you need it.**

## The origin insight, and why it generalizes

This started from a concrete, personal observation: separating Jellyfin/Docker cache onto its own volume, excluded from vzdump, made PBS incremental backups dramatically smaller — because vzdump/PBS incremental backups work off a **block-level dirty-bitmap**, not file awareness. A cache directory that churns constantly looks identical to real data changing, so disposable bytes silently bloat every incremental backup forever.

That's not a one-off quirk — it's a well-documented, recurring complaint on the Proxmox forums, with no good tooling around it. The existing workaround (mark a disk `backup=0` in the VM's Hardware tab) is manual, easy to miss, and genuinely dangerous on restore: LXC mount points get wiped on restore if excluded, and VM disk-exclude behavior confuses people badly enough that there are dozens of forum threads asking "wait, did I just lose that data?" Nothing detects *which* paths are safe to exclude, and nothing automates the restore side safely.

So the classification engine isn't just a Docker-volume feature — it's a layer that pays off wherever block- or file-level backup tools can't tell disposable data from real data. That's Docker hosts (restic), and it's Proxmox VMs (vzdump/PBS) at the same time, with the same underlying engine.

## Who this is actually for

Homelabbers already have free, well-liked tools (Zerobyte, raw restic/Kopia, vzdump/PBS itself) and are price-resistant by nature — don't lead with them. The real buyer is:

- Small agencies and freelance devs running client sites on VPSs, who need to *tell a client* their backups work
- MSPs managing a handful of servers where "did we actually test this restore" is a liability question, not a hobby preference
- Anyone running Docker-on-Proxmox (a very common homelab/small-business pattern) whose vzdump/PBS backups have quietly grown huge and slow for reasons they can't diagnose
- Anyone running a self-hosted PaaS (Coolify, Dokploy) in a small-business context where downtime has a cost

Lead the pitch with **recovery confidence**, not storage savings. The storage-waste dashboard is the eye-catching screenshot; the recovery score and verified restore are what someone actually pays for. But "your PBS backups are 4x bigger than they need to be, and here's exactly why" is a genuinely strong hook for the Proxmox-homelab segment specifically — it's their own pain, in their own words, back from the forums.

## Architecture decision: SSH-only for v1, no agent yet

Resist building a Go agent until you have a concrete reason (continuous background monitoring, or SSH becoming a real bottleneck). An agent means cross-compilation, an update mechanism, a secure comms channel, and a second language to maintain — none of which teaches you anything about whether classification accuracy or verified restore convinces anyone to pay. Build behind one abstraction so the swap is painless later:

```
interface ServerExecutor {
    public function execute(Server $server, string $command): CommandResult;
}
```

v1 implementation: `SshServerExecutor`. Add `AgentServerExecutor` only when a real need forces it (see Phase 13).

Stack: PHP 8.5 / Laravel 13 / Livewire 3 / Tailwind / PostgreSQL / Redis / Horizon / Pest / Larastan / Pint — same as before, this part doesn't need to change.

---

## Phase 0 — Spec (2–3 days)

```
docs/
├── architecture.md
├── classification-model.md   ← this is the actual IP
├── backup-model.md
├── verification-model.md
└── roadmap.md
```

Write down the classification confidence model and the recovery score formula before writing code — these are the two things a competitor can't easily copy if you get them right early.

## Phase 1 — Dev environment (Week 1)

Standard Laravel setup, Docker Compose for local dev:
```
platform/
├── app
├── worker
├── postgres
├── redis
└── mailpit
```
Ships eventually as a single container the user runs alongside their existing PaaS — low switching cost, not a platform migration.

## Phase 2 — Host connection (Week 1)

```
Servers
[+ Add Server]

Name / Hostname / SSH Port / SSH User / SSH Key
```
On connect, run `uname`, `docker version`, `docker info`, `df`, `lsblk`, `findmnt`. Store OS, kernel, Docker version, disk layout. This is identical to what you'd need for any host-management tool — nothing novel here, just get it working.

## Phase 3 — Storage discovery (Week 2)

Inventory everything:
```
docker inspect   → containers, mounts, images
du               → sizes
find / stat      → file-level detail for classification signals
```
Output:
```
Volume            Size      Mounted by       Path
myapp_data        12.4 GB   myapp-web        /data
myapp_cache       86 GB     myapp-web        /cache, /.cache, /tmp
postgres_data      3.1 GB   myapp-db         /var/lib/postgresql/data
```

## Phase 4 — Classification engine (Weeks 2–5) — the core IP

Deterministic rules first, no ML. Every classification carries a confidence level and a reason — never silently guess on data that matters:

```
CONFIDENT  → known path, known app, high certainty
LIKELY     → heuristic match, ask for confirmation on first backup
UNKNOWN    → no signal, always ask, never auto-exclude
```

Example:
```
/cache
Classification: CACHE
Confidence: 98%
Reason: Known Jellyfin cache path

/data/foo
Classification: UNKNOWN
Confidence: 42%
[Mark as persistent] [Mark as cache]
```

**Curate, don't crowdsource, for v1.** Hand-write rules for a fixed list of ~25 apps before launch — this is a finite, doable task and it's what your homelab is for:

```
Databases:   PostgreSQL, MySQL/MariaDB, MongoDB, Redis
Media:       Jellyfin, Plex, Immich
Self-host:   Nextcloud, Vaultwarden, Ghost, WordPress, n8n, Gitea
*arr stack:  Sonarr, Radarr, Prowlarr, qBittorrent
Dev infra:   node_modules/.cache, .next/cache, build caches
```

Every user correction to an UNKNOWN gets logged — this becomes your rule database's growth mechanism later (Phase 13), not a v1 dependency.

## Phase 4.5 — Disk Layout Advisor (Week 5–6) — the Proxmox wedge

This is the direct product form of the origin insight, and it's what makes this more than "another restic wrapper." Once a path is classified as CACHE, don't just exclude it from your own backup — check whether the host is a Proxmox VM (`dmidecode`/`/proc/... ` signatures, or just ask on setup) and, if so, generate the concrete steps to stop it bloating vzdump/PBS too:

```
⚠ 61 GB of Jellyfin cache is on the same disk vzdump backs up.

Your last 7 PBS backups averaged 58 GB.
Moving this cache to an excluded disk could reduce that to ~14 GB.

[Generate migration script]
```

Output is a reviewable shell script, not an automatic action — this touches disk layout, it should never run unattended:
```
1. Create new disk (scsi1) on this VM, mark backup=0
2. mkfs + mount at /mnt/cache
3. Stop affected containers
4. rsync cache paths to new mount, bind-mount back into containers
5. Restart containers
```

**The restore-safety piece matters more than the migration piece.** Handle the gotcha the forums keep hitting: an excluded disk is *not* recreated from an empty state automatically and consistently across VM vs. LXC — for containers it can be wiped on restore. Document, and where possible automate, exactly what has to happen on restore (recreate the excluded disk empty, remount, let the app regenerate cache) as part of your own verified-restore flow (Phase 9), so a user restoring through your tool never rediscovers this the hard way.

v1 scope: detect + generate the script + document the restore procedure. No live Proxmox API integration yet — that's a fast-follow once this validates, not a dependency for shipping it.

## Phase 5 — Backup planner (Week 5)

```
Application
     ├── persistent ──► BACKUP
     ├── cache ───────► SKIP
     └── unknown ─────► ASK

Backup plan
Included:  318 GB
Excluded:  541 GB
Unknown:    23 GB
```

## Phase 6 — Backup engine (Weeks 5–7)

Wrap restic, don't reinvent it — it already does dedup, encryption, and speaks S3/B2/R2/Wasabi/MinIO/Hetzner:
```
Classification → Backup manifest → restic → S3-compatible destination
```
Plus `pg_dump`/`mysqldump` for detected databases before the volume snapshot.

## Phase 7 — Schedules & retention (Week 7)

```
Every day, 02:00
Retention: 7 daily / 4 weekly / 12 monthly
```
Standard job queue via Horizon: `CreateBackupJob`, `CleanupOldBackupsJob`.

## Phase 8 — Restore (Weeks 7–8)

Selective, and restored into a fresh location alongside the original — never in-place, so a bad restore can't destroy a working system:
```
☑ Database   ☑ Persistent files   ☐ Cache (never backed up anyway)
```

## Phase 9 — Verified restore + Recovery Score (Weeks 8–11) — second differentiator

This is the feature nothing at this price point has. CloudCasa proves people pay for it — at Kubernetes/enterprise pricing. Nobody's brought it to the Docker/VPS tier yet.

```
1. Spin up scratch container from the backed-up image
2. Restore volumes + db into it
3. Start container, wait for health check
4. Tear down
5. Report: ✓ verified, RTO 4m12s
```

Recovery Score — makes this legible to a non-technical client instantly:
```
RECOVERY SCORE            RECOVERY SCORE
     94/100                    41/100
Backup          ✓        Backup          ✓
Database        ✓        Database        ✗
Persistent data ✓        Persistent data ✓
Cache excluded  ✓        Restore tested  Never
Last test       ✓        Unknown data    62 GB
RTO  4m32s
```
Runs on-demand or weekly on schedule.

## Phase 10 — The demo asset (Week 11, do this before beta outreach)

Build a scripted disaster on your own homelab: deliberately corrupt a Jellyfin+Postgres stack, run recovery, film the recovery score going from 41 → 94. This is your landing page video and your first cold-outreach message to agencies — costs nothing beyond what Phase 9 already built.

## Phase 11 — Alerts & disk protection (Week 12)

Still SSH-poll based, no agent needed yet:
```
Jellyfin cache grew 35 GB in 24 hours ⚠
Disk at 85% — build cache: +21 GB, logs: +4 GB
```
Named causes, not just "disk is full."

## Phase 12 — Migration helper (Weeks 12–13)

Given classification data, moving an app to a new host is just: copy persistent volumes + db, skip cache. Lighter than a full PaaS migration feature since you're not also handling redeploy — the user's existing Coolify/Dokploy instance brings the container back up.

## Phase 13 — Security & hardening (Week 13–14)

- Encrypt SSH keys, S3 credentials at rest
- Audit log: user, action, resource, timestamp, IP, result
- Verify SSH host keys, rate-limit any exposed API

## Phase 14 — Beta (Weeks 14–16)

Target 5–10 real users, but be deliberate about the mix — don't just grab homelab Discord/Reddit people:
```
2–3 small agencies running client VPSs
2–3 solo devs/freelancers with paying clients
2–3 homelab power users (for classification edge cases, not for revenue)
```
Don't charge yet. Watch what breaks, especially classification misses on UNKNOWN paths — that log is gold.

## Phase 15 — Coolify / Dokploy detection (Month 4)

Only now, and only as an integration, never a takeover:
```
Detect Coolify/Dokploy on the host
→ read its application/container metadata for better classification signals
→ nothing about deployment itself
```
Positioning: "backup intelligence for Docker, however you deploy it" — bigger market than "switch off Coolify."

## Phase 16 — Pricing & packaging (Month 4–5)

```
Free       1 host, local backups, manual classification review
Pro        $10–20/mo — S3 backups, scheduled verification, alerts, migration helper
Business   $50–200+/mo — multiple servers, team access, audit log, policies
```
Business tier is a stretch goal for later, don't plan around it yet — validate Pro conversion first.

---

## Deliberately deferred (backlog, not roadmap)

- **Go agent** — only once continuous monitoring or SSH latency genuinely forces it
- **Community-contributed classification rules** — needs an existing user base to be worth building; curated list (Phase 4) covers this need for now
- **Teams / RBAC / SSO** — only after Business-tier customers actually ask
- **Kubernetes support** — technically a different domain, already well-served by CloudCasa/Velero at the tier that would pay for it; not a good entry point for a solo builder
- **Full Proxmox API integration** (live disk creation, automated migration execution) — Phase 4.5 ships as a generated script + documented procedure first; only automate execution once people are actually using the manual version
- **Managed/hosted control plane** — only after self-hosted Pro tier proves willingness to pay

## What you're explicitly not competing on

Zerobyte and raw restic already do "schedule + encrypt + ship to S3" well and for free. Don't try to out-UI them on that axis — you lose that fight against a free tool. You're also not trying to replace vzdump/PBS — you're making them work better. Your entire reason to exist is the layers none of them touch: classification with confidence scoring, disk-layout advice that shrinks backups at the hypervisor level, and verified recovery with a score attached.

## Timeline

| Weeks | Milestone |
|---|---|
| 1–2 | Host connection + storage discovery |
| 2–5 | Classification engine (25 curated apps) |
| 5–6 | Disk Layout Advisor (Proxmox vzdump/PBS shrink script) |
| 5–7 | Backup engine (restic wrapper) |
| 7–8 | Restore |
| 8–11 | Verified restore + Recovery Score |
| 11 | Demo asset filmed |
| 12–13 | Alerts, migration helper |
| 13–14 | Security hardening |
| 14–16 | Beta with agency/MSP-weighted cohort |

**~4 months solo** to a sellable beta with a genuinely differentiated core, versus 6+ months to reach an equivalent point rebuilding a full PaaS.

## Metrics that matter in beta

```
Classification accuracy (UNKNOWN rate trending down over time)
Average PBS/vzdump backup size reduction for Proxmox users who run the Disk Layout Advisor
Time to first successful backup
Restore success rate
Verified-restore pass rate + average RTO
% of beta users who complete at least one verified restore unprompted
Users who'd be upset if the product disappeared (proxy for real willingness to pay)
```
Don't chase GitHub stars — this product's value is provable per-server, not viral.
