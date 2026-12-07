---
layout: home
title: Storvanta
description: 'Intelligent, storage-aware backups for Docker and Proxmox VM/LXC disks. See what can be safely excluded, reduce backup overhead, and verify that your recovery process works.'
hero:
  name: Storvanta
  text: 'Verified recovery, not a smaller backup.'
  tagline: 'Classify storage before you back it up, and verify you can restore it before you need to.'
  image:
    src: /screenshots/dashboard.png
    alt: 'Storvanta dashboard — backup savings, server and run status, and the last verified restore at a glance'
  actions:
    - text: Get Started
      link: /start/quick-start
      primary: true
    - text: How it works
      link: /start/what-is-storvanta
    - text: GitHub
      link: https://github.com/mdahamshi/stratum
features:
  - title: Classify before you back up
    details: 'Storvanta classifies every Docker volume and bind mount as persistent, regeneratable, derived, or not-backable before a backup plan is built, so you know exactly what''s included.'
    link: /concepts/data-nature-vs-tier
  - title: Smaller backups, automatically
    details: 'Disposable data such as caches, transcode outputs, and node_modules are excluded during classification, meaning restic never sees or backs up unnecessary bytes.'
    link: /using/what-gets-backed-up
  - title: Every restore is proven
    details: 'Each restore lands in a fresh location alongside the original and is scored 0–100 as a Recovery Score, giving you confidence the backup is actually recoverable.'
    link: /trust/recovery-score
  - title: Nothing gets guessed
    details: 'UNKNOWN data nature or confidence tier blocks plan finalization by design; no path is silently included or excluded until a decision is recorded.'
    link: /concepts/why-unknown-blocks-finalization
  - title: SSH-only, no agent
    details: 'All host interaction goes through a dedicated non-root SSH user via the ServerExecutor abstraction; there is no agent, no live Proxmox API, and no root-level access.'
    link: /using/ssh-keys
  - title: Any S3-compatible destination
    details: 'Backups can be sent to any S3-compatible storage: S3, B2, R2, Wasabi, MinIO, Hetzner, or RustFS — whatever restic already speaks.'
    link: /using/storage-and-repositories
---

## The problem

Backups that succeed but cannot be restored waste time and money. Paying to store caches, transcode outputs, and node_modules inflates backup size and cost for no recovery value.

## How it works

### Pipeline

```mermaid
flowchart LR
  A[Discover] --> B[Classify]
  B --> C[Plan]
  C --> D[Backup]
  D --> E[Verify]
  E --> F[Recovery Score]
```

### Six steps

1. Generate a deploy key
2. Add a server
3. Classify what the scan found
4. Finalize and enable the plan
5. Pick where backups go
6. Run your first backup

## Demo

<img src="/screenshots/dashboard.png" width="720" height="578" alt="Storvanta dashboard — backup savings, server and run status, and the last verified restore at a glance" />

<img src="/screenshots/recovery-score.png" width="720" height="578" alt="Recovery Score 100/100 — a verified restore with per-check results and RTO" />

::: warning TODO - demo captures needed
- Classification review screen — app page: Servers -> Classifications
- Plan finalization cards — app page: Servers -> Plan
:::

## Quick start

```bash
git clone https://github.com/mdahamshi/stratum.git
cd stratum
docker compose up -d
```

Full walkthrough: [Quick start](/start/quick-start)

## Who it is for

Homelabbers and small teams running Docker or Proxmox hosts over SSH.

Not for:
- PaaS
- restic GUI
- Proxmox competitor
- managed control plane

## Honest status

Early v0.1 — see [known limitations](/known-limitations).

## CTA

- [Docs](/start/what-is-storvanta)
- [GitHub](https://github.com/mdahamshi/stratum) (invite a star)
- [roadmap](https://github.com/mdahamshi/stratum/tree/main/docs/roadmap.md)
