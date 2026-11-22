# Quick start

The first backup in six moves: register, generate a key, add a server, classify, finalize, back up. Every button name below is pulled from the actual blade views — none are aspirational.

## 1. Generate your deploy key

**Settings → SSH Keys**. Storvanta connects as a non-root SSH user, never root by default (`AGENTS.md:49-52`).

On the SSH Keys page, type a label (e.g. `laptop`) and click **Generate** — the app creates an Ed25519 keypair server-side (`resources/views/pages/settings/⚡ssh-keys.blade.php:202`, `app/Services/SshKeyGenerator.php:11`) and shows it once. Storvanta stores the private key too, encrypted at rest and hidden from every API response (`database/migrations/2026_09_06_151137_create_user_ssh_keys_table.php:19`, `app/Models/UserSshKey.php:52`); registration has already created a keypair labeled `default` for you (`docs/build-order/phase-1-host-connection-discovery.md:563-564`).

Copy the public key and drop it into `~/.ssh/authorized_keys` on your target host. Make sure the SSH user is in the `docker` group so the probe can run `docker ps`/`docker info` without sudo (`AGENTS.md:49-52`).

::: tip Next
[Add server →](#_2-add-a-server)
:::

## 2. Add a server

**Servers → Create server** (`resources/views/pages/servers/⚡create.blade.php:26`, route `servers.create` `routes/web.php:14`).

Fill in:

- Host — IP or hostname
- SSH port — defaults to `22` (`resources/views/pages/servers/⚡create.blade.php:33`)
- SSH key — pick `default` (or any registered key)
- Connect — the **Connect & Save** button runs `save()` (`:309`, `:190`)

What happens next: the **Connect & Save** action builds a transient unsaved `Server` from what you typed and runs it through `HostConnectionTester::test()` (`resources/views/pages/servers/⚡create.blade.php:206`), which executes the remote command `true` over SSH (`app/Services/HostConnectionTester.php:39`). If the check passes, `ServerDiscoveryJob` is dispatched to a Horizon worker (`resources/views/pages/servers/⚡create.blade.php:231`). The job pins the server to `CONNECTING` and clears `last_scan_error` (`app/Jobs/ServerDiscoveryJob.php:114-117`), runs the connection probe (`:119`), then pins `DISCOVERING` (`:121`) and runs the storage discovery sweep (`:123`), classification (`:126`), and — when paths were classified — the plan build (`:133-135`).

::: tip Next
[Review classifications →](#_3-classify-what-the-scan-found)
:::

## 3. Classify what the scan found

**Servers → Classifications** (`resources/views/pages/servers/⚡classifications.blade.php:21`, route `web.php:18`).

The background scan has already pulled `uname`, `docker version`, `docker info`, `df`, `lsblk`, `findmnt` over SSH (`docs/architecture.md:37-38`) and run every curated rule from `config/classification_rules.php` against the raw output.

Each path gets two labels — read both before deciding:

- **`data_nature`** — what the data is: `PERSISTENT`, `REGENERATABLE`, `DERIVED`, `NOT_BACKABLE`, `UNRESOLVED`
- **`tier`** — how sure the engine is: `EXPLICIT`, `CONFIDENT`, `LIKELY`, `UNKNOWN`

These are separate fields and never merged (`AGENTS.md:58-59`).

### Triage flow per path

| Tier | What you see | What to click |
|---|---|---|
| `EXPLICIT` / `CONFIDENT` | Auto-classified | Leave as-is; it lands in the plan |
| `LIKELY` | Rule matched but needs confirmation | **Confirm** button (`servers/classifications.blade.php:855-857`) |
| `UNKNOWN` | No rule matched — blocks finalization | **Mark persistent** / **Mark regeneratable** / **Mark not-backable** (`:913-920`) |
| Disagree with a match | Any tier | **Disagree** override — `UserClassificationCorrection`, stored separately from curated rules (`:954-970`) |

Nothing lands in a backup plan until every path is resolved. `UNKNOWN` paths block plan finalization by design (`AGENTS.md:70-71`).

::: tip Next
[Finalize the plan →](#_4-finalize-and-enable-the-plan)
:::

## 4. Finalize and enable the plan

**Servers → Plan** (`resources/views/pages/servers/⚡plan.blade.php:43`, route `web.php:19`).

The plan pulls policy from `(data_nature, tier)` — a pure function computed at plan-build time (`docs/backup-model.md §1`, `AGENTS.md:66-67`). Policy is never stored as its own entity; it derives from the classification, so it can't drift.

Enable the plan (enabled defaults to true), then set the nightly cron:

```
0 2 * * *
```

(`servers/plan.blade.php:986-989`).

Click **Finalize plan** (`:302-325`). If any path is still `UNKNOWN`, `PlanBlockedException` fires (`:316-318`) — go back to step 3.

Once finalized, **Run backup now** (`:1129-1132`, `:1371`) dispatches `RunBackupPlanJob` to the `redis-long` queue via Horizon (`:407`). Check **Queue health** (`:386-390`) if it seems stuck — backups are long and SSH-heavy; they must run in a worker, never in the request cycle.

::: tip Next
[Add a destination →](#_5-pick-where-backups-go)
:::

## 5. Pick where backups go

**Backups → Destinations** (`resources/views/pages/backups/⚡destinations.blade.php:35`, route `web.php:31`).

Click **Add Destination** (`:1263-1264`). Defaults are prefilled — change only what you need:

- Driver — S3-compatible (`:133`)
- `keep_daily` — 7 (`:147`)
- `keep_weekly` — 4 (`:148`)
- `keep_monthly` — 12 (`:151`)

Click **Create destination** (`:1383-1385`), then **Test** (`:1591`) to verify credentials and connectivity before relying on it.

::: tip Next
[First backup →](#_6-run-your-first-backup)
:::

## 6. Run your first backup

Back on **Servers → Plan**, click **Run backup now**. The job goes to Horizon's `redis-long` queue; the restic image (`restic/restic:0.19.1`, `Dockerfile:41`) runs inside an ephemeral container. Watch queue health until it completes, then check the Recovery Score on the server show page.

## What this page deliberately leaves out

- **Restore procedure** — restores are never in-place; they land in a fresh location alongside the original (`AGENTS.md:81-82`). Documented later, after v1 restore builds.
- **Disk Layout Advisor** — output is a reviewable script, never auto-executed (`AGENTS.md:85-86`). Not part of the six-move flow yet.
- **Coolify/Dokploy detection** — Phase 15 integration; not a deployment feature (`docs/roadmap.md:284-291`).

::: tip Next
[What is Storvanta →](/start/what-is-storvanta)
:::
