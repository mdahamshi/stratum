# Deploy Runbook

## 15f — Deploy = Human Gate

The Jenkins pipeline ends after the GHCR push. Deploy is a **deliberate manual promote**, not an auto-deploy on merge. Two paths:

- **Jenkins input step**: The pipeline pauses and waits for a human to click "Continue" in the Jenkins UI.
- **Deliberate Coolify redeploy**: An operator triggers a manual Coolify redeploy via the web UI or API.

In both cases, the Coolify webhook is called, Coolify pulls `:latest` from GHCR and swaps containers. No auto-deploy on merge.

## 15g — Migrations on Deploy

The Coolify **pre-deployment/deploy command** runs:

```bash
php artisan migrate --force
```

**Before** the container swap. This is critical: running migrations inside the container entrypoint (at boot, alongside web + Horizon + scheduler) would cause a race condition — multiple concurrent migrations attempting to lock tables at the same time. By running it as a pre-deploy command on the host before the new container starts, only one migration instance runs at a time, against the shared PostgreSQL instance.

## 15g — Rollback

Coolify redeploys a previous SHA tag. The `docker-build-push.sh` script pushes both `:latest` and `:<short-sha>`. To roll back, reference the concrete tag form — either:

- **Coolify API**: POST to the app's redeploy endpoint with the desired `:<short-sha>` docker image tag, or
- **Coolify UI**: select a previous deployment tag from the UI.

In both cases, the concrete `:<short-sha>` tag pushed by `docker-build-push.sh` is referenced, never `:latest`.

## 15g — Operator Setup Items

| Item | Description | Source |
|---|---|---|
| **GHCR PAT for Jenkins** | Scope: `write:packages`. Used by the Jenkins pipeline to push the Docker image to `ghcr.io`. | User-provided at setup |
| **Coolify GHCR pull credential** | The Coolify host needs credentials to pull private `ghcr.io` images. Add as a Coolify registry credential with a PAT scoped to `read:packages`. | User-provided at setup |
| **Coolify webhook URL + token** | Endpoint and token the Jenkins pipeline (or operator) calls to trigger the Coolify redeploy. | User-provided at setup |
| **APP_KEY generation** | Run `php artisan key:generate --force` outside the repo. The generated key is never committed to version control. Add to Coolify env vars. | Generated once, user-provided |

## What Runs Where

| Component | Role | Queues / Schedules |
|---|---|---|
| **app** | php-fpm + nginx | — |
| **horizon** | Queue worker | `default`, `discovery`, `backup`, `restore`, `cleanup`, `verification` |
| **scheduler** | Scheduled tasks | `schedule:work` |
| **postgres** | Primary data store | — |
| **redis** | Queue broker + cache | — |
