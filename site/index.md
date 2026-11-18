# Stratum

Stratum is a storage-aware backup and recovery platform built around one idea: classify
storage before you back it up, and verify you can restore it before you need to — the
result expressed as a Recovery Score (0–100) you can show a client. It connects to your
servers over SSH (never as root), discovers every Docker volume and bind mount, classifies
each path as persistent, regeneratable, derived, or not-backable with a confidence tier
and a reason for every decision, then builds a backup plan that excludes disposable data
(caches, transcode outputs, `node_modules`) so restic never sees it. Every restore lands in
a fresh location alongside the original — never in-place — so the verified restore, not the
smaller backup, is what you actually sell.

## How the pipeline fits together

```mermaid
flowchart LR
  A[Discover] --> B[Classify]
  B --> C[Plan]
  C --> D[Backup]
  D --> E[Verify]
  E --> F[Recovery Score]
```

## Start here

- [What is Stratum](/start/what-is-stratum)
- [Quick start](/start/quick-start)