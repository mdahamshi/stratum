## 15 — CI/CD & deployment

Design settled by grilling session 2026-09-20. Scope: **our own deployment**
(single Coolify host), structured env-var-clean so a distributable self-host
artifact can grow out of it later — but no self-host support promises, docs, or
upgrade-path work in this phase.

Blocked by phase 14: no task here starts until phase 14's must-fix bucket is
empty.

Stack facts a deploy must serve: web (php-fpm), **Horizon** (`default`,
`discovery`, `backup`, `restore`, `cleanup`, `verification` queues), **scheduler**
(`schedule:work`), **Redis** (queue connection), **PostgreSQL** (after 15a).

- [x] **15a — PostgreSQL full cutover.** Dev, tests, and prod all move to
      Postgres; sqlite config removed (`config/database.php` default, `.env`,
      `.env.example`); test suite runs against a Postgres service; any
      sqlite-isms in migrations/queries fixed; the Phase-0.1 deferral retired;
      **ADR-0003 (postgres-for-write-model) written** — it was already planned
      (`docs/agents/domain.md`). This is the first task of the phase.
- [ ] **15b — Docker image.** One image for all processes, **base image is
      `serversideup/php` (digest-pinned; user decision 2026-10-10)**.
      `laravel/chisel` was removed on 2026-10-12 as unused. It was previously
      claimed for code-stripping scripts but was never used, and was not used
      for Docker scaffolding. php-fpm + nginx for the web service;
      `horizon` / `schedule:work` run as compose services overriding the
      container command. Multi-stage build: composer + `npm run build` in
      build stages, lean runtime. `.dockerignore` included.
- [ ] **15c — docker-compose.yml.** Services: `app`, `horizon`, `scheduler`,
      `redis`, `postgres`. Healthchecks for web/horizon/scheduler. All
      configuration via `${VARS}` — no real values in the compose file.
      Volumes for postgres data; named volumes elsewhere as needed.
- [ ] **15d — Prod env matrix.** `.env.example` completed for the full prod
      matrix: `DB_*` (Postgres), `QUEUE_CONNECTION=redis`, `REDIS_*`, Horizon
      env, mail. Coolify-managed env vars are the secrets source of truth;
      document which vars Coolify must define.
- [ ] **15e — Jenkins pipeline.** Declarative `Jenkinsfile` in-repo, thin
      stages delegating to locally-runnable scripts under `bin/ci/`. Stages:
      checkout → composer/npm install → Pint test + PHPStan + Pest (Postgres
      service available to tests) → docker build → tag `:latest` + `:<sha>` →
      push **GHCR**. The `.github/workflows/tests.yml` workflow is removed or
      downgraded — Jenkins is the single CI truth.
- [ ] **15f — Deploy = human gate.** Pipeline stops after GHCR push; deploy is
      a manual promote (Jenkins input step or deliberate Coolify redeploy) that
      calls the Coolify webhook; Coolify pulls `:latest` and swaps containers.
      No auto-deploy on merge.
- [ ] **15g — Operator hand-off items.** GHCR PAT for Jenkins, Coolify webhook
      token/URL, `APP_KEY` generation — user provides these at setup; captured
      as a short runbook section (in the phase's completion notes or
      `docs/agents/`), not code.

Out of scope (deliberately): FrankenPHP/Octane experiments, GitHub mirroring,
Gitea Actions, release versioning/changelog machinery, rollback automation
beyond "re-pull a previous sha tag".
