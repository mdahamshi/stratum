# UI Foundations

Read this before building ANY screen in any phase. It exists so 13 phases of UI work,
built across many separate agent sessions, end up looking like one coherent product
instead of a patchwork of whatever each session improvised.

This is deliberately minimal — a working convention beats a full design system this
early (per `AGENTS.md`'s "don't over-invest" note on Phase 1.6). Extend it if a real
gap shows up, but don't pre-build for needs that don't exist yet.

## Component library: Flux (free tier)

`livewire/flux` ships by default in the official `laravel/livewire-starter-kit`, which
this project was scaffolded from — **confirm it's already installed before adding it**
(check `composer.json` for `livewire/flux`). It's the official Livewire component
library, Tailwind-based, native dark mode, accessible out of the box.

**Use Flux components for**: buttons, form inputs (text/select/checkbox/radio),
dropdowns, modals/dialogs, badges, tooltips, tabs. Don't hand-roll a Tailwind button
class when `<flux:button>` already exists — consistency comes from reusing the same
handful of primitives everywhere, not from careful manual class copying.

**Free tier does NOT include**: charts, date picker, calendar, command palette, kanban
board. If a future phase needs one of these (Phase 8's Recovery Score trend, Phase 13's
metrics dashboard), that's a deliberate decision point — either buy Flux Pro, use a
lightweight standalone library, or build a minimal custom component. Flag it when it
comes up rather than guessing.

**Do NOT introduce a second component library.** If Flux is missing something, solve it
with plain Tailwind utilities first. Don't reach for a different Livewire UI kit
"just for this one component" — that's exactly how visual inconsistency creeps in.

## Theme: light/dark, Flux's native mechanism

Use Flux's built-in dark mode support (CSS variables / `dark:` variants), not a custom
theme system. Respect the user's OS preference by default; a manual toggle is a
reasonable Phase 1.6 addition but not required — check what the starter kit already
provides before building one from scratch.

Font: Inter, per Flux's own recommendation (`fonts.bunny.net`, already referenced in
Flux's installation docs) — use it unless there's a concrete reason not to.

## Status/enum color conventions

This app has several enums that render as badges throughout the UI (`Tier`,
`DataNature`, `Policy`, `DiskLayoutAdvisoryStatus`, backup/restore/verification
statuses). **Pick one color mapping now and use it everywhere** — a `Tier::CONFIDENT`
badge should be the same color on the classification review screen, the backup plan
screen, and anywhere else it appears.

**Storvanta brand: teal = verified/settled, blue = interactive — identity doc §2/§9; token classes auto-swap dark pairs**

Suggested mapping (adjust if you have a strong preference, but write down whatever you
land on and don't drift from it):

| Concept | Value | Suggested color | Rationale |
|---|---|---|---|
| **Tier** | EXPLICIT | teal (recovery-teal) | Settled, verified — nothing to worry about |
| | CONFIDENT | blue (access-blue) | High confidence, still worth a glance |
| | LIKELY | amber | Needs a confirmation click |
| | UNKNOWN | red | Needs action, blocks plan finalization |
| **DataNature** | PERSISTENT | teal (recovery-teal) | Always backed up — the "safe", verified state |
| | REGENERATABLE | amber | Included but flagged — costs something to lose |
| | DERIVED | zinc | Cheap, disposable, low visual weight |
| | UNRESOLVED | red | Same urgency as UNKNOWN tier |
| **Policy** | REQUIRED | blue (access-blue) | Matches PERSISTENT (interactive — backup required) |
| | EXCLUDE | slate | Matches DERIVED |
| | REVIEW | amber | Matches REGENERATABLE |
| | ASK | red | Matches UNKNOWN/UNRESOLVED |
| **DiskLayoutAdvisoryStatus** | DETECTED | amber — needs attention |
| | SCRIPT_GENERATED | blue (access-blue) — in progress |
| | USER_CONFIRMED_RUN | blue (access-blue) — in progress |
| | RESTORE_VERIFIED | teal (recovery-teal) — done, verified |
| | STALE | red — needs re-review |
| **StorageItem** | staleness | amber — the mount no longer exists |
| **BackupStatus** | QUEUED | gray — waiting |
| | RUNNING | blue (access-blue) — in progress |
| | COMPLETED | teal (recovery-teal) — done, verified |
| | FAILED | red — failed |
| | CANCELED | amber — canceled |
| **RestoreStatus** | QUEUED | gray — waiting |
| | RUNNING | blue (access-blue) — in progress |
| | COMPLETED | teal (recovery-teal) — done, verified |
| | FAILED | red — failed |
| | CANCELED | amber — canceled before or during the run |
| **DeploymentStatus** | PENDING | gray — waiting |
| | RUNNING | blue (access-blue) — in progress |
| | SUCCEEDED | teal (recovery-teal) — done, verified |
| | FAILED | red — failed |
| | SKIPPED | amber — skipped |
| **RunState** | IN_FLIGHT | gray or zinc while the underlying status is queued/pending, blue when running — the feed colors from each domain's status enum |
| | SUCCEEDED | teal (recovery-teal) — done, verified |
| | FAILED | red — failed |
| | CANCELED | amber — canceled |
| | SKIPPED | amber — skipped |
| **VerificationRunStatus** | QUEUED | zinc — waiting |
| | RUNNING | blue (access-blue) — in progress |
| | PASSED | teal (recovery-teal) — passed, verified |
| | FAILED | red — failed |
| **AlertType** | VOLUME_GROWTH | amber — attention needed |
| | DISK_USAGE | red — critical |
| | REQUIRED_MOUNT_GONE | red — critical |
| | BACKUP_FAILED | red — critical |
| | RESTORE_FAILED | red — critical |
| | VERIFICATION_FAILED | red — critical |
| | RESTORE_COMPLETED | teal (recovery-teal) — done, verified |

Notice `Tier`/`DataNature`/`Policy` intentionally share a red/amber/blue/teal rhythm
across all three enums — since `backup-model.md`'s policy table is a pure function of
the other two, keeping their colors in visual sync reinforces that relationship instead
of fighting it (e.g. a REGENERATABLE+CONFIDENT row reading amber/blue/amber tells the
same story the table does).

Implement as a small helper (e.g. a `TierBadge`/`StatusBadge` Blade component or a
trait method on the enums themselves returning a Flux badge color) — write it once in
Phase 1.6 or early Phase 1.7, reuse everywhere. Don't inline color logic per-screen.

## Size/byte formatting

`StorageItem.size_bytes` needs one shared formatting helper, not inline
`number_format($bytes / 1073741824, 2) . ' GB'` scattered per screen (current state of the
server detail StorageItem list). Two requirements a naive formatter misses:

- **Auto-scale units.** A fixed "always show GB" format makes small real values (a few KB
  config directory) round to `0.00 GB`, which is visually indistinguishable from "no data."
  Scale the unit to the magnitude (`B`/`KB`/`MB`/`GB`/`TB`) so a real small value reads as
  e.g. `42 KB`, not `0.00 GB`.
- **Distinguish null from zero.** `size_bytes = null` (sizing failed, or a tmpfs mount that
  was never sized) and `size_bytes = 0` (measured, and genuinely empty) are different facts
  and must render differently — e.g. `—` reserved exclusively for null, never reused for a
  real small/zero value. A user should never have to guess whether a dash means "empty"
  or "we don't know."

Build this as a single Blade component or enum-adjacent helper (e.g. a `FormatsBytes` trait
or a `ByteSize` value object with a `->toHuman()` method) used everywhere `size_bytes`
renders — the server detail StorageItem list (`docs/build-order.md` §1.7), the backup plan
manifest (Phase 3), and anywhere else a size shows up. Right-align size columns per the list/table
convention.

*Chosen approach (Phase 1.6):* `App\Support\ByteSize` value object — immutable, pure PHP,
no Blade/Livewire/Facade dependency. `ByteSize::from($bytes)->toHuman()` returns the
auto-scaled string (`4 KB`, `1.5 GB`); zero → `'0 B'`. `toHuman()` returns **null** for
null input — the caller renders null per context (Blade uses the convenience
`toNullableHuman()`, which returns `'—'`). This keeps the UI dash out of the value object.
Binary units, base-1024 ladder (B → KB → MB → GB → TB → PB); promotes at ≥ 1024 in
current unit. Precision: 1 decimal KB, 2 decimals for MB+ (trailing zeros stripped).
Negative inputs clamped to 0.

## Long text in tables and detail rows

Flux tables default to `table-fixed whitespace-nowrap`; long diagnostic values (errors, paths,
JSON, command output) must opt out so the table does not widen:

- Wrap with `whitespace-pre-wrap break-words` (or `break-all` for unbroken tokens) on the
  wrapping element; keep the block `min-w-0`.
- Cap height with `max-h-* overflow-y-auto`; never `overflow-auto` in a table cell.
- Copy affordance: use the shared `x-copyable-text` component (icon-only button, `shrink-0`)
  for diagnostic text when the full value matters.
- Prefer wrapping over truncation for diagnostics; truncate only identifiers that remain
  copyable.

Precedents: `x-failure-note` uses `max-h-24 overflow-y-auto whitespace-pre-wrap break-all`;
the run-details cells use `x-copyable-text` with `max-h-20` (results `max-h-32`) and
`break-all`.

## Layout conventions

- **Persistent nav shell** (Phase 1.6): Servers / Backups / Settings sections. Keep it
  simple — a left sidebar or top bar, whichever Flux's own examples default to, don't
  design a custom nav pattern.
- **List/table screens** (Server list, StorageItem list, BackupPlanItem list, etc.):
  consistent column ordering habit — name/identifier first, status/badge column early
  (scannable), size/metric columns right-aligned, actions last. Use the same table
  component/styling across every list screen in the app. Every `flux:table` must be
  wrapped in `<div class="...overflow-hidden rounded-xl px-4 ring-1...">` — the `px-4`
  is required because `flux:table` renders with zero horizontal padding by default, and
  rows flush to the container edge look broken. This applies identically to list tables,
  detail page sub-tables (disk layout, storage items), and any future table in the app.
- **Detail screens** (Server detail, etc.): a consistent header (name + key badges) +
  body pattern, not a bespoke layout per model.
- **Empty states**: every list screen needs one (Phase 1.6 calls this out for "no
  servers yet" specifically — extend the same pattern to any other list that can be
  empty, e.g. "no backup plans yet"). Flux has no dedicated `empty-state`
  component, so compose one from Flux primitives (card + icon + heading + text +
  button) — the "No servers yet" block on `pages/servers/index.blade.php` (file is
  `⚡index.blade.php` in the repo — the `⚡` prefix signals a Livewire 4
  single-file page component) is the reference implementation.
- **Destructive action confirmations**: any irreversible action (delete Server, which
  cascades per the Phase 0 patch session's `cascadeOnDelete()` decision) needs an
  explicit confirmation modal — use Flux's modal component, don't ship a bare button
  wired directly to a destructive action.

### Server pages (Phase 1.7)

The Server management flow follows the conventions above and adds three decisions the
next phase should not re-litigate:

- **Add Server probes synchronously, then scans async.** `save()` runs
  `HostConnectionTester` (one benign `'true'` over SSH) to catch hostname/key typos
  before the row exists, then creates the server as `CONNECTING` and dispatches a
  `ServerDiscoveryJob`. The probe alone is 8 SSH round trips; discovery is 4N+ — both
  are long-running, so the request returns immediately and the show page polls until
  the worker flips the status to `CONNECTED` or `FAILED` (resolved in §1.7; the
  previous synchronous approach is overridden). Both services disconnect their session
  at batch end, so no leak.
- **Connectivity check = `execute($server, 'true')`, not a new contract method.**
  `HostConnectionTester` closes the Phase 1.1 probe-only gap *without widening the
  frozen `ServerExecutor` contract* — see `.ai/rules/services.md`. The three SSH
  exceptions render three distinct messages (host unreachable / auth failed / timed
  out).
- **Edit only re-checks connectivity when a connection field changed.** Renaming a
  server must not require the host to be reachable; changing hostname/port/user/key
  re-runs the same pre-save check and blocks the save on failure, mirroring create.
- **SSH keys are per-user, not per-server.** The Add/Edit server form shows a
  dropdown of the user's keypairs (label + fingerprint), never a raw private-key
  textarea. Keypairs are generated by the app (see `build-order.md` §1.8), stored
  encrypted at rest via Laravel's `encrypted` cast, and only the public key is
  displayed to the user with copy-to-clipboard + deploy-to-authorized_keys
  instructions. Revoking a key in use is blocked, listing the servers that depend
  on it. The legacy `servers.ssh_key` column was dropped in 1.8; SSH auth reads
  `ssh_key_id` → `UserSshKey.private_key` only. A key-management surface
  (list/generate/revoke/view-public) lives under Settings / SSH Keys.
- **Page components authorize in `mount()`.** show authorizes `view`, edit authorizes
  `update`, and the detail page's re-scan/delete actions authorize `update`. Combined
  with user-scoped queries this means a non-owner is blocked at page render (403) —
  test non-owner access via HTTP `assertForbidden`, not a `Livewire::test()->call()`
  (mount throws before any action).

## Authorization & ownership

Every user-owned model is protected by a Laravel policy registered explicitly in
`App\Providers\AppServiceProvider::registerPolicies()`. Ownership is **direct**
(`Server.user_id`, `UserClassificationCorrection.user_id`) or **transitive through
the owning `Server`** — `HostFact`, `Application`, `StorageItem`, `BackupPlan`,
`Backup`, `Restore`, `VerificationRun`, `RecoveryScore` via `server_id`;
`Classification` and `DiskLayoutAdvisory` via `storageItem()->server`;
`BackupPlanItem` via `plan()->server`. Never add a denormalized `user_id` column to a
server-reachable model to make policy-writing easier — the ownership chain already
exists, and the policies traverse it.

**Every Livewire component that reads or mutates a user-owned model must call
`$this->authorize(...)` / `Gate::authorize(...)` first** (established Phase 1.6, see
`docs/build-order.md` §1.6). An unauthorized request must surface as a 403 — never a
silent empty result. Policy-enforcement feature tests prove this end to end via an
in-test HTTP probe (`TestCase::registerAuthorizationProbe()` in `tests/TestCase.php`)
until real feature routes exist.

*Render-path computed properties may degrade (return null) instead of surfacing a 403; the 403 contract applies to mutating actions only.* Amended 2026-11-15 (task-1037). See `resources/views/pages/servers/⚡migrate.blade.php:508-511`.

**Nav shell (Phase 1.6 state):** the default authenticated layout is `layouts::app`
(sidebar). The "Manage" group carries three items — **Servers** (live, renders the
empty state), **Backups** (live; Destinations, Repositories, Run History), and
**Settings** (links to the existing `profile.edit`). Future phases add their own destinations rather than restyling the shell.

### Repositories tab (Backup Destinations page)

The Backups page keeps **Destinations** and **Run History** and adds a flat
**Repositories** tab with columns: **Server**, **path**, **Status**, **Last
backup**, **Size**, **Retention**, **Actions**. The tab is horizontally
scrollable on small screens inside a wrapper with `overflow-x-auto`, `tabindex="0"`
and `role="region"`, with no separate mobile table. Status color mapping:
Initialized → teal (recovery-teal), Not initialized → gray, Preferred → blue
(access-blue), Historical → gray, Error → red. Brand tokens: Access Blue
interactive, Recovery Teal verified/healthy states and the Initialized repository state, Instrument Sans UI, system
mono technical values, dark pairs on every color, Flux free components,
viewport-capped modals.

## Domain-specific components worth building once, reusing everywhere

These recur across multiple phases — build each as a shared component the first time
it's needed, don't rebuild ad hoc per phase:

- **Reason-string display** — `Classification.reason` and `BackupPlanItem.reason` both
  carry the "TIER via SOURCE: raw signal" format established in
  `.ai/rules/classification.md`. Render it consistently (e.g. monospace or a subtle
  distinct style) so a user learns to recognize "this is the system explaining itself"
  at a glance. Enum label pairs (data_nature / tier) render in the same mono treatment as reason strings — the classification provenance register (landed with task-964).
- **Script/code display block** — Phase 4's Disk Layout Advisor scripts need a
  monospace, syntax-highlighted, copyable code block. Build this once; it's likely
  reusable for other "show generated shell output" needs later (e.g. verification
  logs).
- **Score/metric card** — Phase 8's Recovery Score card is the most visually important
  piece in the whole app per `roadmap.md`'s explicit framing. Don't design it as a
  one-off inline in that phase's session — treat it as a genuine component with its own
  short design pass, since it's the screen most likely to actually be shown to a
  client.
- **Lifecycle/status stepper** — `DiskLayoutAdvisoryStatus`'s five-state lifecycle
  (`DETECTED → SCRIPT_GENERATED → USER_CONFIRMED_RUN → RESTORE_VERIFIED`, or `STALE`)
  is exactly the kind of thing worth a small reusable stepper/timeline component rather
  than a plain text status line, given the UI foundation checklist already asks for
  this display explicitly.

## Buttons: icons via the icon= prop
Flux button slots wrap content in a `<span>` during loading, and the Tailwind preflight rule `svg{display:block}` causes slot icons to stack above the label. **Use the `icon=` prop instead of slot icons on `wire:click` buttons** — the icon becomes a direct child of `<button>`.

**Safe: slot icons are fine on** `:href` buttons, `flux:modal.trigger` buttons, and `x-on:click` buttons.

**Unsafe: slot icons on `wire:click` buttons** — always use `icon=` prop instead. The 8 shipped-broken buttons are listed in `.ai/rules/pages.md` §Flux button icons.

## Buttons: variant & size hierarchy
Variant encodes action weight per view region, not global page identity. One
primary per view region — the region's single main action; primary is also for
form submits, empty-state CTAs, page-header main actions (Re-scan, Add
Destination), and modal confirm buttons. Same action family keeps the same
icon everywhere (arrow-path for scan/classify, play for run actions) regardless
of variant. Never add a second primary to the same row/region. Re-classify
(xs outline, row header) vs Re-scan (primary, page header) is an intentional
context difference, not drift.

Button matrix by view region:

- Page-header and main actions: `variant="primary"` at Flux's default size.
- Secondary and toolbar actions: variant="outline" or variant="filled" at the default size; compact filter toolbars and form helpers may use size="sm".
- Table row actions render through `<x-row-action>` (it supplies `size="sm" variant="outline"` and `class="row-action"`), pass an `icon` and a visible label, and forward `wire:click`/`href`/`data-test` as ordinary attributes.
- Destructive table row actions use `<x-row-action danger>`.
- Inline micro-actions inside dense forms: `size="xs" variant="outline"`.
- Icon-only row actions use `<x-row-action square icon="…" aria-label="…" title="…">` with an empty slot.
- Modal confirms: `variant="primary"` or `variant="danger"` at the default size.

`variant="ghost"` is reserved for icon-only controls.

Flux limitation: the `color` prop is applied only when `variant="primary"`
(`vendor/livewire/flux/stubs/resources/views/flux/button/index.blade.php:147`), so
`.row-action` and `.row-action-danger` are emitted by `<x-row-action>` and defined
unlayered in `resources/css/app.css` so they override Flux's outline utilities.

## General screen rules
- **Responsive:** Flux sidebar owns mobile collapse; grids follow the `sm:grid-cols-2 lg:grid-cols-4` rhythm like the server host-facts grid. Tables scroll inside `ui-table-scroll-area`; never a separate mobile table layout.
- **Dark/light:** Flux native `dark:` variants — every color carries its `dark:` pair. `html.dark` is the default shell; appearance via `window.Flux.applyAppearance`. Eyeball every new screen in both themes.
- **Copy:** wrap every user-facing string in `__()` (`{{ __('Storage optimization') }}`), passing dynamic values as named parameters (`{{ __('Measured :age', ['age' => $age]) }}`) — never string concatenation, so the string stays one translatable unit.

### Dates and timezones
- The account timezone is set in Appearance and affects display only.
- Per-plan schedules keep their own timezone.
- Human-facing report exports carry a zone label while JSON stays ISO-8601 UTC.

## What NOT to do

- Don't install a second UI kit "just this once."
- Don't hand-roll Tailwind classes for something Flux already provides a component for.
- Don't invent a new color per screen for the same enum value — check this doc first.
- Don't skip the empty-state/confirmation-modal conventions because a screen "is just a
  quick one" — inconsistency compounds fast across 13 phases of UI work.
- Don't over-build this doc itself. If a real gap shows up in a later phase that this
  doc doesn't cover, add a short section then — don't try to anticipate everything now.

## Table group-row pattern (heading rows inside flux:table)

When a table uses a heading row to visually separate groups of data rows (e.g., a "Stale"
heading above stale storage items), apply the **sanctioned group-row treatment** so the
separator is distinguishable from data rows:

Screen readers currently announce the heading row as an ordinary data cell; a rowgroup/aria-label affordance is a known gap — extend the pattern when one lands.

- **Row:** `class="bg-zinc-50 dark:bg-zinc-800/50"` on `<flux:table.row>`
- **Cell:** `class="px-3 py-2 font-medium"` on `<flux:table.cell>`
- **Icon:** a small Flux icon from the same family as the compose-stack header
  (`flux:icon.archive-box-x-mark variant="mini" class="text-zinc-500 dark:text-zinc-400 shrink-0"`)
- **Content:** wrapped in `<div class="flex items-center gap-2">` for icon + label alignment
- **Test convention:** the row carries `data-test="*-heading"` (e.g. `data-test="stale-heading"`);
  tests assert the row element has the `bg-zinc-50` class — a sanctioned exception under
  `.ai/rules/general.md` (the scoped utility-string rule), because this documented group-row
  pattern's classes are the pattern's contract.

Reference implementation: `resources/views/components/stale-badge.blade.php` (task-1041 centralized it) and the compose-stack header in `resources/views/pages/servers/⚡show.blade.php` (lines 1779-1783) and the stale heading rows in that file and `⚡plan.blade.php`.

Stale-treatment tiering: plan-level staleness warnings are callouts/banners (⚡plan:674, ⚡verification:518) and the plan-level amber badge on plans/⚡index.blade.php:266-270 ('Classifications changed') is intentionally separate from the item-level x-stale-badge component.
