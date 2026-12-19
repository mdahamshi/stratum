# Stage-A Page Guidelines

*Per-area page guidance for the Storvanta app. Grounded in `audit-findings.md` (§2 page inventory, §3 conventions, §6 domain semantic displays), `brand-identity.md`, `design-tokens.md`, `typography.md`, `components.md`, and `layouts.md`. Each area names its primary structure (a `layouts.md` §3 pattern), the components it uses, the domain displays it carries (with the semantic rules those displays must obey), and the key Stage-B improvements. Settled rules apply everywhere: Access Blue is the only interactive color (dark variant paired), teal is decorative/verified only, `tier` and `data_nature` are separate axes (never merged, never a shared "UNKNOWN"), confidence is display-only, status never relies on color alone, and restores are never in-place.*

### Dashboard

- **Primary structure:** Overview (stats/health, recent activity, attention needed). Use the `layouts.md` §3 "Overview pages" pattern inside the app shell.
- **Components used:** Page header (`type-h1` title + short description), `x-stat-card` grid, `flux:badge`, `x-storage-size`, `flux:link`/`flux:icon`, `flux:heading`/`flux:subheading`, `x-empty-state` (shared) for the classifications-empty case, `livewire:pages::onboarding.welcome-tour` mount point.
- **Domain displays carried:** Storage savings/coverage metrics (`x-storage-size`, tabular numeric); classification coverage counts (reference `data_nature`/`tier` concepts only as aggregate counts — when shown as badges they stay separate axes, label+icon, never merged); backup/verification/restore status badges (semantic color + label + icon). No Recovery Score band is rendered here beyond status linkage.
- **Key Stage-B improvements:** Replace the ad-hoc "No classifications yet" muted text with the shared `x-empty-state` (audit §3 eliminate). Keep stat-card threshold colors on semantic tokens. Ensure every status/coverage indicator is label+icon (not color alone) and keep interactive links on Access Blue.

### Servers index

- **Primary structure:** Tables/lists (search/filter, table, row actions, pagination/empty state). Overview-style summary may sit above the table but the table is primary.
- **Components used:** Page header with primary action ("Add server"), `x-table-scroll` + `flux:table.*`, `flux:link`, `flux:badge`, `x-row-action`, `flux:icon`, `x-stale-badge`, `x-storage-type`/`x-storage-size` where surfaced, `x-empty-state`.
- **Domain displays carried:** Server connection/health status (connected/failed/pending/stale — label+icon+text, never color alone; stale via `x-stale-badge` + "last seen", not amber alone). `storage type` is factual mount metadata (neutral), distinct from `data_nature`. Any size values use `x-storage-size` / `ByteSize::toHuman()`.
- **Key Stage-B improvements:** Unify row actions so the action column uses `x-row-action` consistently (replace the plain "View" `flux:button` mixing noted in audit §3). Keep the sticky action column on `--color-surface-secondary`. Standardize empty state to `x-empty-state`.

### Server detail

- **Primary structure:** Detail pages (header identity + status + primary actions, then content sections). Mixed with tables/lists for stacks/storage and operational workflow blocks.
- **Components used:** Page header (server name, status, primary actions), `flux:card` sections, `flux:table.*` / `x-table-scroll`, `x-row-action`, `x-storage-type`, `x-storage-size`, `x-stale-badge`, `flux:badge`/`flux:callout`/`flux:modal`, `x-code-block`/`x-copyable-text` for scripts/commands, `x-empty-state` per section.
- **Domain displays carried:** `data_nature` and `tier` shown as separate badges when classification is surfaced (separate axes, separate labels/icons/colors; confidence display-only beside `tier`). `storage type` is distinct from `data_nature`. Staleness via `x-stale-badge`+text. Recovery/verification status uses distinct check states (backup completed / integrity checked / restore verified) as separate line items, never one merged "Verified" pill. Paths/commands use mono technical styling and copy affordances.
- **Key Stage-B improvements:** Break the monolithic page into clear section components (audit §3 eliminate) while keeping one header + sectioned body. Replace bespoke table/script blocks with `x-table-scroll`/`x-code-block`. Keep action styling consistent (`x-row-action`). Make blocking/attention states explicit with callouts (label+icon+reason).

### Server create/edit/migrate

- **Primary structure:** Forms (for create/edit: sectioned fields, validation, sticky/clear actions). Migration is an operational workflow (status, progress, primary controls, logs/output) that also contains form-like selectors.
- **Components used:** Page header, `flux:card` form sections, `flux:input`/`flux:select`/`flux:checkbox`/`flux:field`/`flux:label`/`flux:description`/`flux:error`, `flux:button` primary/secondary, `flux:modal`, `x-view-public-key-modal`, `flux:callout`; migrate also uses `x-ops.in-flight`/progress, `x-table-scroll`, `flux:badge`, `x-code-block`/log output.
- **Domain displays carried:** Preferred destination is a factual configuration (no domain status color misuse). Migration status/progress badges carry label+icon+text (never color/animation alone); any size/path values use `x-storage-size` / mono path rules. No tier/data_nature editing here except through dedicated classification flows.
- **Key Stage-B improvements:** Standardize form section spacing (`space-6`/`space-8`) and max widths (`max-w-2xl`/`max-w-4xl`). Keep `data-test` hooks stable. For migrate, use the operational-workflow pattern (state, progress, primary control, output) and shared progress/empty states; keep Access Blue for actions.

### Server classifications

- **Primary structure:** Tables/lists with a review workflow (row actions and bulk resolve) — a tables/lists page that embeds an operational workflow for resolution.
- **Components used:** Page header, `x-table-scroll` + `flux:table.*`, `x-tier-badge` + `x-nature-badge` (separate), `flux:button`/`flux:dropdown`/`x-row-action`, `flux:modal`, `flux:callout`, `x-storage-type`/`x-storage-size`, `x-copyable-text`, `x-empty-state`.
- **Domain displays carried:** `tier` and `data_nature` as separate axes (distinct components/columns/colors/labels/icons). `tier=UNKNOWN` and `data_nature=UNRESOLVED` are different states and must never share one "Unknown" badge. Confidence is display-only metadata beside `tier` (e.g. "92%"), never a control and never behavior-driving. Blocking/needs-decision states (UNKNOWN/UNRESOLVED) are explicit (label+icon+reason) and connect to plan finalization blocking semantics. Storage type remains distinct from `data_nature`.
- **Key Stage-B improvements:** Replace ad-hoc badges with `x-tier-badge`/`x-nature-badge` pair; render confidence as secondary metadata only. Make bulk/row resolve actions consistent (`x-row-action`/button group). Keep reason strings in `type-technical-value` and show promotion/correction context with clear callouts.

### Plans

- **Primary structure:** Tables/lists for the plan index; the per-server plan detail follows Detail + table (manifest) with an operational finalize/run workflow.
- **Components used:** Page header, `x-table-scroll` + `flux:table.*`, `flux:badge`, `x-tier-badge`/`x-nature-badge`, `x-storage-size`, `x-row-action`/`flux:button`, `flux:callout` (blocking ASK), `x-ops.in-flight`/progress, `x-empty-state`.
- **Domain displays carried:** Policy outcome per item (INCLUDE/EXCLUDE/REVIEW/ASK) with label+icon+semantic color and a reason. `data_nature` and `tier` displayed separately; confidence display-only. UNKNOWN/UNRESOLVED items render as blocking ASK (explicit danger/warning callout + row state) and block plan finalization; REGENERATABLE is included but flagged for review (not blocking). Sizes/paths use `x-storage-size` and mono path rules.
- **Key Stage-B improvements:** Make the "blocked by unresolved/unknown" state unmistakable with a blocking callout naming the count/items (audit §6.5). Standardize plan-row reason rendering (include/exclude reason row pattern). Keep finalize/run as clear primary actions with loading/disabled states.

### Backups and destinations

- **Primary structure:** Tables/lists (destination table) plus form/modal for create/edit and an operational workflow for test/purge/delete actions.
- **Components used:** Page header with primary action, `x-table-scroll` + `flux:table.*`, `flux:modal`/`flux:input`/`flux:select`/`flux:field`, `x-row-action`/`flux:button`, `flux:badge`, `flux:callout`, `x-empty-state`, `x-copyable-text` for identifiers.
- **Domain displays carried:** Destination connection/test status as badge/callout (label+icon+text, never color alone). Backup run states distinguish "backup completed" from "integrity checked" and "restore verified" when shown — three separate checks/states, never one merged "Verified" pill. Sizes use `x-storage-size`.
- **Key Stage-B improvements:** Normalize row-action styling to `x-row-action` (audit §3). Make connection-test feedback an explicit alert/callout with text (not toast-only for failures). Use shared empty state and consistent modal/form spacing.

### Restore wizard

- **Primary structure:** Wizard (stepper/progress, step content, back/next, review/confirm). Never in-place.
- **Components used:** Page header, step indicator, `flux:card` step surfaces, `flux:select`/`flux:input`/`flux:field`, `livewire:restore.file-browser`, `flux:button` primary/secondary, `flux:callout` (safety warning), `x-copyable-text`/`x-code-block` for resulting commands/paths, `x-empty-state`.
- **Domain displays carried:** Restore target path is a fresh location (`type-technical-value`/mono, copyable); the UI states plainly that restore is never in-place (domain rule). Backup snapshot/source identity uses labels and technical values; sizes via `x-storage-size`. Status/progress uses label+icon+text (not color/animation alone).
- **Key Stage-B improvements:** Tokenize the stepper (current = Access Blue + "Step n of m" text; completed = success/check icon; pending = muted) so progress is not color-only. Add an explicit non-in-place safety callout at target selection. Keep file-browser and actions accessible (focus moves to step heading on advance).

### Verification

- **Primary structure:** Detail/overview hybrid for a selected run (Recovery Score + checks) plus tables/lists for runs/history and an operational workflow trigger.
- **Components used:** Page header, `x-recovery-score-card`, `flux:card`, `x-table-scroll` + `flux:table.*`, `flux:badge`, `x-ops.in-flight`/progress, `flux:button`/`x-row-action`, `flux:modal`/`flux:callout`, `x-empty-state`.
- **Domain displays carried:** Recovery Score display with band (0–39 Low, 40–69 Medium, 70–89 Good, 90–100 Excellent) — numeric score + band label + icon + band color, never color/number alone. The three checks are distinct line items: backup completed (`--color-check-backup-completed`), integrity checked (`--color-check-integrity-checked`), restore verified (`--color-check-restore-verified`) — never merged into one "Verified" pill. `data_nature`/`tier` context, if shown, remains on separate axes with display-only confidence.
- **Key Stage-B improvements:** Bind score bands and check states to the design-token semantic colors; ensure the component breakdown reads as evidence (labels + values). Keep run selection (URL `run`) and report generation actions clear, with loading/empty states.

### Metrics

- **Primary structure:** Overview (stats/health, charts/trends). Read-only.
- **Components used:** Page header, `x-stat-card` grid, `x-backup-savings-card`, `x-sparkline`/chart, `flux:icon`/`flux:heading`, `x-empty-state`.
- **Domain displays carried:** Unknown-rate trend (threshold coloring uses semantic tokens + label/text, not color alone). Backup success/savings use `x-storage-size` / numeric-data tokens with tabular figures. Recovery/verification aggregates must not collapse check states into one "verified" number without labels.
- **Key Stage-B improvements:** Add text summary/legend for charts and sparklines (audit/accessibility). Tokenize threshold colors to `--color-success/warning/danger` (or recovery band tokens) with visible labels. Standardize empty state.

### Alerts

- **Primary structure:** Tables/lists (alert feed) with row actions (dismiss/delete) and confirmation modals.
- **Components used:** Page header, `x-table-scroll` + `flux:table.*`, `flux:badge`, `flux:button`/`x-row-action`, `flux:modal`, `flux:icon`, pagination, `x-empty-state`.
- **Domain displays carried:** Alert severity/status badges (label+icon+semantic color, never color alone). Alerts may reference backup/verification/restore states — keep the three check states distinct when named. Timestamps/IDs use secondary/technical text styles.
- **Key Stage-B improvements:** Normalize action controls to `x-row-action` where tabular. Ensure confirmation modals follow the destructive-confirm pattern (specific labels, safe default focus). Use shared empty state.

### Activity

- **Primary structure:** Tables/lists (chronological feed) with an in-flight operational section above.
- **Components used:** Page header, `x-ops.in-flight`, `x-table-scroll` + `flux:table.*`, `flux:badge`, `flux:icon`, pagination, `x-empty-state`.
- **Domain displays carried:** Run states for backups/restores/verifications/migrations as badges (label+icon, not color alone). Distinguish backup completed / integrity checked / restore verified as separate states when present; never merge into one "Verified" badge. In-flight progress uses text + progress line (animation not sole signal; reduced-motion safe).
- **Key Stage-B improvements:** Standardize the in-flight section with `x-ops.in-flight`/`x-ops.progress-line` tokens and `aria-busy`/progress semantics. Keep filter state (type/state URL params) clear. Shared empty state.

### Settings

- **Primary structure:** Settings/form pages within the app shell, using the settings secondary nav (`resources/views/pages/settings/layout.blade.php`, `flux:navlist` + `flux:navlist.item`) and `x-partials.settings-heading` (`flux:heading`/`flux:subheading` + separator). Profile/appearance/security/SSH keys/audit log are sectioned forms or tables.
- **Components used:** Settings layout nav, page heading, `flux:input`/`flux:radio.group`/`flux:switch`/`flux:button`, `flux:table.*`/`x-table-scroll` (SSH keys, audit log), `flux:modal`/`x-view-public-key-modal`, `x-row-action`, `flux:badge`/`flux:callout`, `x-empty-state`.
- **Domain displays carried:** SSH key fingerprints/values as copyable technical values (`type-technical-value`, `x-copyable-text`). Audit entries show timestamps (tabular) and technical metadata. No tier/data_nature/Recovery Score semantics except where linked; any status badges remain label+icon.
- **Key Stage-B improvements:** Treat "Replay welcome tour" as an explicit action pattern, not a navlist item that behaves like navigation (audit §3 eliminate) while preserving the route to `dashboard` with `?tour=1`. Standardize settings form widths/spacing and row-action consistency. Keep sensitive routes (`password.confirm`) and their UI messaging explicit.

### Auth and onboarding

- **Primary structure:** Auth uses centered form pages on the auth shell (`x-layouts::auth` / `auth.simple`) — a focused single-card form, not the app dashboard shell. Onboarding is a wizard/modal overlay mounted by the dashboard (`livewire:pages::onboarding.welcome-tour`), not a standalone route.
- **Components used:** Auth: `x-auth-header`, `x-auth-session-status`, `flux:input`/`flux:checkbox`/`flux:button`/`flux:link`/`flux:otp`/`flux:field`, `x-passkey-verify`. Onboarding: `flux:modal`, `flux:heading`/`flux:text`/`flux:button`/`flux:icon`, slide state with `data-test` hooks.
- **Domain displays carried:** No `tier`/`data_nature`/Recovery Score. Auth status uses text+semantic color (avoid teal-as-status-text one-off; use the semantic success pattern). The welcome tour is a claim site: its five slides and "Learn more" docs links are product claims enforced by `tests/Feature/Onboarding/WelcomeTourLinksTest.php` and must be updated in the same task as any UI/flow/section-name/docs-path change the tour describes (see AGENTS.md / welcome-tour rule).
- **Key Stage-B improvements:** Replace the verify-email `text-recovery-teal` status one-off with the semantic success/verified pattern (icon + accessible text color, not teal link/text; audit §3 eliminate). Keep auth forms on Access Blue interactive tokens and the shared form/validation patterns. For the welcome tour, keep slide copy/links as a claim site: when a later task changes a named flow, section, default, or docs page the tour references, update the affected slide and keep the links/fragment expectations passing in the same task.
