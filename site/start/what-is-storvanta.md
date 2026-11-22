# What Storvanta is

Storvanta is a storage-aware backup and recovery platform built around one idea: **classify storage before you back it up, and verify you can restore it before you need to.**

It connects to your servers over SSH (never as root), discovers every Docker volume and bind mount, classifies each path as persistent, regeneratable, derived, or not-backable — with a confidence tier and a reason for every decision — then builds a backup plan that excludes disposable data (caches, transcode outputs, `node_modules`) so restic never sees it, and never wastes space or time on it. Every restore is tested into a fresh location alongside the original, and the result is expressed as a **Recovery Score** (0–100) for every restore.

> **Verified recovery, smaller backups — both from one classification.** Every restore is proven with a score ("your Postgres came back in 4m32s, 94/100"), and the backup itself shrinks because classification strips disposable data (caches, transcode outputs, `node_modules`) before restic runs — you stop paying to store data you never needed to back up.

## The five-second version

| | |
|---|---|
| **What it classifies** | Docker volumes, bind mounts, tmpfs mounts; every path gets `data_nature` (PERSISTENT / REGENERATABLE / DERIVED / NOT_BACKABLE / UNRESOLVED) plus a `tier` (EXPLICIT / CONFIDENT / LIKELY / UNKNOWN) — two separate fields that never collapse into one ([classification model](/concepts/data-nature-vs-tier)) |
| **What it backs up** | Whatever survives classification: PERSISTENT data is REQUIRED; DERIVED/NOT_BACKABLE is EXCLUDED; UNKNOWN blocks the plan until you decide ([policy matrix](/concepts/policy-matrix)) |
| **Where backups go** | Any S3-compatible destination: S3, B2, R2, Wasabi, MinIO, Hetzner, RustFS — whatever restic already speaks ([backup model](/reference/config-and-env)) |
| **How it runs** | SSH-only in v1 — one `ServerExecutor` abstraction, no agent, no live Proxmox API ([execution seam](/architecture/server-executor)) |
| **How recovery is proved** | Restores land in a fresh location next to the original, never in-place; a weekly/on-demand verified restore produces the Recovery Score ([Recovery Score](/trust/recovery-score)) |
| **What it is not** | Not a PaaS, not a restic GUI, not a Proxmox competitor, not a managed control plane ([roadmap](https://github.com/mdahamshi/stratum/tree/main/docs/roadmap.md)) |

## The first backup, in six moves

1. [Add an SSH key](/start/quick-start#_1-generate-your-deploy-key) — the app generates an Ed25519 keypair; you deploy the public key to each target server.
2. [Add a server](/start/quick-start#_2-add-a-server) — name, hostname, port, user, pick a key; submit runs a connectivity check first.
3. [Scan](/start/quick-start#_3-classify-what-the-scan-found) — probe + storage discovery runs in the background on a Horizon worker; the page polls until it flips to CONNECTED or FAILED.
4. [Review classification](/start/quick-start#_3-classify-what-the-scan-found) — resolve UNKNOWN paths, confirm LIKELY ones, override CONFIDENT if you disagree.
5. [Finalize the plan](/start/quick-start#_4-finalize-and-enable-the-plan) — Required / Excluded / Review / Unknown cards; UNKNOWN paths block finalization by design.
6. [Add a destination + run a backup](/start/quick-start#_6-run-your-first-backup) — S3-compatible bucket, retention 7 daily / 4 weekly / 12 monthly, then run or schedule (daily 02:00 default).

## Where the spec lives

The frozen domain model is in the repo's `docs/` directory — summarized here, never duplicated (duplicated docs drift):

- `docs/architecture.md` — domain model, `ServerExecutor`, host connection & discovery flow
- `docs/classification-model.md` — `data_nature`/`tier` split, rule resolution order, curated rules
- `docs/backup-model.md` — policy as a pure function, planner, schedules & retention, restore
- `docs/verification-model.md` — Recovery Score formula, restore safety
- `docs/roadmap.md` — phase build order, deployment topology, what's deliberately deferred

Read those at https://github.com/mdahamshi/stratum/tree/main/docs/ .

::: tip Start here next
[Prerequisites →](/start/prerequisites)
:::
