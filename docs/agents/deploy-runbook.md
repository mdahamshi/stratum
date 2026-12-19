# Deploy Runbook

## 15f — Deploy = Human Gate

Images are built and pushed by the **GitHub Actions docker workflow** (`.github/workflows/docker.yml`): a `v*` tag produces `ghcr.io/storvanta/stratum:vX.Y.Z` plus a short-SHA tag and `stable`, and a push to `main` produces `latest` plus a short-SHA tag. **Jenkins is PARKED as of 2026-11-22** — its config is kept, not deleted, but it is no longer the build lane. Deploy is a **deliberate manual promote**, not an auto-deploy on merge. Two paths:

### First-rehearsal (Docker Compose resource + build-on-host)

- Coolify resource type: **Docker Compose** pointing at `docker-compose.yml` in the repo.
- Coolify builds the image on the host (no GHCR credentials needed).
- No `GHCR_REPO` or `STRATUM_TAG` env vars required in Coolify.
- Operator triggers deploy via Coolify UI/webhook; Coolify runs `docker compose build` and swaps containers.
- **Zero-config first boot:** Coolify generates the domain (`SERVICE_URL_APP_8080`), `APP_KEY` (`SERVICE_REALBASE64_32_APPKEY`), and DB/Redis passwords (`SERVICE_PASSWORD_64_*`); nothing hand-typed.
- **Notes:**
  1. Any `${VAR:-default}` can be overridden from Coolify's env UI.
  2. `APP_URL` fallback — if the generated `SERVICE_URL` value lacks a scheme in your Coolify version, set `APP_URL` explicitly in Coolify env.
  3. One-time local `.env` sync for existing docker-stack users — copy the new `.env.example` `SERVICE_*` block and fill real local values, otherwise the next local `docker compose up` loses DB auth against the existing volume.
  4. **Entrypoint round-trip:** Never write an empty list (`entrypoint: []`) in a Coolify-deployed compose — Coolify's Symfony Yaml re-dump turns `[]` into `{}` and docker compose validation fails with 'must be a null'. Use non-empty forms like `entrypoint: ["php"]` with `command: ["artisan", "horizon"]` (concatenates to the identical `php artisan horizon` exec).
  5. **Benign build-time SERVICE_URL warnings:** Build-time warnings of the form 'The "SERVICE_URL_APP_8080" variable is not set' during the build phase are benign: Coolify's build-time env carries only base-form `SERVICE_URL` vars; the full set including port-suffixed pairs is injected into the runtime env used by `compose up`, and generated values persist across deployments.
  6. **Domain configuration:** `SERVICE_URL_APP_8080` is generated only when the resource has a domain configured (or a wildcard domain is set on the server) — configure the domain on the app service in Coolify; if `APP_URL` resolves blank, set `APP_URL` explicitly per the fallback note above.
  7. **No published ports in the Coolify path:** Routing goes through the proxy via the Domains config on the app service with internal port 8080; the local port mapping lives in `docker-compose.override.yml`, which bare `docker compose up` auto-loads and Coolify's explicit `-f` invocation ignores.
  8. **Migrations are a one-shot compose service (`migrate`)** that runs `php artisan migrate --force` once per stack-up; `app`, `horizon` and `scheduler` start only after it completes successfully, so a failed migration blocks startup instead of producing 500s; no release-command field entry is needed in Coolify.

### Steady-state (GHCR promote)

- Coolify resource type: **Docker Compose** pointing at `docker-compose.prod.yml` in the repo.
- The **GitHub Actions docker workflow** builds and pushes the image: a `v*` tag yields `ghcr.io/storvanta/stratum:vX.Y.Z` plus a short-SHA tag and `stable`, and a push to `main` yields `latest` plus a short-SHA tag. The promote mechanics carry over verbatim (audit a build, promote via `STRATUM_TAG` to the audited short SHA or the released tag, rollback to the previous tag). `STRATUM_TAG` unset falls back to `stable` (the last release); rollback still never references `:latest`.
- Operator sets `STRATUM_TAG` in Coolify env vars to the short SHA of the audited build (promote) or the previous SHA (rollback).
- Coolify webhook pulls the tagged image and swaps containers.
- The prod sidebar version displays the promoted image tag (`STRATUM_TAG`); the first-rehearsal/dev resource falls back to Coolify's `SOURCE_COMMIT` (shortened to 7 characters when it is a full SHA).
- Env vars the operator must set in Coolify: the first-rehearsal list **plus** `GHCR_REPO` and `STRATUM_TAG`.
In both cases, no auto-deploy on merge — a human clicks.

## 15g — Migrations on Deploy

Migrations run via a **one-shot compose service** (`migrate`) defined in both `docker-compose.yml` and `docker-compose.prod.yml`. The service:

- Runs `php artisan migrate --force` exactly once per stack-up
- Has `restart: "no"` so it never retries on failure
- Depends on `postgres` being healthy
- Carries `exclude_from_hc: true` (Coolify's documented field for one-shot services)

All three app roles (`app`, `horizon`, `scheduler`) depend on `migrate` with `condition: service_completed_successfully`. This guarantees migrations complete before any role starts — a failed migration blocks the entire stack instead of producing 500s on web routes. No Coolify release-command field entry is needed.

### Contract migration: one-way orphan purge

The `backup_repositories` contract migration (ADR 0006 decision 9) deletes pre-contract orphan backups and restores — rows with no `repository_id` — and has an **empty `down()`**. This is a **one-way** change. **Take a database backup before the first deploy that runs it**; the purge cannot be undone by rolling back the image.

## 15g — Rollback

Coolify redeploys a previous SHA tag. The `docker-build-push.sh` script pushes both `:latest` and `:<short-sha>`. To roll back, reference the concrete tag form — either:

- **Coolify API**: POST to the app's redeploy endpoint with the desired `:<short-sha>` docker image tag, or
- **Coolify UI**: select a previous deployment tag from the UI.

In both cases, the concrete `:<short-sha>` tag pushed by `docker-build-push.sh` is referenced, never `:latest`.

## Docs site (VitePress)

- **Resource type:** Coolify **Docker Compose** resource pointing at `docker-compose.docs.yml` in the repo.
- **Build:** build-on-host (no GHCR image path). Coolify runs `docker compose build` on the host using `site/Dockerfile`.
- **Domain:** configured externally in the Coolify UI on the `docs` service (same wildcard-server note as existing note 6 — a domain/wildcard must be configured for routing to work).
- **Routing:** Coolify's proxy routes the externally-set domain to internal port 80 on the `docs` service. No published ports in the compose file.
- **Environment:** zero env vars required (no `SERVICE_*` generation, no app secrets).
- **Trigger:** webhook/auto-deploy is the operator's Coolify-side choice; no repo-side deploy wiring.
- **Rollback:** redeploy. Build-on-host has no SHA tags; content lives in git history — redeploy the desired commit/ref from Coolify.

## 15g — Operator Setup Items

| Item | Description | Source |
|---|---|---|
| **GHCR PAT (Jenkins, parked)** | Scope: `write:packages`. Retained for the parked Jenkins config; Jenkins is PARKED as of 2026-11-22 and is no longer the active build lane. | User-provided at setup |
| **Coolify GHCR pull credential** | The Coolify host needs credentials to pull private `ghcr.io` images. Add as a Coolify registry credential with a PAT scoped to `read:packages`. | User-provided at setup |
| **Coolify webhook URL + token** | Endpoint and token the operator (or the parked Jenkins pipeline) calls to trigger the Coolify redeploy. | User-provided at setup |
| **APP_KEY generation** | Run `php artisan key:generate --force` outside the repo. The generated key is never committed to version control. Add to Coolify env vars. | Generated once, user-provided |

## What Runs Where

| Component | Role | Queues / Schedules |
|---|---|---|
| **app** | php-fpm + nginx | — |
| **docs** | nginx (VitePress static site) | — |
| **horizon** | Queue worker | `default`, `discovery`, `backup`, `restore`, `cleanup`, `verification` |
| **scheduler** | Scheduled tasks | `schedule:work` |
| **postgres** | Primary data store | — |
| **redis** | Queue broker + cache | — |

## 2026-12-19 org move

The repo moved to the `storvanta` GitHub organization. Images publish to `ghcr.io/storvanta/stratum` from now on; a first publish creates a new GHCR package that defaults to **private** - flip it to public (or give the Coolify `read:packages` credential access to the new org's package) before anything relies on anonymous pulls, and update `GHCR_REPO` in Coolify to `storvanta/stratum`. The old `ghcr.io/mdahamshi/stratum` package keeps its archived images and stops receiving new builds.