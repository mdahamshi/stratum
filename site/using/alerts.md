# Alerts

Storvanta's v1 alerts are **curated, fixed thresholds** — `config/alerts.php` is version-controlled in repo, with no settings UI and no user-adjustable storage (`config/alerts.php:8-10`). Alerts are recorded on the `Alert` model, scoped to a server (`app/Models/Alert.php:24-47`), and typed by the `AlertType` enum (`app/Enums/AlertType.php:5-49`).

## Alert types

| Type | Label | Badge | What fires |
|------|-------|-------|------------|
| `volume_growth` | Volume Growth | amber | A classified storage item grows more than the threshold within the 24h window (`config/alerts.php:18-51`). |
| `disk_usage` | Disk Usage | red | A mount point exceeds 85% used, with a named-cause breakdown of top contributors (`config/alerts.php:57-78`). |
| `required_mount_gone` | Required Mount Gone | red | A PERSISTENT or REGENERATABLE storage item that should be backed up goes stale (`config/alerts.php:83-92`). Items on Archived (dismissed) applications never alert (`app/Services/Alerts/AlertEvaluator.php:245-247`). |
| `new_mounts` | New Mounts | amber | A server's remote Docker inventory holds mount sources — bind sources or volume names — absent from the server's known StorageItems; checked hourly alongside the storage measurements. Deduplication: 24h — a daily nag while the coverage gap persists is deliberate. Fix: re-scan to classify and re-plan. |
| `new_apps` | New Apps | amber | A workload container on the server matches no known Application baseline (including mountless apps like PairDrop that NEW_MOUNTS can never see); checked hourly alongside the storage measurements. Deduplication: 24h — a daily nag while the coverage gap persists is deliberate. Fix: re-scan to classify. |
| `server_unreachable` | Server Unreachable | red | The hourly storage measurement cannot reach the server (`app/Jobs/CollectStorageMeasurementsJob.php:112`). Deduplication: 24h (`config/alerts.php:133`) — a daily nag until the server is reachable again, then it clears automatically on a successful collect (`app/Jobs/CollectStorageMeasurementsJob.php:114-117`). |
| `backup_failed` | Backup Failed | red | A backup run ends FAILED. |
| `restore_failed` | Restore Failed | red | A restore run ends FAILED. |
| `verification_failed` | Verification Failed | red | A verified restore test fails. |
| `restore_completed` | Restore Completed | teal | A restore run completes. |

Labels and badge colors come from `AlertType::label()` / `AlertType::badgeColor()` (`app/Enums/AlertType.php:18-49`).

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

Window: 24h (`config/alerts.php:44`). Deduplication: 6h — a second evaluation within that window for the same storage item produces no new alert (`config/alerts.php:50`). Growth is computed from the last snapshot at or before the 24h window start, and a 0-byte anchor is treated as cannot-know (an unmounted autofs/NFS mount can measure 0) so no alert fires (`app/Services/Measurements/StorageMeasurementStore.php:82-87`).

## Disk usage

Fires when a mount point exceeds `used_pct_threshold` = 85% (`config/alerts.php:63`), matching the roadmap mockup ("Disk at 85%..."). Contributors are ranked by growth over the same 24h window (`config/alerts.php:69-71`), capped at `max_contributors` = 5 (`config/alerts.php:65`). Deduplication: 6h per mount target (`config/alerts.php:77`).

## Required mount gone

Fires when a classified storage item that should be backed up (PERSISTENT or REGENERATABLE) goes stale (`config/alerts.php:81-83`). Deduplication: 24h — a daily nag while the coverage gap persists is deliberate (`config/alerts.php:89-91`).

Items on an archived (dismissed) application never alert (`app/Services/Alerts/AlertEvaluator.php:245-247`); a re-deployed container matches no archived application (`app/Services/StorageDiscovery/ApplicationIdentityMatcher.php:55-58`) and re-enters coverage as a fresh application, so dismissal is per-app-lifetime, never a permanent exclusion.

## New mounts

A successful scan deletes any open `NEW_MOUNTS` alert for the server and purges its dismissal so a future coverage gap can re-nag (`app/Jobs/ServerDiscoveryJob.php:249-267`). The server page shows a count-only banner with a **Re-scan** button (`data-test="new-mounts-banner"`) that re-runs discovery and classification; full path detail lives on the alerts page. Cross-reference the [drift-check section](./servers-and-discovery.md#new-mounts-drift-check) of `site/using/servers-and-discovery.md` for additional context on the hourly re-check cadence and how mounts are diffed against the known baseline.

## New apps

The hourly drift check also flags workload containers that match no known Application baseline as `NEW_APPS` (same dedup window as `new_mounts`, `config/alerts.php:112-120`). This catches mountless apps (for example PairDrop, whose `docker inspect` shows `Mounts: []`) that `NEW_MOUNTS` can never see. Matching reuses `ApplicationIdentityMatcher` unchanged (its oneoff skip, six-rung ladder, and `whereNull('archived_at')` filter), so a container that matches an archived application — the re-deploy-after-dismiss case — counts as new. A successful scan clears the `NEW_APPS` alert and purges its dismissal alongside `NEW_MOUNTS` (`app/Jobs/ServerDiscoveryJob.php:249-267`). Fix: re-scan to classify.

## Dismissal

Coverage-gap alerts can be dismissed per key so the same gap does not re-create rows on every 24h dedup expiry. Dismissal is **per (server, dedup key)** and applies to the **coverage-gap family only**: `REQUIRED_MOUNT_GONE`, `NEW_MOUNTS`, and `NEW_APPS`. The alerts page offers **Dismiss** (`data-test="alert-dismiss"`) with a confirmation modal; accepting it upserts an `alert_dismissals` row for the alert's server and dedup key (`app/Models/AlertDismissal.php`, `app/Services/Alerts/AlertDedup.php::silenced()`, `resources/views/pages/alerts/⚡index.blade.php:123-146`).

- **Purge-on-resolve (what makes dismissal safe).** Dismissal acknowledges the current episode only. When the gap resolves, Stratum deletes the dismissal so a future gap re-nags: an un-stale transition (a mount reappears, `stale_since` becomes null) purges the `required_mount_gone:{id}` dismissal (`app/Services/StorageDiscoveryService.php:576-586`), and a successful scan purges the `new_mounts:{server_id}` and `new_apps:{server_id}` dismissals (`app/Jobs/ServerDiscoveryJob.php:249-267`).
- **SERVER_UNREACHABLE is not dismissible.** The action rejects it with a danger toast (`resources/views/pages/alerts/⚡index.blade.php:128-134`). An unreachable server must keep nagging daily until reachable — silencing it would repeat the diagnosed 9-day invisibility (see `config/alerts.php:122-134`); it self-clears on recovery (`app/Jobs/CollectStorageMeasurementsJob.php:114-117`).
- **Volume growth and disk usage are delete-only.** They are episodic thresholds with no clean resolve event, and their 6h dedup windows make recurrence less painful (`app/Services/Alerts/AlertDedup.php:10-18`).
- Dismissed rows stay visible on the alerts page, muted with a **Dismissed** badge (`data-test="alert-dismissed"`), and remain deletable. Dismissal is notification management (no audit entry); coverage decisions go through exclusion and stay audited.

## The Alert record

`Alert` carries `server_id`, `alert_type` (cast to the `AlertType` enum), optional `storage_item_id`, `message`, `context` (array cast), and `dedup_key`. It belongs to a `Server` and, when applicable, a `StorageItem` (`app/Models/Alert.php:13-60`). `dedup_key` is what collapses repeat evaluations of the same condition within the dedup window.

## The alerts page

The Alerts page (`resources/views/pages/alerts/⚡index.blade.php`) renders one flat, paginated table of every alert on the authenticated user's servers — there is no time window, so an alert created more than 7 days ago is still listed (`resources/views/pages/alerts/⚡index.blade.php:45-57`). Rows are ordered newest first (`resources/views/pages/alerts/⚡index.blade.php:54-55`), 25 per page (`resources/views/pages/alerts/⚡index.blade.php:56`), with pagination controls rendered under the table when there are more pages. Each row carries a Type badge, a Server column naming the owning server (linking to the server page), the alert message with its named-cause detail line, and a relative timestamp. Each row also carries a per-row **Dismiss** button (`data-test="alert-dismiss"`) for coverage-gap alerts that opens a confirmation modal and silences that alert's dedup key (`dismissAlert()`, `resources/views/pages/alerts/⚡index.blade.php:123-146`), and a per-row **Delete** button (`data-test="alert-delete"`; `resources/views/pages/alerts/⚡index.blade.php:280-282`) that opens a confirmation modal and removes just that alert. Dismissed rows stay visible but are muted and carry a **Dismissed** badge (`data-test="alert-dismissed"`); they remain deletable (`resources/views/pages/alerts/⚡index.blade.php:239-290`).

## What's not in v1

No settings UI, no user-adjustable thresholds, no notification-channel configuration beyond what the thresholds feed. Thresholds are deliberately conservative and can be tuned in a future release once real beta data exists (`config/alerts.php:9-10`).

## Links

- `config/alerts.php`
- `app/Enums/AlertType.php`
- `app/Models/Alert.php`

## Top-bar bell

Storvanta's top bar embeds `<livewire:alerts.bell-indicator />` (`resources/views/components/top-bar.blade.php:21`), rendered by `BellIndicator::render()` (`app/Livewire/Alerts/BellIndicator.php:109`). The bell displays an amber badge bearing the count of unseen alerts across all the user's servers. The count is computed by `unseenCount()` (`app/Livewire/Alerts/BellIndicator.php:32`), scoped to the user's servers, and covers **every alert type** with **no time window** — an alert created more than 7 days ago still counts (`tests/Feature/Alerts/BellBadgeTest.php:23-33`). Alerts live until deleted; they are not aged out by a sliding window.

The amber badge is rendered in the heredoc of `render()` (`app/Livewire/Alerts/BellIndicator.php:111-153`) and reads:

- The exact unseen count when 9 or fewer (`BellIndicator.php:117`): `1`, `2`, …, `9`
- `9+` when there are 10 or more (`BellBadgeTest.php:61-71`)

The badge clears under either of two conditions:

- The user opens the bell dropdown — `updatedOpen` (`BellIndicator.php:90`) flips true to mark alerts seen, which sets `alerts_seen_at` to the current timestamp on the user model.
- The user visits the Alerts page (`tests/Feature/Alerts/BellBadgeTest.php:73-83` — `route('alerts.index')` triggers the mount hook that saves `alerts_seen_at`).

Dismissed coverage-gap alerts never re-badge the bell: `unseenCount()` excludes alerts whose `(server_id, dedup_key)` has a dismissal row (`app/Livewire/Alerts/BellIndicator.php:46-51`). After the badge clears, it does not re-appear until a new (non-dismissed) alert appears on one of the user's servers.

### Dropdown

Opening the bell dropdown reveals the 5 most recent alerts across the user's servers, ordered newest first (`BellIndicator.php:80-81` — `recentAlerts()`). Each alert row is a link to its server page (`BellIndicator.php:122` — `route('servers.show', $alert->server)`), and there is a "View all alerts" link targeting `alerts.index` (`BellIndicator.php:147-149`; `BellDropdownTest.php:65-72`).

| Alert type | Badge color |
|-----------|-------------|
| Volume Growth | amber (`AlertType.php:37`) |
| Disk Usage | red (`AlertType.php:38`) |
| Required Mount Gone | red (`AlertType.php:39`) |
| New Mounts | amber (`AlertType.php:40`) |
| New Apps | amber (`AlertType.php:41`) |
| Backup Failed | red (`AlertType.php:42`) |
| Restore Failed | red (`AlertType.php:43`) |
| Verification Failed | red (`AlertType.php:44`) |
| Restore Completed | teal (`AlertType.php:45`) |
| Server Unreachable | red (`AlertType.php:46`) |
