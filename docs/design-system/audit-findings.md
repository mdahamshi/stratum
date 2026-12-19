# Stage-A Audit: UI Implementation

*Findings only — what exists with evidence; no redesigns, no other file changes.*

## 1. Stack and styling architecture

- **Tailwind version & configuration mechanism:** Tailwind CSS v4 (`package.json:12` `"@tailwindcss/vite": "^4.1.11"`, `package.json:14` `"tailwindcss": "^4.0.7"`; `vite.config.js:16` loads the Vite plugin and `bunny('Instrument Sans', ...)`). No `tailwind.config.*` file exists in the repo. The styling mechanism is CSS-first: `resources/css/app.css:1-4` imports `tailwindcss` and the Flux stylesheet/sources, `resources/css/app.css:9` declares `@custom-variant dark`, and `resources/css/app.css:11` declares the `@theme` block (tokens like `--font-sans`, `--color-access-blue`, `--color-accent` at `resources/css/app.css:12-45`); dark remapping is in `@layer theme .dark` (`resources/css/app.css:47-58`). There is no `@tailwind theme` at-rule in the file — the actual v4 mechanism is `@import 'tailwindcss'` + `@theme` / `@layer theme`.
- **Flux version & usage/overrides:** `livewire/flux ^2.13.1` (`composer.json:19`). Flux components are used directly in layouts/pages (e.g. sidebar/nav in `resources/views/layouts/app/sidebar.blade.php:14-82`, tables/buttons/badges/icons in `resources/views/pages/servers/⚡index.blade.php:35-117`, modals/inputs/selects in settings and server pages such as `resources/views/pages/settings/⚡ssh-keys.blade.php:167-260` and `resources/views/pages/servers/⚡create.blade.php:236-334`). `resources/views/flux/` currently contains icon overrides only (`resources/views/flux/icon/arrow-right.blade.php`, `book-open-text.blade.php`, `chevrons-up-down.blade.php`, `circle.blade.php`, `clipboard.blade.php`, `folder-git-2.blade.php`, `layout-grid.blade.php`, `shield-check.blade.php`); no other Flux component overrides exist under `resources/views/flux/`. `flux:navlist` / `flux:navlist.item` are used only in the settings layout nav (`resources/views/pages/settings/layout.blade.php:3-10`), not across product pages.
- **Livewire/Volt ⚡ page convention:** Page files under `resources/views/pages/` use the `⚡` filename prefix and a single-file PHP+Blade component shape: PHP class/block at top followed by a `<section>`/template (e.g. `resources/views/pages/dashboard/⚡index.blade.php:1-34`, `resources/views/pages/servers/⚡index.blade.php:1-33`, `resources/views/pages/servers/⚡show.blade.php:1-44`). Routes register them with `Route::livewire(..., 'pages::...')` (`routes/web.php:13-40`, `routes/settings.php:8-27`). Auth views under `resources/views/pages/auth/` are Blade views rendered by Fortify/auth routes (no `⚡` prefix; see `resources/views/pages/auth/login.blade.php:1-3` uses `<x-layouts::auth>`). The Volt pages carry `#[Title]` attributes (e.g. `resources/views/pages/dashboard/⚡index.blade.php:16`, `resources/views/pages/activity/⚡index.blade.php:15`).
- **Font wiring (Bunny / Instrument Sans):** `vite.config.js:3` imports `bunny` from `laravel-vite-plugin/fonts` and `vite.config.js:16` configures `bunny('Instrument Sans', { weights: [400, 500, 600] })`. The CSS token binds it as the sans stack at `resources/css/app.css:12` (`--font-sans: 'Instrument Sans', ui-sans-serif, ...`). The font is delivered through the Vite/Bunny plugin path (no separate Google Fonts `<link>` in `resources/views/partials/head.blade.php:17` uses `@vite`).

## 2. Page inventory


### Dashboard
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Dashboard (⚡index) | GET /dashboard name `dashboard` (`routes/web.php:13`) | resources/views/pages/dashboard/⚡index.blade.php (`pages::dashboard`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/subheading`, `x-stat-card`, `flux:badge`, `x-storage-size`, `flux:link`, `flux:icon` (`resources/views/pages/dashboard/⚡index.blade.php:128-220`) | Tenant dashboard: counts, last backup, storage savings, backup coverage, verification/restore status. | Responsive grid `md:grid-cols-2 lg:grid-cols-4` (`resources/views/pages/dashboard/⚡index.blade.php:131`); dark classes paired; conditional empty text for classifications (`resources/views/pages/dashboard/⚡index.blade.php:216-219`). |

### Servers
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Servers list (⚡index) | GET /servers name `servers.index` (`routes/web.php:17`) | resources/views/pages/servers/⚡index.blade.php (`pages::servers.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `x-table-scroll`, `flux:table.*`, `flux:link`, `flux:badge`, `flux:button`, `x-row-action`, `flux:icon.server-stack` (`resources/views/pages/servers/⚡index.blade.php:35-117`) | List owned servers with status, guest type, last seen; entry to create/view. | Sticky action column `sticky class="bg-white dark:bg-midnight-navy"` (`resources/views/pages/servers/⚡index.blade.php:100`); empty state with icon+CTA (`:41-55`); table wrapped in `x-table-scroll` (`:57`). |
| Server create (⚡create) | GET /servers/create name `servers.create` (`routes/web.php:18`) | resources/views/pages/servers/⚡create.blade.php (`pages::servers.create`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/subheading`, `flux:card`, `flux:input/select/button/checkbox`, `flux:modal`, `flux:icon`, `x-view-public-key-modal` (`resources/views/pages/servers/⚡create.blade.php:236-334`) | Create server, pick SSH key, optionally create preferred destination and test connection. | Uses `data-test` hooks (e.g. `add-server-submit` `:300`, `server-preferred-destination` `:274`); dark-paired classes; responsive `sm:flex-row` actions (`:299`). |
| Server show (⚡show) | GET /servers/{server} name `servers.show` (`routes/web.php:19`) | resources/views/pages/servers/⚡show.blade.php (`pages::servers.show`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:card/heading/button/badge/modal/table/icon/callout`, `x-storage-type`, `x-storage-size`, `x-stale-badge`, `x-table-scroll` (`resources/views/pages/servers/⚡show.blade.php:1640-1715`, `:1845-2055`) | Server detail: discovery/probe facts, storage items, app identity, advisories/migration scripts, manual action modals. | Very large single page (many concerns); sticky/action patterns mixed; copy-script/confirm modals use `data-test` (`:1654` disk layout region). Responsive tables rely on `x-table-scroll`. |
| Server edit (⚡edit) | GET /servers/{server}/edit name `servers.edit` (`routes/web.php:20`) | resources/views/pages/servers/⚡edit.blade.php (`pages::servers.edit`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/subheading/card/input/select/button/checkbox/modal`, `x-view-public-key-modal` (`resources/views/pages/servers/⚡edit.blade.php:1-35` header + form body) | Edit server connection/settings and preferred destination; re-test connection. | Mirrors create form structure (consistent); uses shared public-key modal trait (`resources/views/pages/servers/⚡edit.blade.php:12-23`). |
| Server classifications (⚡classifications) | GET /servers/{server}/classifications name `servers.classifications` (`routes/web.php:22`) | resources/views/pages/servers/⚡classifications.blade.php (`pages::servers.classifications`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/subheading/table/badge/button/dropdown/modal/callout`, `x-table-scroll`, `x-storage-type/size` (`resources/views/pages/servers/⚡classifications.blade.php:1-45`) | Per-server classification resolution: confirm/disagree likely, resolve unknown, bulk resolve, promote corrections, rebuild plan. | Rich action surface with many `data-test` hooks (e.g. `mark-persistent/regeneratable/derived` around `:120-170` in template); conditional row/snippet toggles (`:55-60` style). |
| Server plan (⚡plan) | GET /servers/{server}/plan name `servers.plan` (`routes/web.php:23`) | resources/views/pages/servers/⚡plan.blade.php (`pages::servers.plan`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/card/table/badge/button/modal/icon`, `x-table-scroll`, `x-recovery-score-card`/status UI (`resources/views/pages/servers/⚡plan.blade.php:1-45`) | Backup plan manifest, finalize/block state, run backup, show recovery score context. | Encodes blocking-ASK semantics in UI state (see §6); uses policy/backup status enums (`:3-27`). |
| Server migrate (⚡migrate) | GET /servers/{server}/migrate name `servers.migrate` (`routes/web.php:25`) | resources/views/pages/servers/⚡migrate.blade.php (`pages::servers.migrate`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/card/select/button/badge/modal/callout/progress`, `x-table-scroll` (`resources/views/pages/servers/⚡migrate.blade.php:1-40`) | One-click migration/deploy flow: select source backup/app, run deployment/migration, show status/logs. | Large operational page with many enums/states (`:3-37`); relies on polling/progress conventions; responsive behavior depends on table-scroll wrappers. |
| Server report (⚡report) | GET /servers/{server}/reports/{report} name `servers.report` (`routes/web.php:24`) | resources/views/pages/servers/⚡report.blade.php (`pages::servers.report`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/button/modal/card/table`, `x-recovery-score-card` style report sections (`resources/views/pages/servers/⚡report.blade.php:1-35`) | View/export/delete a generated server report snapshot. | Authorizes report ownership on mount (`resources/views/pages/servers/⚡report.blade.php:25-34`); export uses `ReportExporter` (`:10`). |
| Server verification (⚡verification) | GET /servers/{server}/verification name `servers.verification` (`routes/web.php:21`) | resources/views/pages/servers/⚡verification.blade.php (`pages::servers.verification`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/card/table/badge/button/modal/icon`, `x-recovery-score-card`/run details (`resources/views/pages/servers/⚡verification.blade.php:1-35`) | Verification runs, restore-test status, recovery score, report generation trigger. | Uses URL-bound run selection `#[Url(as: "run")]` (`resources/views/pages/servers/⚡verification.blade.php:31-33`); status enums drive badges (`:6-20`). |

### Classifications
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Classifications overview (⚡index) | GET /classifications name `classifications.index` (`routes/web.php:27`) | resources/views/pages/classifications/⚡index.blade.php (`pages::classifications.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/table/badge/button/dropdown/modal`, `x-table-scroll` (`resources/views/pages/classifications/⚡index.blade.php:1-35`) | Cross-server classification review with promotion/snippet actions. | Shares resolution/promote patterns with per-server classifications page (`:11-14`); empty/loading behavior handled in-page. |

### Plans
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Plans overview (⚡index) | GET /plans name `plans.index` (`routes/web.php:33`) | resources/views/pages/plans/⚡index.blade.php (`pages::plans.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/table/badge/button/icon`, `x-table-scroll`, `x-ops.in-flight`/progress conventions (`resources/views/pages/plans/⚡index.blade.php:1-35`) | List backup plans across servers with status/finalization/backup state. | In-flight dismissal state (`resources/views/pages/plans/⚡index.blade.php:24-33`); uses plan finalization/savings-related services. |

### Restores
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Restore create (⚡create) | GET /restores/create name `restores.create` (`routes/web.php:37`) | resources/views/pages/restores/⚡create.blade.php (`pages::restores.create`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/card/select/button/modal/input/callout`, `livewire:restore.file-browser` (`resources/views/pages/restores/⚡create.blade.php:8-36`) | Create restore from backup snapshot to a fresh target path (never in-place). | URL-bound preselection (`#[Url]` props at `:35+` in component); path/target selection guarded by services (`:15-19`). |

### Backups
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Backup destinations (⚡destinations) | GET /backups/destinations name `backups.destinations` (`routes/web.php:35`) | resources/views/pages/backups/⚡destinations.blade.php (`pages::backups.destinations`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:heading/table/button/modal/input/select/badge/callout`, `x-table-scroll` (`resources/views/pages/backups/⚡destinations.blade.php:1-40`) | Manage backup destinations/repositories, test connection, purge/delete/cancel runs. | Connection test is bounded two-phase probe in service layer (see §5/§3 notes); UI exposes status/retention forms (`:3-27`). |

### Metrics
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Metrics (⚡index) | GET /metrics name `metrics.index` (`routes/web.php:31`) | resources/views/pages/metrics/⚡index.blade.php (`pages::metrics.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `x-stat-card`, `x-backup-savings-card`, `x-sparkline`, `flux:icon/heading` (`resources/views/pages/metrics/⚡index.blade.php:1-30`) | Metrics dashboard (unknown rate trend, backup success, savings). | Responsive grid/cards; unknown-rate threshold coloring in view (`text color` logic around stat card use in page body); empty state with chart-bar icon. |

### Alerts
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Alerts (⚡index) | GET /alerts name `alerts.index` (`routes/web.php:29`) | resources/views/pages/alerts/⚡index.blade.php (`pages::alerts.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `flux:table/badge/button/modal/icon/heading`, `x-table-scroll`, pagination (`resources/views/pages/alerts/⚡index.blade.php:1-35`) | List/dismiss/delete alerts for authenticated user. | Modal confirm IDs tracked in component state (`resources/views/pages/alerts/⚡index.blade.php:16-24`); pagination via `WithPagination` (`:13-14`). |

### Activity
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Activity (⚡index) | GET /activity name `activity.index` (`routes/web.php:15`) | resources/views/pages/activity/⚡index.blade.php (`pages::activity.index`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`) | `x-ops.in-flight`, `flux:table/badge/icon/heading`, `x-table-scroll`, pagination (`resources/views/pages/activity/⚡index.blade.php:1-35`) | Activity feed for backups/restores/verifications/migrations. | Polls in-flight state (`wire:poll.3s` in view; component computes run feed `:27-35`); empty state icon+copy; URL filters `type/state` (`:18-22`). |

### Settings
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Settings layout | GET /settings redirect to `settings/profile` (`routes/settings.php:6`) | resources/views/pages/settings/layout.blade.php (included by settings pages) | Used inside app layout via settings pages (`resources/views/layouts/app.blade.php:1`) | `flux:navlist`, `flux:navlist.item`, `flux:separator`, `flux:heading/subheading` (`resources/views/pages/settings/layout.blade.php:1-20`) | Settings secondary navigation + heading/subheading slot. | Only place `flux:navlist*` is used (`resources/views/pages/settings/layout.blade.php:3-10`); responsive splits at `md` (`:1-13`). |
| Profile (⚡profile) | GET /settings/profile name `profile.edit` (`routes/settings.php:8`) | resources/views/pages/settings/⚡profile.blade.php (`pages::settings.profile`) | `x-layouts::app` -> `app.sidebar` (`resources/views/layouts/app.blade.php:1`); uses settings layout partial | `flux:heading/subheading/input/button`, form actions (`resources/views/pages/settings/⚡profile.blade.php:1-40`) | Edit profile name/email. | Uses Volt component with validation rules trait (`:3-18`); standard settings form pattern. |
| Appearance (⚡appearance) | GET /settings/appearance name `appearance.edit` (`routes/settings.php:14`, verified middleware) | resources/views/pages/settings/⚡appearance.blade.php (`pages::settings.appearance`) | `x-layouts::app` -> `app.sidebar`; settings layout partial | `flux:radio.group/radio` or appearance controls + timezone input/button (`resources/views/pages/settings/⚡appearance.blade.php:1-30`) | Appearance mode + timezone settings. | Timezone persisted on user (`:14-29`); pairs with top-bar appearance menu (`resources/views/components/top-bar.blade.php:22-45`). |
| Security (⚡security) | GET /settings/security name `security.edit` (`routes/settings.php:16-20`, password.confirm) | resources/views/pages/settings/⚡security.blade.php (`pages::settings.security`) | `x-layouts::app` -> `app.sidebar`; settings layout partial | `flux:input/button/modal/badge`, passkey/two-factor subcomponents (`resources/views/pages/settings/⚡security.blade.php:1-40`) | Password, 2FA/passkeys security settings. | Sensitive route behind `password.confirm` (`routes/settings.php:17-20`); includes Livewire event listeners (`#[On]` in component). |
| SSH Keys (⚡ssh-keys) | GET /settings/ssh-keys name `ssh-keys.index` (`routes/settings.php:10`) | resources/views/pages/settings/⚡ssh-keys.blade.php (`pages::settings.ssh-keys`) | `x-layouts::app` -> `app.sidebar`; settings layout partial | `flux:table/button/modal/input/callout/badge`, `x-table-scroll`, `x-view-public-key-modal` (`resources/views/pages/settings/⚡ssh-keys.blade.php:1-40`, `:160-260`) | Manage SSH keys (generate/import/view/delete). | Has key-generation/import modals and table actions; uses modal close events (`:133-151`). |
| Audit Log (⚡audit-log) | GET /settings/audit-log name `audit-log.index` (`routes/settings.php:22-27`, password.confirm) | resources/views/pages/settings/⚡audit-log.blade.php (`pages::settings.audit-log`) | `x-layouts::app` -> `app.sidebar`; settings layout partial | `flux:table/select/input/button/badge`, `x-table-scroll` (`resources/views/pages/settings/⚡audit-log.blade.php:1-35`) | Filter/view audit log entries. | Sensitive route behind `password.confirm` (`routes/settings.php:23-26`); filter state as public properties (`:15-18`). |
| Two-factor recovery codes (⚡recovery-codes) | Rendered by security settings flow (no direct route in `routes/settings.php`; component under settings two-factor) | resources/views/pages/settings/two-factor/⚡recovery-codes.blade.php | Embedded in security/settings page context (app layout) | `flux:button`, recovery-code list/display (`resources/views/pages/settings/two-factor/⚡recovery-codes.blade.php:1-20`) | Show/regenerate 2FA recovery codes. | No standalone route; embedded behavior. Locked public state for codes (`:8-10`). |
| Two-factor setup modal (⚡two-factor-setup-modal) | Rendered by security settings flow (no direct route in `routes/settings.php`) | resources/views/pages/settings/⚡two-factor-setup-modal.blade.php | Embedded modal in security/settings context | `flux:modal/input/button/otp`-style setup UI (`resources/views/pages/settings/⚡two-factor-setup-modal.blade.php:1-25`) | Enable/confirm two-factor authentication. | No standalone route; modal component with locked setup state (`:12-22`). |
| Delete user form (⚡delete-user-form) | Rendered in profile/settings context (no direct route in `routes/settings.php`) | resources/views/pages/settings/⚡delete-user-form.blade.php | Embedded in app settings page | `flux:heading/subheading/button/modal.trigger`, includes delete-user modal (`resources/views/pages/settings/⚡delete-user-form.blade.php:7-21`) | Entry point to account deletion confirmation. | Danger action styled via `variant="danger"` (`:14-16`); no standalone route. |
| Delete user modal (⚡delete-user-modal) | Rendered by delete-user form (no direct route in `routes/settings.php`) | resources/views/pages/settings/⚡delete-user-modal.blade.php | Embedded modal in app settings page | `flux:modal/input/button` and Livewire action (`resources/views/pages/settings/⚡delete-user-modal.blade.php:1-25`) | Confirm password and delete authenticated user. | No standalone route; enforces current-password validation rule (`:11-24`). |

### Auth
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Login | GET /login (Fortify; view referenced as `auth.login`, route name `login` used in templates)  | resources/views/pages/auth/login.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`, `resources/views/layouts/auth/simple.blade.php:1-20`) | `x-auth-header`, `x-auth-session-status`, `x-passkey-verify`, `flux:input/checkbox/button/link` (`resources/views/pages/auth/login.blade.php:1-35`) | Authenticate user (password + passkey option). | Dark-mode-ready classes (`dark:text-zinc-400` in footer `:45-49`); uses `data-test` on submit (`:37`). |
| Register | GET /register (Fortify; `register` named route referenced) | resources/views/pages/auth/register.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `x-auth-header`, `x-auth-session-status`, `flux:input/button/link` (`resources/views/pages/auth/register.blade.php:1-33`) | Create account. | Uses `data-test="register-user-button"` (`:24`); password rules rendered inline (`:18-21`). |
| Forgot password | GET /forgot-password (Fortify; `password.request`/`password.email` referenced) | resources/views/pages/auth/forgot-password.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `x-auth-header`, `x-auth-session-status`, `flux:input/button/link` (`resources/views/pages/auth/forgot-password.blade.php:1-25`) | Request password reset link. | Simple single-field form; dark text variants present (`:21`). |
| Reset password | GET /reset-password/{token} (Fortify; `password.update` referenced) | resources/views/pages/auth/reset-password.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `x-auth-header`, `x-auth-session-status`, `flux:input/button` (`resources/views/pages/auth/reset-password.blade.php:1-30`) | Set a new password from reset token. | Hidden token field (`:11-13`); includes password confirmation + rules (`:18-23`). |
| Confirm password | GET /confirm-password (Fortify; `password.confirm.store` referenced) | resources/views/pages/auth/confirm-password.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `x-auth-header`, `x-auth-session-status`, `x-passkey-verify`, `flux:input/button` (`resources/views/pages/auth/confirm-password.blade.php:1-20`) | Re-confirm password/passkey before sensitive action. | Supports passkey confirmation path (`:7`); submit has `data-test` (`:14-16`). |
| Verify email | GET /email/verify (Fortify; `verification.send` referenced) | resources/views/pages/auth/verify-email.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `flux:text/button/icon` (`resources/views/pages/auth/verify-email.blade.php:1-31`) | Prompt user to verify email / resend verification. | Uses `text-recovery-teal` for status message (`resources/views/pages/auth/verify-email.blade.php:8`) as decorative/status styling (not a link/button accent). |
| Two-factor challenge | GET /two-factor-challenge (Fortify; `two-factor.login.store` referenced) | resources/views/pages/auth/two-factor-challenge.blade.php | `x-layouts::auth` -> `auth.simple` (`resources/views/layouts/auth.blade.php:1`) | `x-auth-header`, `flux:otp/input/field/button` and Alpine state (`resources/views/pages/auth/two-factor-challenge.blade.php:1-40`) | Complete login with TOTP/recovery code. | Client-side toggle between OTP and recovery code (`:4-28`); focus management present. |

### Onboarding
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Welcome tour (⚡welcome-tour) | No dedicated route; mounted by dashboard query/state (`?tour=1` / first-time flag) and rendered as `livewire:pages::onboarding.welcome-tour` (`resources/views/pages/dashboard/⚡index.blade.php:168`, `resources/views/pages/onboarding/⚡welcome-tour.blade.php:15-37`) | resources/views/pages/onboarding/⚡welcome-tour.blade.php (`pages::onboarding.welcome-tour`) | Embedded in dashboard (app layout) | `flux:modal`, `flux:heading/text/button/icon` (`resources/views/pages/onboarding/⚡welcome-tour.blade.php:65-123`) | Five-slide first-run/replay onboarding tour with docs links. | Docs links/slide IDs are a claim site enforced by test (`tests/Feature/Onboarding/WelcomeTourLinksTest.php:5-50`); uses `data-test` for slide/next controls (`:79-117`). |

### Reports
| Page | Route (from routes/web.php or routes/settings.php) | Render entry | Layout | Key components used | Purpose | Observations (quality / consistency / responsive) |
|---|---|---|---|---|---|---|
| Recovery kit / export HTML | GET /recovery-kit/server/{server} name `recovery-kit.server`; GET /recovery-kit/destination/{destination} name `recovery-kit.destination` (`routes/web.php:39-40`) | resources/views/reports/export-html.blade.php (returned by `App\Http\Controllers\BackupRecoveryKitController`) | Standalone HTML document (no app/auth layout; own `<!DOCTYPE html>` at `resources/views/reports/export-html.blade.php:1-7`) | Raw HTML/CSS only; no Flux/Livewire components (`resources/views/reports/export-html.blade.php:8-40`) | Printable/exportable recovery kit report for server or destination. | Print-oriented styling (`@media print` rules present later in file; base styles `:8-35`); no dark-mode Flux tokens, self-contained CSS. |

## 3. Conventions audit

- RETAIN — `resources/css/app.css:11-45` — Tokenized `@theme` block defines brand/neutral colors and `--font-sans`; keeps palette/typography centralized in CSS-first Tailwind v4.
- RETAIN — `resources/css/app.css:47-58` — `.dark` remaps accent/brand tokens (`--color-access-blue`, `--color-recovery-teal`, slate tokens) for dark surfaces, preserving the Access Blue interactive pairing.
- RETAIN — `resources/css/app.css:60-71` — Base layer normalizes border color defaults for all elements; consistent baseline across pages.
- RETAIN — `resources/css/app.css:73-87` — Shared focus treatment (`ring-2 ring-accent ...`) for `input/textarea/select [data-flux-control]`; consistent keyboard/focus visibility.
- RETAIN — `resources/css/app.css:73-87` — Form/input styling is centralized via Flux control selectors (`[data-flux-field]` grid gap, `[data-flux-label]` tight leading, input/textarea/select focus ring) rather than per-page input classes.
- RETAIN — `resources/css/app.css:60-71` — Base spacing/radius groundwork is minimal; border-color baseline is normalized while component radius/shadow are delegated to Flux/classes (`rounded-md`, `rounded-xl`, `shadow-sm`) used in shared components (`resources/views/components/stat-card.blade.php:44-62`, `resources/views/components/table-scroll.blade.php:5-14`).
- RETAIN — `resources/views/pages/servers/⚡create.blade.php:236-334` — Form inputs/selects use Flux components (`flux:input/select/checkbox`) and consistent spacing/gap classes (`gap-6`, `gap-4`) for form layout.
- RETAIN — `resources/css/app.css:111-126` — `.row-action` uses `var(--color-access-blue)` with color-mix borders/hover and a dark background override; keeps row actions on Access Blue with dark pairing.
- RETAIN — `resources/css/app.css:127-147` — `.row-action-danger` defines red danger styling with explicit `.dark` variants/hover states; danger remains visually distinct and dark-safe.
- RETAIN — `resources/css/app.css:89-109` — Print rules (`.print:hidden`, `.report-paper`, `@page`, light print background) support report/export printing without leaking dark UI styling.
- RETAIN — `resources/views/components/row-action.blade.php:1-4` — Shared row-action wrapper maps `danger` to `.row-action-danger` and defaults `size="sm" variant="outline"`; avoids per-page button drift.
- RETAIN — `resources/views/components/table-scroll.blade.php:1-14` — Shared horizontal-scroll wrapper provides consistent overflow, ring, radius, focus ring, and optional `wire:poll.3s`; standardizes table responsiveness.
- RETAIN — `resources/views/components/stat-card.blade.php:1-62` — Shared stat-card metric/trend layout and threshold color mapping (`recovery-teal`/`access-blue`/red) centralizes dashboard/metrics card rendering.
- RETAIN — `resources/views/components/stat-card.blade.php:44-62` — Card spacing/radius/shadow/border are standardized (`rounded-xl border ... p-6 shadow-sm` and `space-y`/gap usage in body); consistent elevation and padding across dashboard/metrics.
- RETAIN — `resources/views/components/recovery-score-card.blade.php:28-44` — Recovery score card uses the same radius/border/shadow/spacing pattern (`rounded-xl border ... p-6 shadow-sm`, `space-y-3`, `gap-3`), matching stat-card elevation.
- RETAIN — `resources/views/components/table-scroll.blade.php:5-14` — Table wrapper standardizes border/radius and focus spacing (`rounded-lg/rounded-xl`, `ring-1`, padding `px-4`, focus ring offset) for scroll containers.
- RETAIN — `resources/views/components/recovery-score-card.blade.php:1-44` — Recovery score card renders the six named components and RTO/unknown-bytes formatting; keeps score semantics colocated and consistent.
- RETAIN — `resources/views/components/storage-type.blade.php:1-15` — Storage type renders `mount_type`/tmpfs as badges and uses neutral `—` when absent; separates mount type display from data nature.
- RETAIN — `resources/views/components/stale-badge.blade.php:1-19` — Stale indicator has explicit heading/badge variants with amber badge styling; consistent stale semantics.
- RETAIN — `resources/views/components/app-logo.blade.php:1-13` — Logo component centralizes brand mark + app name and supports sidebar/brand variants; avoids duplicate logo markup.
- RETAIN — `resources/views/components/app-logo-icon.blade.php:1-11` — Icon uses `currentColor` strokes and `text-recovery-teal` class hook; decorative teal usage is isolated to the mark.
- RETAIN — `resources/views/layouts/app/sidebar.blade.php:3-104` — App shell composes sidebar + top bar + toast group with `@persist('toast')` and `@fluxScripts`; consistent page chrome.
- RETAIN — `resources/views/layouts/app/sidebar.blade.php:14-82` — Sidebar nav groups/platform-manage IA use Flux sidebar items with `:current` route checks; consistent navigation state handling.
- RETAIN — `resources/views/layouts/app.blade.php:1-5` — App layout delegates to `x-layouts::app.sidebar`; single composition point for authenticated pages.
- RETAIN — `resources/views/layouts/auth/simple.blade.php:1-20` — Auth layout centers brand mark and card content on cloud/midnight background; consistent auth shell.
- RETAIN — `resources/views/partials/head.blade.php:1-42` — Shared head loads meta/title, favicons, theme-color, Bunny font preload via `@fluxAppearance`/`@vite`, and dark-mode bootstrap script; consistent document head.
- RETAIN — `resources/views/partials/settings-heading.blade.php:1-5` — Shared settings heading/subheading + separator standardizes settings page headers.
- RETAIN — `resources/views/components/top-bar.blade.php:1-47` — Top bar renders breadcrumbs, bell indicator, theme menu, and user menu with `variant="ghost"` icon triggers and no hand-rolled trigger colors.
- RETAIN — `resources/views/components/desktop-user-menu.blade.php:1-24` — User menu uses `flux:profile`/`flux:menu` defaults and a POST logout form; consistent account affordance.
- RETAIN — `resources/views/pages/servers/⚡index.blade.php:100-110` — Table action cell is sticky with `bg-white dark:bg-midnight-navy`, keeping actions visible during horizontal scroll while matching surfaces.
- RETAIN — `resources/views/pages/servers/⚡create.blade.php:236-334` — Create form uses Flux field components and explicit `data-test` hooks (`add-server-submit`, destination/SSH controls) for stable interaction/testing.
- RETAIN — `resources/views/pages/settings/layout.blade.php:3-10` — Settings secondary nav uses `flux:navlist`/`flux:navlist.item` with route-driven links (including replay tour); isolated, consistent settings navigation.
- RETAIN — `resources/views/pages/activity/⚡index.blade.php:55-76` — Activity page uses `x-ops.in-flight` plus table/pagination structure; long-running status is surfaced through shared in-flight component, not ad-hoc spinners.
- RETAIN — `resources/views/pages/alerts/⚡index.blade.php:13-24` — Alerts page tracks modal target IDs as component state and uses pagination; confirmation flows are explicit.
- RETAIN — `resources/views/pages/backups/⚡destinations.blade.php:1-40` — Destinations page composes explicit enums/services for connection checks, purge, cancel/delete; operational actions are modeled, not inline shell logic.
- RETAIN — `resources/views/pages/onboarding/⚡welcome-tour.blade.php:65-123` — Tour modal uses slide-index state and `data-test` hooks for next/complete actions; onboarding flow is deterministic/testable.
- RETAIN — `resources/views/reports/export-html.blade.php:1-40` — Export report is standalone printable HTML with self-contained CSS and no app shell dependencies; appropriate for recovery-kit delivery.
- ELIMINATE — `resources/views/pages/servers/⚡show.blade.php:1-44` (and file size/structure) — Monolithic page mixes discovery, storage, identity, advisories, migration, and modal orchestration in one component; raises consistency/regression risk versus smaller page sections.
- ELIMINATE — `resources/views/pages/servers/⚡show.blade.php:1654-1715` — Disk-layout/manual table sections use bespoke table markup patterns inside the page; less consistent than shared `x-table-scroll`/table conventions used elsewhere.
- ELIMINATE — `resources/views/reports/export-html.blade.php:8-35` — Export HTML defines local `--report-blue-*` CSS variables instead of consuming app brand tokens/classes; branding is visually close but mechanically detached.
- ELIMINATE — `resources/views/pages/auth/verify-email.blade.php:8` — Status text uses `text-recovery-teal` for a semantic status message; teal is allowed as decorative but this is a one-off status color choice not shared as a named status pattern.
- ELIMINATE — `resources/views/pages/servers/⚡index.blade.php:110-116` — "View" action uses a plain `flux:button` while adjacent row actions use `x-row-action`; action control styling is mixed within the same table.
- ELIMINATE — `resources/views/pages/settings/layout.blade.php:7` — "Replay welcome tour" is rendered as a navlist item linking to dashboard query (`?tour=1`) rather than a settings-local action pattern; mixes navigation and action semantics.
- ELIMINATE — `resources/views/pages/dashboard/⚡index.blade.php:216-219` — "No classifications yet" is rendered as ad-hoc muted text instead of a shared empty-state component/pattern used on other pages.


## 4. Branding rules and pinned tests

**Settled decisions (from `.ai/rules/branding.md`, `.ai/rules/brand.md`):**
- `.ai/rules/branding.md:1-5` — Storvanta UI/product identity is settled; do not re-litigate without explicit approval.
- `.ai/rules/branding.md:7-15` — Interactive elements use Access Blue `#2563EB` in light and `#60A5FA` in dark, always with dark-paired variants; teal (`#10796b` / `#36c7b7`) is decorative only and never used for links/buttons/interactive states.
- `.ai/rules/branding.md:21-23` — Top-bar icon triggers (bell, theme toggle, user menu) keep Flux ghost/default treatment (no hand-rolled blue/hover classes); Access Blue remains for links/primary actions.
- `.ai/rules/branding.md:25-33` — Flat ladder-style visuals; no skeuomorphism/3D/stock photos; Instrument Sans (400/500/600/700) via Bunny; no new typeface.
- `.ai/rules/branding.md:34-42` — Logo/favicon assets are reused, never redrawn (`public/` favicons + `resources/views/components/app-logo-icon.blade.php`); `site/public/*` copies stay byte-identical to app copies.
- `.ai/rules/branding.md:48-55` — Recurring brand idioms get class-level pest guards; when a branded surface changes, update its guard in the same task.
- `.ai/rules/brand.md:1-5` — Before touching UI colors/brand markup/favicon/copy, read `docs/storvanta-site-identity.md`; `docs/ui-foundations.md` owns in-app badge/component idioms (Flux default + status accent pattern, dark variants).

**Pest tests pinning brand/UI idioms (file + what it asserts):**
- `tests/Feature/BrandAssetsTest.php:10-21` — `x-app-logo-icon` renders `text-recovery-teal` and does not contain starter-kit SVG path (`M17.2 5.633`).
- `tests/Feature/BrandAssetsTest.php:23-35` — `public/favicon.svg` contains `Storvanta` and midnight navy `#14243A`.
- `tests/Feature/BrandAssetsTest.php:37-52` — `resources/css/app.css` binds accent tokens to Access Blue with required dark foreground pair; rejects `neutral-800`/`white` accent bindings.
- `tests/Feature/BrandAssetsTest.php:54-68` — `site/public` favicon/logo-copy assets (`favicon.svg`, `apple-touch-icon.png`, `favicon.ico`) are byte-identical to `public/` copies.
- `tests/Feature/BrandAssetsTest.php:70-75` — `site/public/favicon.svg` carries Storvanta mark and midnight navy background.
- `tests/Feature/Layout/SidebarTest.php:28-35` — Sidebar brand link renders `text-recovery-teal` (Storvanta mark) on dashboard.
- `tests/Feature/Layout/SidebarTest.php:37-45` — Sidebar renders `data-test="app-version"` with the configured app version string.
- `tests/Feature/Layout/TopBarTest.php:28-33` — Top bar renders `data-test="top-bar"`.
- `tests/Feature/Layout/TopBarTest.php:35-44` — Top bar theme trigger has no hand-rolled Access Blue classes (keeps ghost/default treatment).
- `tests/Feature/Layout/TopBarTest.php:46-55` — Desktop user menu keeps default chevron/label treatment (no hand-rolled blue classes).
- `tests/Feature/Pages/DashboardServerListTest.php:141-152` — Dashboard server rows use `x-row-action` outline Access Blue treatment (`row-action`, `data-flux-button="outline"`, no `data-color`).
- `tests/Feature/ServersIndexTest.php:58-68` — Servers index row actions use `x-row-action` outline Access Blue treatment.
- `tests/Feature/Settings/SshKeysPageTest.php:122-135` — SSH key row actions use `x-row-action` outline treatment (and no `data-color`).
- `tests/Feature/Backups/DestinationsPageTest.php:64-80` — Destination row actions use shared `row-action` outline treatment.
- `tests/Feature/Servers/ClassificationResultsTest.php:975-983` — Classifications empty-state icon uses `text-recovery-teal` decorative treatment.
- `tests/Feature/Onboarding/WelcomeTourLinksTest.php:5-50` — Welcome tour renders five slides and every `storvanta.app` "Learn more" URL maps to an existing `site/*.md` page containing the fragment words.


## 5. Documentation verification

Classification: **VERIFIED** = claim matches implementation evidence; **OUTDATED** = claim conflicts with implementation; **UNIMPLEMENTED** = documented but not present in code; **UNKNOWN** = cannot be confirmed from inspected evidence.

### AGENTS.md
- VERIFIED — `AGENTS.md:43-45` "All host interaction goes through `ServerExecutor`" matches the contract in `app/Contracts/ServerExecutor.php:10-20` (sole `execute`/`disconnect` interface) and SSH-only implementation `app/Services/Ssh/SshServerExecutor.php:1-40`.
- VERIFIED — `AGENTS.md:47-50` "Parse on Laravel side, never on remote host" matches probe parsing in Laravel (`app/Services/ConnectionProbe/DockerProbe.php:1-40` parses raw CLI output) and no shipped remote jq/python/go requirement in code paths.
- VERIFIED — `AGENTS.md:52-55` "Never SSH as root by default" matches SSH executor connection config using configured `ssh_user` / key (`app/Services/Ssh/SshServerExecutor.php:24-55`) and privileged checks routed as explicit commands (`app/Services/Ssh/SshServerExecutor.php:78-120` uses executor methods; no blanket root login flow).
- VERIFIED — `AGENTS.md:57-63` "`data_nature` and `tier` are separate" matches enums `app/Enums/DataNature.php:5-13` and `app/Enums/Tier.php:5-11` and schema/model fields (`database/migrations/2026_08_28_071255_create_classifications_table.php:16-24`, `app/Models/Classification.php:20-37`).
- VERIFIED — `AGENTS.md:65-67` "A confidence number never changes behavior" matches classification persistence of confidence as value (`app/Models/Classification.php:29-37`) and policy resolution branching on `data_nature`/`tier` only (`app/Services/Backup/BackupPolicyResolver.php:19-47`).
- VERIFIED — `AGENTS.md:69-73` "Backup policy is a pure function..." matches `app/Services/Backup/BackupPolicyResolver.php:19-47` (static matrix by data_nature/tier) and plan builder computing policy at build time (`app/Services/BackupPlanBuilder.php:80-120`, `:180-214`).
- VERIFIED — `AGENTS.md:75-78` "UNKNOWN paths block plan finalization. REGENERATABLE paths don't" matches policy matrix (`app/Services/Backup/BackupPolicyResolver.php:31-46`, UNRESOLVED/UNKNOWN/Likely-regeneratable -> ASK/REVIEW outcomes) and finalization gate on blocking ASK (`app/Services/PlanFinalization.php:15-48`).
- VERIFIED — `AGENTS.md:80-84` "Curated classification rules live in config/classification_rules.php..." matches `config/classification_rules.php:1-40` and rule application path (`app/Services/Classification/RuleTableClassifier.php:1-40`); user corrections are a separate model (`app/Models/UserClassificationCorrection.php:1-40`).
- VERIFIED — `AGENTS.md:86-88` "Restores are never in-place" matches restore target validation requiring empty/non-existing/non-system path (`app/Services/Restore/RestoreRunner.php:52-120`) and remote restore creating target dir then restoring into it (`app/Services/Restore/RestoreRunner.php:146-210`).
- VERIFIED — `AGENTS.md:90-92` "Disk Layout Advisor output is a reviewable script, never auto-executed" matches script generator returning commands/text (`app/Services/DiskLayout/ScriptGenerator.php:34-90`) and no executor call in generator.
- VERIFIED — `AGENTS.md:94-95` "Root-written host trees... RootTree service..." matches `app/Services/Shared/RootTree.php:16-60` (prepare boundary via root container mkdir+chown non-recursive; remove/move via root container) and restore using `RootTree` (`app/Services/Restore/RestoreRunner.php:76-160`).

### .ai/rules/branding.md
- VERIFIED — `.ai/rules/branding.md:9-15` Access Blue interactive + teal decorative-only matches CSS tokens (`resources/css/app.css:36-58`) and component usage (`resources/views/components/row-action.blade.php:3`, `resources/views/components/app-logo-icon.blade.php:5`).
- VERIFIED — `.ai/rules/branding.md:21-23` ghost top-bar icon triggers matches `resources/views/components/top-bar.blade.php:22-33` and `app/Livewire/Alerts/BellIndicator.php:94-113` (ghost/unstyled trigger classes, no blue hover classes).
- VERIFIED — `.ai/rules/branding.md:27-33` Instrument Sans via Bunny matches `vite.config.js:3-19` and `resources/css/app.css:12`.
- VERIFIED — `.ai/rules/branding.md:36-42` favicon/logo reuse + byte-identical site copies matches assets (`public/favicon.svg`, `site/public/favicon.svg`) and guard `tests/Feature/BrandAssetsTest.php:54-75`.
- VERIFIED — `.ai/rules/branding.md:50-55` recurring idiom class-level pest guards matches existing guards (`tests/Feature/Onboarding/WelcomeTourLinksTest.php:5-50`, `tests/Feature/Pages/DashboardServerListTest.php:141-152`, `tests/Feature/ServersIndexTest.php:58-68`).

### .ai/rules/brand.md
- VERIFIED — `.ai/rules/brand.md:1-3` points to `docs/storvanta-site-identity.md` for brand decisions and `docs/ui-foundations.md` for in-app badge/component idioms; both docs exist (`docs/storvanta-site-identity.md:1`, `docs/ui-foundations.md:1`) and are referenced by in-app components/tests (`resources/views/components/app-logo-icon.blade.php:1`, `tests/Feature/BrandAssetsTest.php:10`).
- VERIFIED — `.ai/rules/brand.md:3` badge/component idiom guidance is reflected by shared status components using Flux/status-accent patterns (`resources/views/components/storage-type.blade.php:1-15`, `resources/views/components/stale-badge.blade.php:1-19`, `resources/views/components/row-action.blade.php:1-4`).
- UNKNOWN — `.ai/rules/brand.md:3` "Flux default, status accent only" is a guidance claim; compliance is partial by inspection but not mechanically enforced by a dedicated test across all badges/components (`tests/Feature/BrandAssetsTest.php:37-52` covers accent tokens only).

### docs/architecture.md
- VERIFIED — `docs/architecture.md:53-76` ServerExecutor as sole host-interaction boundary matches `app/Contracts/ServerExecutor.php:10-20` and `app/Services/Ssh/SshServerExecutor.php:1-40`.
- VERIFIED — `docs/architecture.md:69-74` "no AgentServerExecutor in v1" matches codebase (only `SshServerExecutor` implementation; no agent executor class under `app/Services`).
- VERIFIED — `docs/architecture.md:83-99` three hard boundaries (StorageItem/Classification/BackupPlanItem) match models/migrations (`app/Models/StorageItem.php:40-90`, `app/Models/Classification.php:26-40`, `app/Models/BackupPlanItem.php:27-45`).
- VERIFIED — `docs/architecture.md:121-139` root-written host trees / RootTree protocol matches `app/Services/Shared/RootTree.php:16-106` and restore/backup usage (`app/Services/Restore/RestoreRunner.php:76-160`, `app/Services/Backup/ResticBackupRunner.php:96-140`).
- VERIFIED — `docs/architecture.md:141-176` Proxmox host facts + `is_proxmox_guest` as host-level classification input matches migration/model (`database/migrations/2026_09_05_000002_add_proxmox_guest_to_host_facts_table.php:14-18`, `app/Models/HostFact.php:32-55`) and escalation resolver usage (`app/Services/DiskLayout/EscalationResolver.php:19-52`).

### docs/classification-model.md
- VERIFIED — `docs/classification-model.md:8-27` two-axis model (`data_nature`, `tier`) matches enums and persistence (`app/Enums/DataNature.php:5-13`, `app/Enums/Tier.php:5-11`, `app/Models/Classification.php:20-37`).
- VERIFIED — `docs/classification-model.md:61-83` confidence display-only / no behavior change matches policy resolver using only enum axes (`app/Services/Backup/BackupPolicyResolver.php:19-47`).
- VERIFIED — `docs/classification-model.md:109-151` resolution precedence (EXPLICIT host fact/correction -> CONFIDENT rules -> LIKELY heuristic -> UNKNOWN unresolved) matches runner flow (`app/Services/ClassificationRunner.php:50-170`) and rule classifier (`app/Services/Classification/RuleTableClassifier.php:20-90`).
- VERIFIED — `docs/classification-model.md:195-236` curated rules in `config/classification_rules.php` matches `config/classification_rules.php:1-40` and loader use (`app/Services/Classification/RuleTableClassifier.php:1-40`).

### docs/backup-model.md
- VERIFIED — `docs/backup-model.md:30-74` policy matrix as pure function of (data_nature, tier) matches `app/Services/Backup/BackupPolicyResolver.php:19-47`.
- VERIFIED — `docs/backup-model.md:76-109` plan builder computes policy (not stored recommendation entity) and finalization blocks ASK-flagged plans matches `app/Services/BackupPlanBuilder.php:180-233` and `app/Services/PlanFinalization.php:15-48`.
- VERIFIED — `docs/backup-model.md:111-149` REGENERATABLE included/review vs UNKNOWN/UNRESOLVED blocking ASK matches resolver/finalization (`app/Services/Backup/BackupPolicyResolver.php:31-46`, `app/Services/PlanFinalization.php:33-48`).
- VERIFIED — `docs/backup-model.md:214-260` non-interactive restic invocation and snapshot/manifest handling matches `app/Services/Backup/ResticBackupRunner.php:88-170`.
- VERIFIED — `docs/backup-model.md:318-359` restore destination must be fresh and never in-place matches `app/Services/Restore/RestoreRunner.php:52-120` and restore execution path (`app/Services/Restore/RestoreRunner.php:146-210`).

### docs/verification-model.md
- VERIFIED — `docs/verification-model.md:33-88` weighted Recovery Score (six components / 100 total) matches `app/Services/Verification/RecoveryScoreCalculator.php:35-88`.
- VERIFIED — `docs/verification-model.md:90-126` staleness cap and unknown-data penalty match `app/Services/Verification/RecoveryScoreCalculator.php:90-146`.
- VERIFIED — `docs/verification-model.md:140-191` verified restore test exists as executed restore/boot/health verification path (not just checksum) matches `app/Services/Verification/RestoreTestRunner.php:118-210` and `app/Jobs/RunVerificationJob.php:1-80`.
- VERIFIED — `docs/verification-model.md:210-247` restore-safety advisory is VM/LXC branch logic and script generation only matches `app/Services/DiskLayout/ScriptGenerator.php:57-156` and `app/Services/DiskLayout/EscalationResolver.php:19-67`.

### resources/views/pages/onboarding/⚡welcome-tour.blade.php
- VERIFIED — `resources/views/pages/onboarding/⚡welcome-tour.blade.php:15-37` defines five slides and docs URLs (`storvanta.app/*`) that correspond to live site pages; enforced by `tests/Feature/Onboarding/WelcomeTourLinksTest.php:5-50`.
- VERIFIED — `resources/views/pages/onboarding/⚡welcome-tour.blade.php:65-123` slide copy includes "Classifications", "backup plans/repositories", "Restore & verification" semantics matching product flows (classifications/plan/restore/verification routes in `routes/web.php:22-40`).
- UNKNOWN — `resources/views/pages/onboarding/⚡welcome-tour.blade.php:15-37` URLs point to `https://storvanta.app/...` (production docs host); this audit did not verify deployed site content, only local `site/*.md` existence via `tests/Feature/Onboarding/WelcomeTourLinksTest.php:22-49`.


## 6. Domain semantics the UI must express

1. **`tier` vs `data_nature` are separate concepts (never merged; never one shared UNKNOWN)**
- Current rendering: classification rows show both `data_nature` and `tier` badges side-by-side (`resources/views/pages/servers/⚡classifications.blade.php:1205-1212`; overview uses same pair at `resources/views/pages/classifications/⚡index.blade.php:260-267`).
- Visual distinction needed: always render as two labeled axes (nature + tier), with distinct badge colors/labels; never collapse into one enum/value and never reuse a single "UNKNOWN" label for both axes.

2. **`data_nature` values (PERSISTENT / REGENERATABLE / DERIVED / NOT_BACKABLE / UNRESOLVED)**
- Current rendering: enum labels/colors come from `app/Enums/DataNature.php:14-35`; rendered as badges in classification and plan views (`resources/views/pages/servers/⚡classifications.blade.php:1205-1208`, `resources/views/pages/servers/⚡plan.blade.php:479-483`).
- Visual distinction needed: each nature must be visually distinguishable (especially PERSISTENT vs DERIVED/REGENERATABLE vs UNRESOLVED/NOT_BACKABLE) because policy/restore semantics differ.

3. **`tier` values (EXPLICIT / CONFIDENT / LIKELY / UNKNOWN)**
- Current rendering: enum labels/colors come from `app/Enums/Tier.php:13-32`; rendered as badges (`resources/views/pages/servers/⚡classifications.blade.php:1209-1212`, `resources/views/pages/classifications/⚡index.blade.php:264-267`).
- Visual distinction needed: UNKNOWN must read as "needs human decision"; LIKELY as "heuristic confirmation needed"; CONFIDENT/EXPLICIT as stronger evidence, without implying data_nature.

4. **Confidence display (number that never changes behavior)**
- Current rendering: confidence is shown as `(NN%)` only for LIKELY rows (`resources/views/pages/servers/⚡classifications.blade.php:1213-1217`, `resources/views/pages/classifications/⚡index.blade.php:268-272`).
- Visual distinction needed: show confidence as secondary metadata near tier; never style it as a control/threshold and never branch UI actions by percentage (policy logic is enum-based in `app/Services/Backup/BackupPolicyResolver.php:19-47`).

5. **UNKNOWN blocks plan finalization; REGENERATABLE does not**
- Current rendering: plan page shows "Blocking issues (N)" / blocking alert and disables finalize when blocking items exist (`resources/views/pages/servers/⚡plan.blade.php:342-357`, `:519-553`); builder/finalizer enforce the rule (`app/Services/BackupPlanBuilder.php:104-119`, `app/Services/PlanFinalization.php:33-48`).
- Visual distinction needed: blocking state must be explicit and item-level (which rows block). REGENERATABLE can be flagged/reviewed but must not be presented as a finalization blocker by itself.

6. **Policy derived per (`data_nature`, `tier`) pair**
- Current rendering: plan rows display policy badge/text from resolved plan item (`resources/views/pages/servers/⚡plan.blade.php:500-509`); policy is computed by `app/Services/Backup/BackupPolicyResolver.php:19-47` and materialized by `app/Services/BackupPlanBuilder.php:191-214`.
- Visual distinction needed: show policy as a derived outcome of the pair (with reason), not as an independent user-set truth; UI should make the pair -> policy linkage legible.

7. **Include / exclude / ask-review reasons**
- Current rendering: plan table shows reason text per item (`resources/views/pages/servers/⚡plan.blade.php:510-512`) and summary counts by policy (`resources/views/pages/servers/⚡plan.blade.php:430-448`); reasons come from resolver/builder (`app/Services/Backup/BackupPolicyResolver.php:20-46`, `app/Services/BackupPlanBuilder.php:200-213`).
- Visual distinction needed: reason must stay attached to each item (especially ASK/REVIEW/EXCLUDE) so users can see why a path is included, excluded, or blocked.

8. **Recovery Score (formula) and the three-way distinction: backup completed vs integrity checked vs restore verified**
- Current rendering: score card shows total and six components including `Backup completed`, `DB dump integrity`, `Verified restore test passed` (`resources/views/components/recovery-score-card.blade.php:4-44`); values come from `app/Models/RecoveryScore.php`/calculator (`app/Services/Verification/RecoveryScoreCalculator.php:35-88`, weights/components per docs/verification-model.md:33-88).
- Visual distinction needed: present these as different checks with different meanings (backup ran, dump/integrity evidence, actual restore verification). Do not collapse into one "verified" badge/state.

9. **Restore warnings and stack relaunch / recovery commands**
- Current rendering: restore success callout warns target may not be running and shows stack relaunch commands (`docker compose ... up -d`) when applicable (`resources/views/pages/restores/⚡create.blade.php:525-541`); recovery kit export renders operator-facing recovery script/commands (`resources/views/reports/export-html.blade.php:186-260`).
- Visual distinction needed: warnings must be visually stronger than informational text and colocated with the exact command/context (fresh restore target, not in-place; manual relaunch required).


## 7. Brand assets

- `public/favicon.ico` — Binary ICO favicon (file signature `00000100`, per `file` output during audit). Referenced by `resources/views/partials/head.blade.php:13` and site copy parity test `tests/Feature/BrandAssetsTest.php:54-68`.
- `public/favicon.svg` — SVG favicon, `viewBox="0 0 512 512"` (`public/favicon.svg:2`) with `#14243A` background (`:3`) and Storvanta mark/title (`:4-7`). Referenced by `resources/views/partials/head.blade.php:14` and pinned by `tests/Feature/BrandAssetsTest.php:23-35`.
- `public/apple-touch-icon.png` — PNG Apple touch icon, `180 x 180`, 8-bit RGBA (`file` output during audit). Referenced by `resources/views/partials/head.blade.php:15` and parity-pinned by `tests/Feature/BrandAssetsTest.php:54-68`.
- `resources/views/components/app-logo.blade.php` — Blade component rendering brand mark + app name via `x-app-logo-icon` and Flux brand slots (`resources/views/components/app-logo.blade.php:1-13`); used by sidebar/auth layouts (`resources/views/layouts/app/sidebar.blade.php:16`, `resources/views/layouts/auth/simple.blade.php:11`).
- `resources/views/components/app-logo-icon.blade.php` — SVG mark component, `viewBox="0 0 40 40"` with teal decorative class `text-recovery-teal` (`resources/views/components/app-logo-icon.blade.php:1-11`); reused by `app-logo` and auth layout (`resources/views/components/app-logo.blade.php:3-8`, `resources/views/layouts/auth/simple.blade.php:11`) and pinned by `tests/Feature/BrandAssetsTest.php:10-21`.

**Reference sites (every reference found by grep / direct inspection):**
- `public/favicon.ico`: `resources/views/partials/head.blade.php:13`; parity assertion `tests/Feature/BrandAssetsTest.php:57-66`.
- `public/favicon.svg`: `resources/views/partials/head.blade.php:14`; content/parity assertions `tests/Feature/BrandAssetsTest.php:23-35`, `tests/Feature/BrandAssetsTest.php:57-75`.
- `public/apple-touch-icon.png`: `resources/views/partials/head.blade.php:15`; parity assertion `tests/Feature/BrandAssetsTest.php:57-66`.
- `resources/views/components/app-logo.blade.php`: `resources/views/layouts/app/sidebar.blade.php:16`; component definition `resources/views/components/app-logo.blade.php:1-13`.
- `resources/views/components/app-logo-icon.blade.php`: `resources/views/components/app-logo.blade.php:3-8`; `resources/views/layouts/auth/simple.blade.php:11`; `tests/Feature/BrandAssetsTest.php:10-21`.

