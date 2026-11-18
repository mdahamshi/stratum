# Storage accounts, destinations & repositories

Supported destinations: S3, B2, R2, Wasabi, MinIO, Hetzner, RustFS (`docs/backup-model.md` §2).

## Accounts and destinations

A `BackupDestination` holds connection settings and default retention (`keep_daily`/`keep_weekly`/`keep_monthly`, defaults 7/4/12 — `database/migrations/2026_09_11_123158_add_retention_fields_to_backup_destinations_table.php:15-17`; `app/Models/BackupDestination.php:89-91`).

## Repositories

A `BackupRepository` is created from an account; its `driver`, `endpoint`, `bucket`, `region` are pinned at creation, while `access_key`/`secret_key` come from the account at run time. Retention fields copied from the account defaults at creation (`docs/backup-model.md` §2, D3; `app/Models/BackupRepository.php:182-184`; `database/migrations/2026_11_01_000001_create_backup_repositories_table.php:17-19`).

## Links

- `docs/backup-model.md` §2
- `app/Models/BackupDestination.php`
- `app/Models/BackupRepository.php`
