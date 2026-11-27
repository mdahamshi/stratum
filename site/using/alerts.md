# Alerts

Storvanta's v1 alerts are **curated, fixed thresholds** — `config/alerts.php` is version-controlled in repo, with no settings UI and no user-adjustable storage (`config/alerts.php:8-10`). Alerts are recorded on the `Alert` model, scoped to a server (`app/Models/Alert.php:24-47`), and typed by the `AlertType` enum (`app/Enums/AlertType.php:5-38`).

## Alert types

| Type | Label | Badge | What fires |
|------|-------|-------|------------|
| `volume_growth` | Volume Growth | amber | A classified storage item grows more than the threshold within the 24h window (`config/alerts.php:18-51`). |
| `disk_usage` | Disk Usage | red | A mount point exceeds 85% used, with a named-cause breakdown of top contributors (`config/alerts.php:57-78`). |
| `required_mount_gone` | Required Mount Gone | red | A PERSISTENT or REGENERATABLE storage item that should be backed up goes stale (`config/alerts.php:83-92`). |
| `new_mounts` | New Mounts | amber | A server's remote Docker inventory holds mount sources — bind sources or volume names — absent from the server's known StorageItems; checked hourly alongside the storage measurements. Deduplication: 24h — a daily nag while the coverage gap persists is deliberate. Fix: re-scan to classify and re-plan. |
| `backup_failed` | Backup Failed | red | A backup run ends FAILED. |
| `restore_failed` | Restore Failed | red | A restore run ends FAILED. |
| `verification_failed` | Verification Failed | red | A verified restore test fails. |
| `restore_completed` | Restore Completed | teal | A restore run completes. |

Labels and badge colors come from `AlertType::label()` / `AlertType::badgeColor()` (`app/Enums/AlertType.php:15-38`).

## Volume growth thresholds

Two additive components (`config/alerts.php:20-44`):

- **Global minimum** `min_growth_bytes`: 1 GiB (`1073741824` bytes, `config/alerts.php:24`) — nothing below this is even considered.
- **Per-data-nature threshold** (bytes per 24h window, `config/alerts.php:33-39`):
  - `PERSISTENT`: 5 GiB (`5368709120`)
  - `REGENERATABLE`: 2 GiB (`2147483648`)
  - `DERIVED`: 0 — any growth is interesting, since cache growth is the primary signal this product was built to catch
  - `UNRESOLVED`: 5 GiB
  - `NOT_BACKABLE`: 0 — never alert on device nodes and similar

The effective threshold is the global minimum plus the data-nature-specific one. DERIVED's specific threshold is 0, so DERIVED growth fires at the global 1 GiB minimum; NOT_BACKABLE's specific threshold is 0 too, but that type never alerts at all.

Window: 24h (`config/alerts.php:44`). Deduplication: 6h — a second evaluation within that window for the same storage item produces no new alert (`config/alerts.php:50`).

## Disk usage

Fires when a mount point exceeds `used_pct_threshold` = 85% (`config/alerts.php:63`), matching the roadmap mockup ("Disk at 85%..."). Contributors are ranked by growth over the same 24h window (`config/alerts.php:69-71`), capped at `max_contributors` = 5 (`config/alerts.php:65`). Deduplication: 6h per mount target (`config/alerts.php:77`).

## Required mount gone

Fires when a classified storage item that should be backed up (PERSISTENT or REGENERATABLE) goes stale (`config/alerts.php:81-83`). Deduplication: 24h — a daily nag while the coverage gap persists is deliberate (`config/alerts.php:89-91`).

## New mounts

A successful scan deletes any open `NEW_MOUNTS` alert for the server (`app/Jobs/ServerDiscoveryJob.php:248-253`). The server page shows a count-only banner with a **Re-scan** button (`data-test="new-mounts-banner"` ) that re-runs discovery and classification; full path detail lives on the alerts page. Cross-reference the [drift-check section](./servers-and-discovery.md#new-mounts-drift-check) of `site/using/servers-and-discovery.md` for additional context on the hourly re-check cadence and how mounts are diffed against the known baseline.

## The Alert record

`Alert` carries `server_id`, `alert_type` (cast to the `AlertType` enum), optional `storage_item_id`, `message`, `context` (array cast), and `dedup_key`. It belongs to a `Server` and, when applicable, a `StorageItem` (`app/Models/Alert.php:13-60`). `dedup_key` is what collapses repeat evaluations of the same condition within the dedup window.

## What's not in v1

No settings UI, no user-adjustable thresholds, no notification-channel configuration beyond what the thresholds feed. Thresholds are deliberately conservative and can be tuned in a future release once real beta data exists (`config/alerts.php:9-10`).

## Links

- `config/alerts.php`
- `app/Enums/AlertType.php`
- `app/Models/Alert.php`
