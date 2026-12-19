# Install

Two supported shapes, both verified against files in the repo: local dev, and the Docker Compose stack (dev and prod variants). Phase 15 (Coolify/Dokploy *detection* inside the app) is a Month-4 integration, not a finished one-click deploy — this page documents only what the repo actually contains.

## Option A — local dev

1. **Clone and install PHP dependencies**

   ```bash
   git clone https://github.com/storvanta/stratum.git
   cd stratum
   composer install
   ```

2. **Create `.env`**

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   Set at minimum: `DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6379`, `APP_URL=http://localhost:8000` (`.env.example:27-32, 60-62, 8-9`).

3. **Run migrations**

   ```bash
   php artisan migrate
   ```

4. **Start Redis** (dev value `.env.example:57-59`):

   ```bash
   docker run -d --name stratum-redis -p 6379:6379 redis:alpine
   ```

5. **Start the workers** — each in its own terminal:

   ```bash
   php artisan horizon          # consumes every queue (config/horizon.php:197-275)
   php artisan schedule:work    # nightly backups + 03:30 retention cleanup (docs/backup-model.md:3.1-3.2)
   ```

   Or run the scheduler via cron: `* * * * * php artisan schedule:run` (`docs/roadmap.md:328`).

6. **Serve the app**: `php artisan serve` (or Laravel Sail). Log in, register — registration auto-generates an SSH keypair labeled `default` (`docs/build-order/phase-1-host-connection-discovery.md:563-564`).

7. **Add a server** on the Servers page. It will sit in `CONNECTING` until a Horizon worker completes the background scan — that's expected (`docs/roadmap.md:333-334`).

## Option B — Docker Compose

`docker-compose.yml` builds one image (the `Dockerfile`, `serversideup/php:8.5-fpm-nginx`) and runs it as three roles, selected by command override (`Dockerfile:62-70`):

| Service | Role | Command |
|---|---|---|
| `app` | Web (nginx + php-fpm via s6-overlay, `:8080`) | default command |
| `horizon` | Queue worker | `php artisan horizon` (`docker-compose.yml:64-71`) |
| `scheduler` | Scheduled jobs | `php artisan schedule:work` (`docker-compose.yml:88-95`) |
| `migrate` | One-shot release step | `php artisan migrate --force` (`docker-compose.yml:113-125`) |
| `redis` | Queue / sessions / Horizon | `redis:7-alpine` (`docker-compose.yml:127-130`) |
| `postgres` | Database | `postgres:16-alpine` (`docker-compose.yml:137-140`) |

`app`, `horizon`, and `scheduler` wait on `postgres` and `redis` being healthy, and on `migrate` completing (`docker-compose.yml:51-56`, `64-80`, `88-110`). Every interpolated env var is validated to resolve from `.env.example` (`docker compose -f docker-compose.yml --env-file .env.example config --quiet`, `docker-compose.yml:13-14`).

Key env vars (`docker-compose.yml:18-40`, mirroring `.env.example`):

- `APP_KEY=base64:${SERVICE_REALBASE64_32_APPKEY}`
- `DB_*` / `REDIS_*` — `DB_HOST=postgres`, `REDIS_HOST=redis` inside the stack (never `127.0.0.1` in production, `.env.example:54-56`)
- `QUEUE_CONNECTION=redis` — backups are long and SSH-heavy; they must run in a worker, never in the request cycle (`.env.example:43-45`)
- `BACKUP_RESTIC_IMAGE=restic/restic:0.19.1` (`.env.example:89`)

Run it:

```bash
docker compose up -d
```

### Prod variant

`docker-compose.prod.yml` is identical except it pulls the image instead of building it — `ghcr.io/${GHCR_REPO}:${STRATUM_TAG:-stable}`, no `build` key (`docker-compose.prod.yml:48`). The GitHub Actions docker workflow (`.github/workflows/docker.yml`) builds and pushes images: a `v*` tag yields `vX.Y.Z` + a short SHA and tags `stable`; a push to `main` yields `latest` + a short SHA. `stable` follows releases only, so an unset `STRATUM_TAG` falls back to the last release instead of an untracked main build (`docker-compose.prod.yml:14`). The operator sets `STRATUM_TAG` to the audited short SHA or release tag; rollback is setting it to the previous SHA (never `:latest`). Validate with `docker compose -f docker-compose.prod.yml --env-file .env.example config --quiet` (`docker-compose.prod.yml:16-18`).

## What is NOT finished here

- **Coolify/Dokploy one-click deploy.** Phase 15 (`docs/roadmap.md:284-291`) adds *detection* of Coolify/Dokploy on a host for better classification signals — it is explicitly "nothing about deployment itself." The repo ships Docker Compose, not a Coolify marketplace install or a managed control plane (both are out of scope, `AGENTS.md:96-97`). Do not document a Coolify deploy procedure as if it were finished.
- **No public API/CLI reference** — out of scope for this site section.

::: tip Next
[Quick start →](/start/quick-start)
:::
