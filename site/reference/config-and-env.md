# Config keys & env vars

Storvanta's runtime configuration lives in `config/` and is overridden via `.env` (`dotenv` / `env()`). This page groups every key by its config file, with the env var and default read straight from `config/` and `.env.example` at the time of writing. Keys with no env var are PHP defaults only — they cannot be set from `.env`. Nothing here is invented: if a key does not appear below, it is not in the config files.

## config/backup.php

| Key | Env var | Default |
|---|---|---|
| `restic_image` | `BACKUP_RESTIC_IMAGE` | `restic/restic:0.19.1` |
| `pg_image` | `BACKUP_PG_IMAGE` | `postgres:16-alpine` |
| `mysql_image` | `BACKUP_MYSQL_IMAGE` | `mysql:8.0` |
| `staging_dir` | `BACKUP_STAGING_DIR` | `/var/tmp/stratum` |
| `poll_interval_ms` | `BACKUP_POLL_INTERVAL_MS` | `5000` |
| `max_run_seconds` | `BACKUP_MAX_RUN_SECONDS` | `7200` |
| `stats_timeout_seconds` | `BACKUP_STATS_TIMEOUT_SECONDS` | `300` |
| `reap_threshold_seconds` | `BACKUP_REAP_THRESHOLD_SECONDS` | unset (follows `max_run_seconds` at read time) |
| `forget_snapshot_timeout_seconds` | `BACKUP_FORGET_SNAPSHOT_TIMEOUT_SECONDS` | `60` |
| `purge_timeout_seconds` | `BACKUP_PURGE_TIMEOUT_SECONDS` | `6900` |
| `cleanup_timeout_seconds` | `BACKUP_CLEANUP_TIMEOUT_SECONDS` | `6900` |

Source: `config/backup.php:7-85`. `reap_threshold_seconds` is the `StaleInFlightBackupReaper` knob; when null the reaper follows `max_run_seconds` (`config/backup.php:52-65`).

## config/restore.php

| Key | Env var | Default |
|---|---|---|
| `base_dir` | `RESTORE_BASE_DIR` | `/var/tmp/stratum/restores` |
| `scratch_failed_retention_days` | `RESTORE_SCRATCH_FAILED_RETENTION_DAYS` | `7` |
| `scratch_network` | `RESTORE_SCRATCH_NETWORK` | `none` |
| `scratch_memory_limit` | `RESTORE_SCRATCH_MEMORY_LIMIT` | `1g` |
| `scratch_cpu_limit` | `RESTORE_SCRATCH_CPU_LIMIT` | `1.0` |
| `scratch_min_free_bytes` | `RESTORE_SCRATCH_MIN_FREE_BYTES` | `2147483648` (2 GiB) |
| `min_free_bytes` | `RESTORE_MIN_FREE_BYTES` | `2147483648` (2 GiB) |
| `reap_threshold_seconds` | `RESTORE_REAP_THRESHOLD_SECONDS` | unset (follows `backup.max_run_seconds` at read time) |
| `container_launch_timeout_seconds` | `RESTORE_CONTAINER_LAUNCH_TIMEOUT_SECONDS` | `120` |
| `image_pull_timeout_seconds` | `RESTORE_IMAGE_PULL_TIMEOUT_SECONDS` | `600` |
| `browse_timeout_seconds` | `RESTORE_BROWSE_TIMEOUT_SECONDS` | `60` |
| `browse_poll_interval_ms` | `RESTORE_BROWSE_POLL_INTERVAL_MS` | `300` |
| `browse_max_entries` | `RESTORE_BROWSE_MAX_ENTRIES` | `1000` |
| `browse_max_output_bytes` | `RESTORE_BROWSE_MAX_OUTPUT_BYTES` | `2097152` |
| `browse_max_selected` | `RESTORE_BROWSE_MAX_SELECTED` | `50` |
| `browse_cache_dir` | `RESTORE_BROWSE_CACHE_DIR` | `/var/tmp/stratum/restic-cache` |
| `browse_runtime` | `RESTORE_BROWSE_RUNTIME` | `control_plane` |
| `stack_db_timeout_seconds` | `RESTORE_STACK_DB_TIMEOUT_SECONDS` | `300` |
| `stack_up_timeout_seconds` | `RESTORE_STACK_UP_TIMEOUT_SECONDS` | `300` |
| `scratch_soak_seconds` | `RESTORE_SCRATCH_SOAK_SECONDS` | `120` |

Source: `config/restore.php:11-229`. `base_dir` is the restore root — restores are never in-place (architecture rule 9, `docs/architecture.md`); each run lands in a fresh directory under it. The `browse_*` keys feed the restic file browser (`ControlPlaneResticBrowser` default, `target` legacy mode — `config/restore.php:190-194`).

## config/verification.php

| Key | Env var | Default |
|---|---|---|
| `integrity_interval_minutes` | `VERIFICATION_INTEGRITY_INTERVAL_MINUTES` | `10080` |
| `restore_test_interval_minutes` | `VERIFICATION_RESTORE_TEST_INTERVAL_MINUTES` | `10080` |
| `staleness_multiplier` | `VERIFICATION_STALENESS_MULTIPLIER` | `2` |
| `health_check_timeout_seconds` | `VERIFICATION_HEALTH_CHECK_TIMEOUT_SECONDS` | `300` |
| `max_run_seconds` | `VERIFICATION_MAX_RUN_SECONDS` | `7800` |
| `reap_threshold_seconds` | `VERIFICATION_REAP_THRESHOLD_SECONDS` | unset (follows `max_run_seconds` at read time) |
| `poll_interval_ms` | `VERIFICATION_POLL_INTERVAL_MS` | `1000` |

Source: `config/verification.php:9-68`. `max_run_seconds` is not a live-run ceiling — that is `RunVerificationJob::$timeout` (7800s) and `redis-long` `retry_after` (8100s, `config/queue.php:80`).

## config/stratum.php

| Key | Env var | Default |
|---|---|---|
| `version` | none | `null` |
| `attribution_url` | none | `https://storvanta.app` |

Source: `config/stratum.php:4-5`. Neither key has an env override.

## config/ssh.php

| Key | Env var | Default |
|---|---|---|
| `timeout` | `SSH_TIMEOUT` | `30` |

Source: `config/ssh.php:20`. Seconds; seeds phpseclib's connection handshake and per-command read timeout (one knob for both, `config/ssh.php:18-20`). `.env.example` sets `SSH_TIMEOUT=60` (`.env.example:85`).

## config/alerts.php

The thresholds are fixed, in-repo, version-controlled; most values are hardcoded PHP, and one key (`unreachable.dedup_hours`) reads the env var `ALERTS_UNREACHABLE_DEDUP_HOURS` with default `24` — an operator override with no `.env.example` entry:

| Section | Key | Value |
|---|---|---|
| volume_growth | `min_growth_bytes` | `1073741824` (1 GiB) |
| volume_growth.per_data_nature | `PERSISTENT` | `5368709120` (5 GiB/24h) |
| volume_growth.per_data_nature | `REGENERATABLE` | `2147483648` (2 GiB/24h) |
| volume_growth.per_data_nature | `DERIVED` | `0` (any growth) |
| volume_growth.per_data_nature | `UNRESOLVED` | `5368709120` (5 GiB/24h) |
| volume_growth.per_data_nature | `NOT_BACKABLE` | `0` (never alert) |
| volume_growth | `window_hours` | `24` |
| volume_growth | `dedup_hours` | `6` |
| disk_usage | `used_pct_threshold` | `85` |
| disk_usage | `max_contributors` | `5` |
| disk_usage | `window_hours` | `24` |
| disk_usage | `dedup_hours` | `6` |
| required_mount_gone | `dedup_hours` | `24` |
| new_mounts | `dedup_hours` | `24` |
| new_apps | `dedup_hours` | `24` |
| unreachable | `dedup_hours` | `24` via `ALERTS_UNREACHABLE_DEDUP_HOURS` (default `24`) |

Source: `config/alerts.php:12-135`. Effective per-nature threshold = global min + nature-specific threshold (`config/alerts.php:28-31`).

## config/deploy.php

| Key | Env var | Default |
|---|---|---|
| `base_dir` | `DEPLOY_BASE_DIR` | unset (no default) |
| `compose_helper_image` | `DEPLOY_COMPOSE_HELPER_IMAGE` | `docker:cli` |
| `db_ready_timeout_seconds` | `DEPLOY_DB_READY_TIMEOUT_SECONDS` | `120` |
| `db_poll_interval_ms` | `DEPLOY_DB_POLL_INTERVAL_MS` | `2000` |
| `up_timeout_seconds` | `DEPLOY_UP_TIMEOUT_SECONDS` | `900` |
| `import_timeout_seconds` | `DEPLOY_IMPORT_TIMEOUT_SECONDS` | `900` |
| `log_tail_lines` | `DEPLOY_LOG_TAIL_LINES` | `200` |
| `reap_threshold_seconds` | `DEPLOY_REAP_THRESHOLD_SECONDS` | `8100` |

Source: `config/deploy.php:10-68`. `base_dir` has no default — a deployment target directory must be configured (`config/deploy.php:10-11`).

## config/queue.php

| Key | Env var | Default |
|---|---|---|
| `default` | `QUEUE_CONNECTION` | `database` |
| `connections.database.connection` | `DB_QUEUE_CONNECTION` | unset |
| `connections.database.table` | `DB_QUEUE_TABLE` | `jobs` |
| `connections.database.queue` | `DB_QUEUE` | `default` |
| `connections.database.retry_after` | `DB_QUEUE_RETRY_AFTER` | `90` |
| `connections.redis.connection` | `REDIS_QUEUE_CONNECTION` | `default` |
| `connections.redis.queue` | `REDIS_QUEUE` | `default` |
| `connections.redis.retry_after` | `REDIS_QUEUE_RETRY_AFTER` | `90` |
| `connections.redis-long.connection` | `REDIS_LONG_QUEUE_CONNECTION` | `default` |
| `connections.redis-long.queue` | `REDIS_LONG_QUEUE` | `default` |
| `connections.redis-long.retry_after` | `REDIS_LONG_QUEUE_RETRY_AFTER` | `8100` |
| `batching.database` | `DB_CONNECTION` | unset |
| `failed.driver` | `QUEUE_FAILED_DRIVER` | `database-uuids` |
| `failed.database` | `DB_CONNECTION` | unset |
| `failed.table` | none | `failed_jobs` |

Source: `config/queue.php:16-136`. `.env.example` runs `QUEUE_CONNECTION=redis` (`.env.example:46`) — backup jobs ride the `redis-long` connection's named queues under Horizon (see the queues & supervisors page).

## config/horizon.php

| Key | Env var | Default |
|---|---|---|
| `name` | `HORIZON_NAME` | unset |
| `domain` | `HORIZON_DOMAIN` | unset |
| `path` | `HORIZON_PATH` | `horizon` |
| `use` | none | `default` |
| `prefix` | `HORIZON_PREFIX` | `Str::slug(APP_NAME).'_horizon:'` |
| `waits.redis:default` | none | `60` (seconds) |
| `trim.{recent,pending,completed}` | none | `60` (minutes) |
| `trim.{recent_failed,failed,monitored}` | none | `10080` (minutes) |
| `memory_limit` | none | `64` (MB) |
| `fast_termination` | none | `false` |

Source: `config/horizon.php:18-184`. Supervisor defaults live under `defaults` (`config/horizon.php:197-276`) with `production`/`local`/`*` overrides (`config/horizon.php:278-413`) — see the queues & supervisors page for the per-supervisor table.

## config/app.php

| Key | Env var | Default |
|---|---|---|
| `name` | `APP_NAME` | `Storvanta` |
| `version` | `APP_VERSION` ?: `SOURCE_COMMIT` | `dev` |
| `env` | `APP_ENV` | `production` |
| `debug` | `APP_DEBUG` | `false` |
| `url` | `APP_URL` | `http://localhost` |
| `timezone` | none | `UTC` |
| `locale` | `APP_LOCALE` | `en` |
| `fallback_locale` | `APP_FALLBACK_LOCALE` | `en` |
| `faker_locale` | `APP_FAKER_LOCALE` | `en_US` |
| `cipher` | none | `AES-256-CBC` |
| `key` | `APP_KEY` | unset |
| `previous_keys` | `APP_PREVIOUS_KEYS` | `[]` |
| `maintenance.driver` | `APP_MAINTENANCE_DRIVER` | `file` |
| `maintenance.store` | `APP_MAINTENANCE_STORE` | `database` |

Source: `config/app.php:16-125`. `version` falls through `APP_VERSION` → `SOURCE_COMMIT` → `dev` (`config/app.php:18`), matching the deployed-image-tag comment in `.env.example:2-4`.

## .env.example cross-reference

`.env.example` (125 lines) declares, among others: `APP_NAME`, `APP_VERSION`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`, `APP_PORT`, `APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE`, `APP_MAINTENANCE_DRIVER`, `APP_MAINTENANCE_STORE` (commented), `BCRYPT_ROUNDS`, `LOG_CHANNEL`, `LOG_STACK`, `LOG_DEPRECATIONS_CHANNEL`, `LOG_LEVEL`, `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `SESSION_DRIVER`, `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH`, `SESSION_DOMAIN`, `BROADCAST_CONNECTION`, `FILESYSTEM_DISK`, `QUEUE_CONNECTION`, `CACHE_STORE`, `CACHE_PREFIX` (commented), `MEMCACHED_HOST`, `REDIS_CLIENT`, `REDIS_HOST`, `REDIS_PASSWORD`, `REDIS_PORT`, `MAIL_MAILER`, `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_USE_PATH_STYLE_ENDPOINT`, `HORIZON_NAME`, `HORIZON_DOMAIN`, `HORIZON_PATH`, `HORIZON_PREFIX`, `SSH_TIMEOUT`, `BACKUP_RESTIC_IMAGE`, `RESTORE_BROWSE_RUNTIME`, `RESTORE_BROWSE_TIMEOUT_SECONDS`, `RESTORE_BROWSE_POLL_INTERVAL_MS`, `RESTORE_BROWSE_CACHE_DIR`, `GHCR_REPO`, `STRATUM_TAG`, plus three commented `SERVICE_*` Coolify vars (`.env.example:112-115`).

Keys in `config/` that appear in `.env.example`: `BACKUP_RESTIC_IMAGE`, `RESTORE_BROWSE_*`, `SSH_TIMEOUT`, `QUEUE_CONNECTION`, `HORIZON_*`, `APP_*` (subset). Config keys without any `.env.example` entry (default-only in `config/`): all of `config/backup.php` except `restic_image`, all of `config/restore.php` except the `browse_*` trio + cache dir, all of `config/verification.php`, `config/stratum.php`, all of `config/alerts.php` except the env-backed `unreachable.dedup_hours` — it reads `ALERTS_UNREACHABLE_DEDUP_HOURS` via `env()` with no `.env.example` entry, all of `config/deploy.php`, most of `config/queue.php`, and `config/app.php`'s `timezone`, `cipher`, `previous_keys`.

Source: `.env.example:1-125` read line-by-line at the time of writing; each config key/env pair above was verified against `config/` directly.

## See also

- [`docs/architecture.md`](https://github.com/mdahamshi/stratum/blob/main/docs/architecture.md) — frozen domain model and execution abstraction (non-goals, host-interaction rules).
- [`site/reference/enums.md`](./enums.md) — enum reference (`DataNature`, `Tier`, `Policy`, …).
- [`site/reference/curated-rules.md`](./curated-rules.md) — build-time generated curated classification rule table (do not edit).
