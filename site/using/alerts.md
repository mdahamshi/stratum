# Alerts

Storvanta's v1 alerts are **curated, fixed thresholds** — `config/alerts.php` is version-controlled in repo, with no settings UI and no user-adjustable storage (`config/alerts.php:8-10`). Alerts are recorded on the `Alert` model, scoped to a server (`app/Models/Alert.php:24-47`), and typed by the `AlertType` enum (`app/Enums/AlertType.php:5-45`).

## Alert types

| Type | Label | Badge | What fires |
|------|-------|-------|------------|
| `volume_growth` | Volume Growth | amber | A classified storage item grows more than the threshold within the 24h window (`config/alerts.php:18-51`). |
| `disk_usage` | Disk Usage | red | A mount point exceeds 85% used, with a named-cause breakdown of top contributors (`config/alerts.php:57-78`). |
| `required_mount_gone` | Required Mount Gone | red | A PERSISTENT or REGENERATABLE storage item that should be backed up goes stale (`config/alerts.php:83-92`). Items on Archived (dismissed) applications never alert (`app/Services/Alerts/AlertEvaluator.php:247-249`). |
| `new_mounts` | New Mounts | amber | A server's remote Docker inventory holds mount sources — bind sources or volume names — absent from the server's known StorageItems; checked hourly alongside the storage measurements. Deduplication: 24h — a daily nag while the coverage gap persists is deliberate. Fix: re-scan to classify and re-plan. |
| `server_unreachable` | Server Unreachable | red | The hourly storage measurement cannot reach the server (`app/Jobs/CollectStorageMeasurementsJob.php:111`). Deduplication: 24h (`config/alerts.php:119`) — a daily nag until the server is reachable again, then it clears automatically on a successful collect (`app/Jobs/CollectStorageMeasurementsJob.php:113-116`). |
| `backup_failed` | Backup Failed | red | A backup run ends FAILED. |
| `restore_failed` | Restore Failed | red | A restore run ends FAILED. |
| `verification_failed` | Verification Failed | red | A verified restore test fails. |
| `restore_completed` | Restore Completed | teal | A restore run completes. |

Labels and badge colors come from `AlertType::label()` / `AlertType::badgeColor()` (`app/Enums/AlertType.php:17-45`).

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

Items on an archived (dismissed) application never alert (`app/Services/Alerts/AlertEvaluator.php:247-249`); a re-deployed container matches no archived application (`app/Services/StorageDiscovery/ApplicationIdentityMatcher.php:55-58`) and re-enters coverage as a fresh application, so dismissal is per-app-lifetime, never a permanent exclusion.

## New mounts

A successful scan deletes any open `NEW_MOUNTS` alert for the server (`app/Jobs/ServerDiscoveryJob.php:248-253`). The server page shows a count-only banner with a **Re-scan** button (`data-test="new-mounts-banner"`) that re-runs discovery and classification; full path detail lives on the alerts page. Cross-reference the [drift-check section](./servers-and-discovery.md#new-mounts-drift-check) of `site/using/servers-and-discovery.md` for additional context on the hourly re-check cadence and how mounts are diffed against the known baseline.

## The Alert record

`Alert` carries `server_id`, `alert_type` (cast to the `AlertType` enum), optional `storage_item_id`, `message`, `context` (array cast), and `dedup_key`. It belongs to a `Server` and, when applicable, a `StorageItem` (`app/Models/Alert.php:13-60`). `dedup_key` is what collapses repeat evaluations of the same condition within the dedup window.

## The alerts page

The Alerts page (`resources/views/pages/alerts/⚡index.blade.php`) renders one flat, paginated table of every alert on the authenticated user's servers — there is no time window, so an alert created more than 7 days ago is still listed (`resources/views/pages/alerts/⚡index.blade.php:30-47`). Rows are ordered newest first (`resources/views/pages/alerts/⚡index.blade.php:44-45`), 25 per page (`resources/views/pages/alerts/⚡index.blade.php:46`), with pagination controls rendered under the table when there are more pages (`resources/views/pages/alerts/⚡index.blade.php:222-226`). Each row carries a Type badge (`resources/views/pages/alerts/⚡index.blade.php:183-187`), a Server column naming the owning server (`resources/views/pages/alerts/⚡index.blade.php:188-192`), the alert message with its named-cause detail line, and a relative timestamp (`resources/views/pages/alerts/⚡index.blade.php:204-206`). Each row's Server cell links to the owning server's page (`resources/views/pages/alerts/⚡index.blade.php:188-192`). Each row also carries a per-row **Delete** button (`data-test="alert-delete"`; `resources/views/pages/alerts/⚡index.blade.php:207-211`) that opens a confirmation modal (`resources/views/pages/alerts/⚡index.blade.php:237-262`) and removes just that alert via `deleteAlert()` (`resources/views/pages/alerts/⚡index.blade.php:77-89`).

## What's not in v1

No settings UI, no user-adjustable thresholds, no notification-channel configuration beyond what the thresholds feed. Thresholds are deliberately conservative and can be tuned in a future release once real beta data exists (`config/alerts.php:9-10`).

## Links

- `config/alerts.php`
- `app/Enums/AlertType.php`
- `app/Models/Alert.php`

## Top-bar bell

Storvanta's top bar embeds `<livewire:alerts.bell-indicator />` (`resources/views/components/top-bar.blade.php:21`), rendered by `BellIndicator::render()` (`app/Livewire/Alerts/BellIndicator.php:89`). The bell displays an amber badge bearing the count of unseen alerts across all the user's servers. The count is computed by `unseenCount()` (`app/Livewire/Alerts/BellIndicator.php:21`), scoped to the user's servers, and covers **every alert type** with **no time window** — an alert created more than 7 days ago still counts (`tests/Feature/Alerts/BellBadgeTest.php:23-33`). Alerts live until deleted; they are not aged out by a sliding window.

The amber badge is rendered in the heredoc of `render()` (`app/Livewire/Alerts/BellIndicator.php:93-97`) and reads:

- The exact unseen count when 9 or fewer (`BellIndicator.php:97`): `1`, `2`, …, `9`
- `9+` when there are 10 or more (`BellBadgeTest.php:61-71`)

The badge clears under either of two conditions:

- The user opens the bell dropdown — `updatedOpen` (`BellIndicator.php:70`) flips true to mark alerts seen, which sets `alerts_seen_at` to the current timestamp on the user model.
- The user visits the Alerts page (`tests/Feature/Alerts/BellBadgeTest.php:73-83` — `route('alerts.index')` triggers the mount hook that saves `alerts_seen_at`).

After the badge clears, it does not re-appear until a new alert appears on one of the user's servers.

### Dropdown

Opening the bell dropdown reveals the 5 most recent alerts across the user's servers, ordered newest first (`BellIndicator.php:47` — `recentAlerts()`). Each alert row is a link to its server page (`BellIndicator.php:103` — `route('servers.show', $alert->server)`), and there is a "View all alerts" link targeting `alerts.index` (`BellIndicator.php:128`; `BellDropdownTest.php:65-72`).

| Alert type | Badge color |
|-----------|-------------|
| Volume Growth | amber (`AlertType.php:35`) |
| Disk Usage | red (`AlertType.php:36`) |
| Required Mount Gone | red (`AlertType.php:37`) |
| New Mounts | amber (`AlertType.php:38`) |
| Backup Failed | red (`AlertType.php:39`) |
| Restore Failed | red (`AlertType.php:40`) |
| Verification Failed | red (`AlertType.php:41`) |
| Restore Completed | teal (`AlertType.php:42`) |
| Server Unreachable | red (`AlertType.php:43`) |
