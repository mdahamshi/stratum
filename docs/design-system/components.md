# Stage-A Component Catalog

Component reference for the Storvanta app. Grounded in `audit-findings.md` (inventory, conventions, defects), `brand-identity.md` (settled brand/semantic rules), `design-tokens.md` (color/typography/spacing/shape/layout/motion tokens), and `typography.md` (type roles). Settled decisions are not re-litigated: Access Blue (`--color-interactive` `#2563EB` light / `#60A5FA` dark, always paired) is the only interactive color; teal is decorative/verified only and never interactive; Instrument Sans is the UI face; existing logo/favicon assets are reused.

**How to read entries.** Each `###` entry gives: Purpose; Visual definition (tokens cited); Variants; Sizes; States; Responsive; Accessibility; Example; Use when; Avoid when; Mapping (existing Flux/Blade component + `EXTEND` / `NEW` / `RETIRE`). Mapping tags mean: `EXTEND` = existing component/pattern to refine onto tokens, `NEW` = genuinely missing, `RETIRE` = redundant/one-off pattern to fold into its peer.

**Global rules (apply to every entry).** Use tokens from `design-tokens.md` only (no hex in Blade, no one-off `text-[...]` sizes). Focus uses `--color-focus` (`ring-2`, `duration-fast`/`ease-out`; `motion-reduce` disables motion per §6). Status never relies on color alone: every status pairs its semantic color with a label and an icon (and reason text where relevant). `tier` and `data_nature` are separate axes with separate colors/labels; confidence is display-only metadata beside `tier`. The three check states (backup completed / integrity checked / restore verified) remain distinct line items, never one merged "Verified" pill.

## 1. Navigation

### App sidebar
- **Purpose:** Primary authenticated navigation and brand anchor (Platform: Dashboard/Activity/Metrics/Alerts; Manage: Servers/Classifications/Plans/Destinations/Restores).
- **Visual definition (tokens cited):** `--color-surface-secondary` background, `--color-border` 1px divider, `--color-brand-navy` brand context; nav labels `type-body`/`--color-text-primary`, section/group labels `type-label`/`--color-text-muted`; active/hover uses `--color-interactive` tint with `--color-interactive-hover` feedback; spacing `space-2` item gap, `space-4` group gap, `p-4` internal padding; radius `md` on items; icon mark uses `--color-verified-accent` (decorative only).
- **Variants:** expanded; collapsed (icon+tooltip); mobile sheet/drawer.
- **Sizes:** width `256px` expanded (layout token); collapsed rail `64px` equivalent; icon 20px.
- **States:** default, hover, active/current, focus-visible (`--color-focus` ring), disabled (muted, non-interactive).
- **Responsive:** collapsible below `lg` (`collapsible="mobile"`, toggle hidden at `lg` per audit §5); becomes sheet/drawer on small screens; content reflows to full width.
- **Accessibility:** `<nav>` landmark with label; `:current`/`aria-current="page"` on active item; keyboard reachable; focus ring visible; icon-only collapsed state exposes text tooltip/`aria-label`.
- **Example:** "Servers" group item active under Manage while viewing `/servers`; brand lockup links home.
- **Use when:** The authenticated app shell (`x-layouts::app.sidebar`).
- **Avoid when:** Auth/simple flows or standalone report/export HTML (those use their own layouts).
- **Mapping:** `resources/views/layouts/app/sidebar.blade.php` + `flux:sidebar`/`flux:sidebar.nav` + `x-app-logo` — **EXTEND** (tokenize colors/spacing; keep structure).

### Sidebar navigation item
- **Purpose:** A single routable destination in the sidebar (or settings sub-nav) with clear current-state.
- **Visual definition (tokens cited):** `type-body` (500 when active), `--color-text-secondary` default / `--color-text-primary` active; icon 20px `--color-text-muted` default; active background subtle `--color-interactive` tint (<=10% opacity feel) with left/indicator or weight change; hover `--color-interactive-hover` tint; radius `md`; padding `space-2`/`space-3`; `duration-base` color transition.
- **Variants:** default nav item; nav item with badge/count; settings nav item.
- **Sizes:** default (full label); collapsed (icon only).
- **States:** default, hover, active/current, focus-visible, disabled.
- **Responsive:** label hidden in collapsed/mobile-rail mode; touch target >= 40px height.
- **Accessibility:** link element with `aria-current="page"` when active; status/count badges inside item include text; status never relies on color alone.
- **Example:** "Classifications" with current indicator; "Replay welcome tour" action-like item (see Avoid).
- **Use when:** Navigating to a route within the product IA.
- **Avoid when:** The action mutates state or is contextual (use a button/row action); action-like items in nav (audit §3 eliminate: "Replay welcome tour" navlist item) should become an explicit action.
- **Mapping:** `flux:sidebar.item` / `flux:navlist.item` (settings) — **EXTEND** (normalize active/hover tokens; RETIRE action-as-nav pattern in settings layout).

### Top bar / header
- **Purpose:** Page-context chrome above content: breadcrumbs, global indicators (alerts bell), appearance control, user menu.
- **Visual definition (tokens cited):** `--color-surface-secondary` background, `--color-border` bottom 1px; height ~48px (`py-2 px-4 gap-3` per audit §5); icon buttons ghost/default; text `type-body`/`--color-text-secondary`.
- **Variants:** with breadcrumbs; with page-title slot (mobile); minimal.
- **Sizes:** compact fixed-height bar.
- **States:** default; sticky/elevated (optional 1px border only, no large shadow).
- **Responsive:** breadcrumbs collapse/truncate on small screens; mobile shows sidebar toggle; right cluster remains reachable.
- **Accessibility:** `<header>` landmark; controls labeled (`aria-label`); bell conveys count via text/`aria-label`, status never relies on color alone.
- **Example:** Breadcrumb "Servers / stratum-prod" + bell + theme + avatar menu.
- **Use when:** Authenticated app shell.
- **Avoid when:** Auth screens and print/export report.
- **Mapping:** `resources/views/components/top-bar.blade.php` — **EXTEND** (keep ghost icon triggers per brand rule).

### Breadcrumbs
- **Purpose:** Show location within a hierarchy and allow upward navigation.
- **Visual definition (tokens cited):** `type-secondary` (`12px/16px`), `--color-text-muted` for ancestors, `--color-text-primary` for current; separator `/` or chevron in `--color-text-muted`; links use `--color-interactive` + underline-on-hover (interactive blue only).
- **Variants:** two-level; multi-level with truncation.
- **Sizes:** single-line compact.
- **States:** link default/hover/focus-visible/current (non-link).
- **Responsive:** collapse middle segments to ellipsis on small screens; keep current page visible.
- **Accessibility:** `<nav aria-label="Breadcrumb">` with `<ol>`; current page `aria-current="page"`; separators `aria-hidden`.
- **Example:** `Servers / stratum-prod / Verification`.
- **Use when:** Detail/sub-pages nested under an index.
- **Avoid when:** Top-level index pages where the page title is sufficient.
- **Mapping:** breadcrumb markup in `resources/views/components/top-bar.blade.php` / page headers — **EXTEND** (standardize tokenized link/current styles).

### User menu
- **Purpose:** Account identity, settings access, logout.
- **Visual definition (tokens cited):** trigger uses Flux profile/ghost treatment (no hand-rolled blue, brand rule); menu surface `--color-surface-elevated`, `--color-border` 1px, `radius-lg`, `shadow-sm`; items `type-body`, `--color-text-primary`; destructive logout can use `--color-danger` text with icon.
- **Variants:** desktop profile trigger; mobile menu entry.
- **Sizes:** trigger compact; menu min-width 200px.
- **States:** trigger default/hover/focus/open; menu item default/hover/focus/disabled/destructive.
- **Responsive:** profile label collapses on small screens; menu anchors within viewport.
- **Accessibility:** button trigger with `aria-haspopup="menu"`/`aria-expanded`; menu items keyboard navigable; logout is a POST form (CSRF) not a GET link.
- **Example:** Avatar/name chevron -> Profile / Settings / Log out.
- **Use when:** Authenticated shell account affordance.
- **Avoid when:** Unauthenticated pages.
- **Mapping:** `resources/views/components/desktop-user-menu.blade.php` + `flux:profile`/`flux:menu` — **EXTEND** (keep default chevron/label treatment per test).

### Mobile navigation
- **Purpose:** Access the same primary IA on small screens without losing context.
- **Visual definition (tokens cited):** uses sidebar content inside a sheet/drawer on `--color-surface-secondary` with `--color-border`; overlay uses neutral scrim (not brand-colored); close control is ghost icon button; spacing matches sidebar tokens.
- **Variants:** drawer from left (sidebar); top-bar overflow.
- **Sizes:** full-height drawer, max-width 320px.
- **States:** closed, open, focus-trapped, route-changed (auto-close).
- **Responsive:** active below `lg`; sidebar toggle visible only on small screens (audit §5).
- **Accessibility:** `dialog`/sheet semantics with focus trap, Escape to close, `aria-controls`/`aria-expanded` on toggle; current route announced via `aria-current`.
- **Example:** Hamburger opens sidebar drawer showing Platform/Manage groups.
- **Use when:** < `lg` viewport.
- **Avoid when:** >= `lg` where expanded sidebar is visible.
- **Mapping:** `flux:sidebar` collapsible mobile behavior in `resources/views/layouts/app/sidebar.blade.php` — **EXTEND** (verify focus trap and tokenized surface).

## 2. Actions

### Primary button
- **Purpose:** The main positive action on a screen/section (create, save, run).
- **Visual definition (tokens cited):** fill `--color-interactive`, text white (light) / `--color-brand-navy` on `#60A5FA` (dark) per token contrast rule; `type-button`; radius `md`; padding `space-2`/`space-4`; `shadow-none` (flat); hover `--color-interactive-hover`; focus ring `--color-focus`.
- **Variants:** primary (filled).
- **Sizes:** sm, default, lg (Flux sizes); icon+label or label-only.
- **States:** default, hover, focus-visible, active, disabled, loading (`wire:loading` spinner + disabled + label preserved).
- **Responsive:** full-width on narrow forms where appropriate (`sm:w-auto`); never shrink below touch target.
- **Accessibility:** native `<button>`; loading state sets `aria-busy`/disabled and keeps text; icon-only form requires `aria-label`.
- **Example:** "Add server", "Save", "Run backup".
- **Use when:** One primary action per view/section.
- **Avoid when:** Secondary navigation or multiple competing actions; never use teal for a primary button.
- **Mapping:** `flux:button variant="primary"` — **EXTEND** (ensure Access Blue token mapping in light/dark).

### Secondary and tertiary button
- **Purpose:** Secondary = important but non-primary action; tertiary/ghost = low-emphasis action.
- **Visual definition (tokens cited):** secondary: `--color-surface-secondary` fill, `--color-border-strong` border 1px, `--color-text-primary` text; hover `--color-surface-sunken`; tertiary/ghost: transparent, `--color-text-secondary` text, hover `--color-surface-sunken`. Both use `type-button`, radius `md`, `--color-focus` ring.
- **Variants:** secondary (outline/filled-neutral), tertiary (ghost/subtle).
- **Sizes:** sm, default.
- **States:** default, hover, focus-visible, active, disabled, loading.
- **Responsive:** wrap in button groups; stack vertically on xs when needed.
- **Accessibility:** visible label; icon-only ghost must have `aria-label`; keep contrast >=4.5:1 for text.
- **Example:** "Cancel" (secondary) beside "Save"; "Edit" ghost in a card header.
- **Use when:** Supporting actions around a primary action.
- **Avoid when:** The action is the single main CTA (use primary).
- **Mapping:** `flux:button variant="outline|ghost|subtle"` — **EXTEND** (align neutral borders/text to tokens).

### Destructive button
- **Purpose:** Irreversible or dangerous action (delete, purge).
- **Visual definition (tokens cited):** `--color-danger` fill or outline depending on context; text white on filled danger; `type-button`; radius `md`; hover darkens within danger ramp (no blue/teal); focus ring `--color-focus` (or danger-tinted but >=3:1).
- **Variants:** filled danger (confirm dialogs), outline danger (row/context action).
- **Sizes:** sm, default.
- **States:** default, hover, focus-visible, active, disabled, loading.
- **Responsive:** never full-width by accident on desktop; confirm dialogs stack actions on mobile.
- **Accessibility:** label states the object ("Delete server", not "Delete"); requires confirmation dialog for irreversible actions; status never relies on color alone (label+icon).
- **Example:** "Delete" in a confirmation modal; row-action "Purge".
- **Use when:** Destructive/irreversible operations.
- **Avoid when:** Reversible or safe actions; do not use danger styling for neutral "cancel".
- **Mapping:** `flux:button variant="danger"` + `x-row-action :danger="true"` — **EXTEND** (row-action danger already exists; keep danger tokens dark-paired).

### Icon button
- **Purpose:** Compact action represented by an icon (refresh, close, copy, overflow).
- **Visual definition (tokens cited):** ghost/transparent surface, `--color-text-secondary` icon, hover `--color-surface-sunken` + `--color-text-primary`; radius `md`/`full` for avatars only; hit area >= 32px (prefer 40px); focus ring `--color-focus`.
- **Variants:** ghost (default), subtle, outline.
- **Sizes:** xs/sm square.
- **States:** default, hover, focus-visible, active, disabled, loading.
- **Responsive:** keep touch target >= 40px on mobile.
- **Accessibility:** mandatory `aria-label`/tooltip with text; no color-only meaning; top-bar triggers keep Flux ghost/default treatment (no hand-rolled blue/hover classes per brand rule).
- **Example:** Bell indicator, theme toggle, copy-to-clipboard.
- **Use when:** Space-constrained repeated actions with universally clear icons.
- **Avoid when:** The action is ambiguous without text (use labeled button).
- **Mapping:** `flux:button variant="ghost" icon="..."` — **EXTEND** (preserve top-bar ghost rule).

### Row action
- **Purpose:** Compact per-row action in dense tables (View, Edit, Delete, Test, Download).
- **Visual definition (tokens cited):** outline control using `--color-interactive` border/text (class `.row-action`, audit §3) and `--color-danger` for danger; `type-button` at sm; radius `md`; padding compact (`space-1`/`space-2`); background `--color-surface-secondary`; dark mode uses tokenized dark pair.
- **Variants:** default (Access Blue outline), danger (red outline).
- **Sizes:** sm only.
- **States:** default, hover, focus-visible, active, disabled, loading.
- **Responsive:** table action column is sticky (`sticky` + `--color-surface-secondary` background) to remain visible during horizontal scroll (audit §3 retain).
- **Accessibility:** text label required (not icon-only); in sticky column keep visible focus ring; status never relies on color alone.
- **Example:** "View" / "Edit" / "Delete" in Servers table.
- **Use when:** Row-scoped actions in `flux:table`.
- **Avoid when:** Primary page CTA; do not mix a plain `flux:button` and `x-row-action` in the same action column (audit §3 eliminate).
- **Mapping:** `resources/views/components/row-action.blade.php` (`.row-action`, `.row-action-danger` in `app.css`) — **EXTEND** (normalize on tokens; replace mixed plain-button usages).

### Button group and dropdown actions
- **Purpose:** Group related actions or collapse secondary actions into an overflow menu.
- **Visual definition (tokens cited):** grouped buttons share border/radius (`radius-md`, `--color-border-strong`); dropdown menu surface `--color-surface-elevated`, `shadow-sm`, `radius-lg`; items `type-body`; destructive item uses `--color-danger` text+icon.
- **Variants:** inline button group; dropdown/overflow menu; split button (rare).
- **Sizes:** sm/default.
- **States:** item default/hover/focus/disabled/destructive; trigger open/closed.
- **Responsive:** collapse to overflow dropdown on small screens; menu flips within viewport.
- **Accessibility:** `aria-haspopup="menu"`, keyboard navigation, Escape closes; destructive items labeled and iconed; status never relies on color alone.
- **Example:** "Confirm / Disagree" actions; overflow menu for per-row secondary actions.
- **Use when:** More than two related actions or space-constrained rows.
- **Avoid when:** A single obvious primary action (use a button).
- **Mapping:** `flux:button.group` / `flux:dropdown` / `flux:menu` — **EXTEND** (tokenize menu surfaces; keep destructive icon+label).

## 3. Forms

### Text input
- **Purpose:** Capture short single-line text (names, hosts, labels).
- **Visual definition (tokens cited):** `--color-surface-secondary` background, `--color-border` 1px, radius `md`; text `type-body`/`--color-text-primary`, placeholder `type-body`/`--color-text-muted`; label `type-label`/`--color-text-primary`; focus `--color-focus` ring (`ring-2` per audit §3); padding `space-2`/`space-3`; field gap `space-2`.
- **Variants:** default, with leading/trailing icon, with prefix/suffix.
- **Sizes:** sm, default.
- **States:** empty, filled, placeholder, hover, focus-visible, disabled, read-only, invalid, valid (optional).
- **Responsive:** full-width in form column (`max-w-2xl` form width token); min-width 0 in grids.
- **Accessibility:** visible `<label>` bound via `for`/`id`; description via `aria-describedby`; invalid sets `aria-invalid` and shows message (text+icon, not color alone).
- **Example:** Server name, hostname.
- **Use when:** Freeform short text.
- **Avoid when:** Constrained choices (use select/radio) or secrets (use password input).
- **Mapping:** `flux:input` / `flux:field` / `flux:label` — **EXTEND** (centralized via `[data-flux-control]` in `app.css`).

### Password input
- **Purpose:** Capture secrets (passwords, tokens) with optional reveal.
- **Visual definition (tokens cited):** Same as text input; reveal toggle is an icon button (ghost) using `--color-text-muted` -> `--color-text-primary` on hover; mono not required for masked value.
- **Variants:** with reveal toggle; with strength/requirements hint.
- **Sizes:** default.
- **States:** masked, revealed, invalid, disabled, autofill.
- **Responsive:** full-width; reveal toggle stays inside field.
- **Accessibility:** label "Password"/specific purpose; reveal toggle `aria-label` ("Show password"/"Hide password") and `aria-pressed`; requirements linked via description.
- **Example:** Login password, confirm-password modal.
- **Use when:** Secret entry.
- **Avoid when:** Non-secret values.
- **Mapping:** `flux:input type="password"` (viewable) — **EXTEND**.

### Textarea
- **Purpose:** Multi-line text (notes, descriptions, pasted keys where appropriate).
- **Visual definition (tokens cited):** Same surface/border/focus as text input; `type-body`/`--color-text-primary`; min-height 96px; padding `space-3`; resize vertical.
- **Variants:** plain; mono (for key/material blocks) using `type-code`.
- **Sizes:** sm (3 rows), default (5 rows), lg (8+ rows).
- **States:** empty, filled, focus-visible, invalid, disabled, read-only.
- **Responsive:** full-width; max-height with scroll for long content (`max-h-* overflow-y-auto`).
- **Accessibility:** label bound; character/format hints in description; invalid announced via text.
- **Example:** Public key paste, notes.
- **Use when:** Multi-line freeform or pasted structured text.
- **Avoid when:** Single-line values or code/log display (use code block/terminal).
- **Mapping:** `flux:textarea` — **EXTEND**.

### Select
- **Purpose:** Choose one (or occasionally many) values from a known set.
- **Visual definition (tokens cited):** Same field chrome as text input; chevron icon `--color-text-muted`; option menu `--color-surface-elevated`, `--color-border`, `shadow-sm`, `radius-lg`; selected option shows check icon + `--color-interactive` indicator (interactive only) plus text.
- **Variants:** native/select; searchable/combobox (Flux select variant); clearable.
- **Sizes:** default, sm.
- **States:** closed, open, focused, selected, placeholder, invalid, disabled.
- **Responsive:** menu fits viewport; on mobile uses native/comfortable touch targets.
- **Accessibility:** labelled; keyboard operable (arrows/enter/escape); selected state exposed via `aria-selected`, not color alone.
- **Example:** SSH key selection, destination selection, restore target server.
- **Use when:** Constrained option set.
- **Avoid when:** Two options better served by radio/switch; freeform text.
- **Mapping:** `flux:select` / `flux:select.option` — **EXTEND**.

### Checkbox
- **Purpose:** Independent boolean choice or multi-select.
- **Visual definition (tokens cited):** control 16px, radius `sm`, `--color-border-strong` border; checked fill `--color-interactive` with white check (interactive blue only); label `type-body`; gap `space-2`; focus ring `--color-focus`.
- **Variants:** single; group; indeterminate.
- **Sizes:** default.
- **States:** unchecked, checked, indeterminate, hover, focus-visible, disabled, invalid.
- **Responsive:** label wraps; hit target includes label.
- **Accessibility:** native checkbox semantics; group labelled by `fieldset`/`legend` or group label; status never relies on color alone (checkmark visible).
- **Example:** "Create preferred destination".
- **Use when:** Independent on/off or multi-select.
- **Avoid when:** Mutually exclusive options (use radio) or immediate-apply setting (consider switch).
- **Mapping:** `flux:checkbox` / `flux:checkbox.group` — **EXTEND**.

### Radio group
- **Purpose:** Mutually exclusive choice within a small set.
- **Visual definition (tokens cited):** 16px circle, `--color-border-strong`; selected inner dot `--color-interactive`; label `type-body`; group legend `type-label`; gap `space-2`/`space-3`.
- **Variants:** stacked; inline; card/radio-button (segmented).
- **Sizes:** default.
- **States:** unselected, selected, hover, focus-visible, disabled, invalid.
- **Responsive:** stack on small screens; inline only when short.
- **Accessibility:** `fieldset` + `legend`; arrow-key navigation; selected indicated by filled dot + `aria-checked`, not color alone.
- **Example:** Appearance light/dark/system (`settings/appearance`).
- **Use when:** 2–5 mutually exclusive options.
- **Avoid when:** Many options (select) or independent toggles (checkbox).
- **Mapping:** `flux:radio.group` / `flux:radio` — **EXTEND**.

### Switch
- **Purpose:** Immediate on/off setting.
- **Visual definition (tokens cited):** track 36x20, `radius-full`, off `--color-surface-sunken`/`--color-border-strong`, on `--color-interactive`; thumb white with `shadow-sm`; focus ring `--color-focus`; `duration-base` transition (motion-reduce: none).
- **Variants:** default; with inline label/description.
- **Sizes:** default, sm.
- **States:** off, on, hover, focus-visible, disabled, loading.
- **Responsive:** label wraps; control aligned to first line.
- **Accessibility:** `role="switch"` / native-equivalent with `aria-checked`; label names the setting; on/off conveyed by position + label/state text, not color alone.
- **Example:** Feature/notification toggles (when present).
- **Use when:** Immediate-apply binary setting.
- **Avoid when:** Value requires form submit (use checkbox) or destructive confirmation.
- **Mapping:** `flux:switch` — **EXTEND** (confirm blue token, not teal).

### Validation message and field description
- **Purpose:** Guide input and report errors/help.
- **Visual definition (tokens cited):** description `type-secondary`/`--color-text-secondary`; error `type-secondary`/`--color-danger` with warning icon; success (rare) `--color-success` with check icon; gap `space-1` below field.
- **Variants:** description/help, error, warning.
- **Sizes:** compact text block.
- **States:** hidden, shown (error), shown (help).
- **Responsive:** wraps under field; never truncated.
- **Accessibility:** connected via `aria-describedby`; error is text+icon and announced (`aria-live` polite for dynamic validation); status never relies on color alone.
- **Example:** "Hostname is required."; password rules list.
- **Use when:** Any field with constraints or helpful context.
- **Avoid when:** Replacing a label.
- **Mapping:** `flux:description` / `flux:error` / `flux:field` — **EXTEND**.

### Form section
- **Purpose:** Group related fields under a title/description.
- **Visual definition (tokens cited):** section title `type-h2`/`type-h3`, description `type-secondary`/`--color-text-secondary`; separator `--color-border`; field group gap `space-6`, field gap `space-4` (spacing tokens §3); section spacing `space-6`/`space-8`.
- **Variants:** plain section; card-contained section.
- **Sizes:** full content width, form content max `max-w-2xl` (or `max-w-4xl` settings).
- **States:** default, disabled (section-level).
- **Responsive:** single column on small screens; optional two-column field grid at `md` for short fields.
- **Accessibility:** group with heading; related controls grouped; required/optional indicated in text.
- **Example:** "Server connection" / "Preferred destination" on create/edit server.
- **Use when:** Forms with >3 fields or distinct concepts.
- **Avoid when:** A single-field form.
- **Mapping:** `flux:card` + `flux:heading/subheading` + field layout — **EXTEND** (standardize gaps).

### Multi-step form (restore wizard)
- **Purpose:** Guide a high-stakes, ordered flow (restore: select backup/snapshot -> choose target -> confirm path).
- **Visual definition (tokens cited):** step indicator uses `type-label`/`--color-text-muted` for pending, `--color-interactive` for current (blue + numeric label), `--color-success`/check icon for completed; content in `--color-surface-elevated` card; primary/secondary buttons per step; path/value uses `type-technical-value`.
- **Variants:** linear wizard; linear with optional file browser.
- **Sizes:** modal or page section (`max-w-2xl` content).
- **States:** step pending/current/complete/invalid; submitting/loading.
- **Responsive:** vertical stepper on small screens; actions stack.
- **Accessibility:** stepper is a list with `aria-current="step"`; progress conveyed by text ("Step 2 of 3") not color alone; focus moves to step heading on advance; restore target is never in-place (domain rule) and must be stated.
- **Example:** `resources/views/pages/restores/⚡create.blade.php` (backup -> snapshot -> target path) with `livewire:restore.file-browser`.
- **Use when:** Ordered decisions where later choices depend on earlier ones.
- **Avoid when:** Independent fields that fit a single form.
- **Mapping:** `pages::restores.create` + `livewire:restore.file-browser` — **EXTEND** (tokenize stepper; make "never in-place" explicit in UI copy).

## 4. Information presentation

### Card / panel
- **Purpose:** Group related content into a scannable surface.
- **Visual definition (tokens cited):** `--color-surface-elevated` background, `--color-border` 1px, `radius-xl`, `shadow-sm` (the retained card idiom); padding `p-6` (standard) / `p-4` (compact); heading `type-h3`/`type-h4`, body `type-body`.
- **Variants:** standard, compact, inset (`--color-surface-sunken`, no shadow).
- **Sizes:** full-width or grid cell; content max governed by layout.
- **States:** default, loading (skeleton), empty.
- **Responsive:** cards stack in one column on small screens; grid at `sm`/`lg` per layout tokens.
- **Accessibility:** heading establishes section; interactive cards use a real link/button, not a clickable div.
- **Example:** Server detail sections, settings cards.
- **Use when:** Separating distinct content blocks.
- **Avoid when:** A plain table row or list item is enough; no oversized rounded/shadowed cards.
- **Mapping:** `flux:card` + shared card patterns (`x-stat-card`, `x-recovery-score-card`) — **EXTEND**.

### Stat / metric card
- **Purpose:** Display a key metric with label and optional trend/context.
- **Visual definition (tokens cited):** card surface tokens as above; label `type-label`/`--color-text-secondary`; value `type-numeric-data` (mono, tabular-nums, `--color-text-primary`); delta/trend `type-secondary` with semantic color + arrow icon + text (never color alone); threshold colors use `--color-success`/`--color-warning`/`--color-danger` or recovery band tokens.
- **Variants:** plain metric; metric with trend; metric with threshold band.
- **Sizes:** grid cell (sm 2-col / lg 4-col).
- **States:** default, loading (skeleton), empty/unknown (`—` value, muted).
- **Responsive:** `sm:grid-cols-2 lg:grid-cols-4`, `gap-4`.
- **Accessibility:** label names the metric; trend conveyed by icon+text ("+5% vs last week"), not color alone; numeric value uses tabular figures.
- **Example:** Dashboard "Servers", "Last backup", "Storage savings"; Metrics unknown-rate.
- **Use when:** Top-level KPIs.
- **Avoid when:** Dense tabular comparison (use table).
- **Mapping:** `resources/views/components/stat-card.blade.php` — **EXTEND** (map threshold colors to tokens).

### Recovery Score card
- **Purpose:** Show the Recovery Score and its six named components (RTO/unknown bytes/components) as the verification summary.
- **Visual definition (tokens cited):** card surface; score uses `type-numeric-data-display` with Recovery Score band color (`--color-recovery-low/medium/good/excellent`) plus band label and icon; components list uses `type-body`/`type-secondary`; RTO/bytes use `type-technical-value`/`type-numeric-data` (mono/tabular); divider `--color-border`.
- **Variants:** compact summary; full detail (with components).
- **Sizes:** standard card; score prominent.
- **States:** scored, unscored/unknown, loading.
- **Responsive:** stacks vertically on small screens; components list wraps.
- **Accessibility:** score announced as "Recovery Score: 82, Good" (label+number+band) not color alone; each component labeled; icons accompany band.
- **Example:** `x-recovery-score-card` on server plan/verification/report.
- **Use when:** Verification/plan/report contexts showing recovery confidence.
- **Avoid when:** A generic success metric; never present score as a single colored number without band label.
- **Mapping:** `resources/views/components/recovery-score-card.blade.php` — **EXTEND** (bind bands to `--color-recovery-*` tokens).

### Table
- **Purpose:** Compare structured records with row-level actions.
- **Visual definition (tokens cited):** wrapped in `x-table-scroll`; header `type-label`/`--color-text-secondary` on `--color-surface-sunken`; rows `type-body`/`--color-text-primary` with `--color-border` separators; numeric columns right-aligned tabular; cell padding `px-3 py-2` (dense) with wrapper `px-4` (tokenized in §3).
- **Variants:** default; compact/dense; with sticky action column.
- **Sizes:** full-width; horizontally scrollable.
- **States:** default row, hover, selected (rare), loading skeleton rows, empty.
- **Responsive:** always inside `x-table-scroll` (`overflow-x-auto`, `tabindex="0"`, `role="region"`, optional `wire:poll.3s`); sticky action column keeps `--color-surface-secondary` background.
- **Accessibility:** `flux:table` semantics (`<table>`, `<th scope="col">`); scroll region labeled; action column header names actions; do not hide meaning in hover-only controls.
- **Example:** Servers list, destinations, activity, alerts.
- **Use when:** >=3 comparable records or multi-attribute rows.
- **Avoid when:** A simple key/value detail (use detail section) or a single metric.
- **Mapping:** `flux:table.*` + `resources/views/components/table-scroll.blade.php` — **EXTEND**.

### List
- **Purpose:** Show a simple sequence of items or key/value rows.
- **Visual definition (tokens cited):** item `type-body`; secondary `type-secondary`; separators `--color-border`; icon/leading slot aligned; gap `space-2`/`space-3`.
- **Variants:** plain list; key/value list; interactive list rows.
- **Sizes:** full-width.
- **States:** default, hover (interactive), selected, empty.
- **Responsive:** stacks naturally; long values wrap/break per technical-text rules.
- **Accessibility:** semantic `<ul>/<ol>` or `<dl>` for key/value; interactive rows are links/buttons.
- **Example:** Recent activity summary, include/exclude reason rows.
- **Use when:** Lightweight sequences not needing columns.
- **Avoid when:** Multi-column comparison (table).
- **Mapping:** `flux:list` / native list markup — **EXTEND**.

### Chart and sparkline
- **Purpose:** Show a trend (unknown rate, backup success) at a glance.
- **Visual definition (tokens cited):** line/bar uses `--color-interactive` or semantic metric color with sufficient contrast; area/fill muted; axis/labels `type-secondary`/`--color-text-muted`; gridlines `--color-border`; threshold line uses semantic color + dashed pattern.
- **Variants:** sparkline (inline, no axes), small chart with axes.
- **Sizes:** sparkline 64–120px wide; chart card-height 160–240px.
- **States:** loaded, loading, empty ("No data"), insufficient data.
- **Responsive:** SVG scales to container width; labels collapse on xs.
- **Accessibility:** not color-only: provide data table/summary text or `aria-label` with value/trend; threshold meaning shown in text legend; status never relies on color alone.
- **Example:** `x-sparkline` unknown-rate trend on metrics.
- **Use when:** Trend matters more than exact values.
- **Avoid when:** Precise comparison is required (table) or data is a single point.
- **Mapping:** `resources/views/components/sparkline.blade.php` — **EXTEND** (tokenize colors, add text summary).

### Timeline / activity row
- **Purpose:** Show chronological operational events (backup/restore/verification/migration).
- **Visual definition (tokens cited):** time `type-secondary`/`--color-text-muted` (tabular where aligned); event `type-body`; status badge (semantic token + icon + label); connector `--color-border`; icon per event type.
- **Variants:** compact feed row; detailed timeline entry.
- **Sizes:** full-width list/table row.
- **States:** completed, in-progress, failed, queued; loading.
- **Responsive:** time stacks above/beside content on small screens; metadata wraps.
- **Accessibility:** chronological `<ol>` or table with time column; status never relies on color alone (badge label+icon).
- **Example:** Activity page rows and in-flight section.
- **Use when:** Operational history/feed.
- **Avoid when:** Unordered items.
- **Mapping:** `pages::activity.index` table rows + `x-ops.in-flight` — **EXTEND**.

### Detail section (key/value)
- **Purpose:** Show properties of a single entity (server, destination, report).
- **Visual definition (tokens cited):** label `type-label`/`--color-text-secondary`, value `type-body` or `type-technical-value` for IDs/paths/enums; grid `gap-4`; separators `--color-border` optional.
- **Variants:** two-column grid; stacked list.
- **Sizes:** within card/page column.
- **States:** default, missing/unknown (`—` in muted text).
- **Responsive:** collapses to single column below `md`.
- **Accessibility:** `<dl><dt><dd>` semantics; copyable values keep a labeled control.
- **Example:** Server detail facts, destination details.
- **Use when:** Entity properties, not comparisons.
- **Avoid when:** Multiple entities (table).
- **Mapping:** server/show detail blocks — **EXTEND** (extract repeated pattern).

## 5. Feedback

### Status badge
- **Purpose:** Communicate a discrete state (policy, run state, type) at a glance.
- **Visual definition (tokens cited):** pill/rounded `radius-sm`/`radius-full` per context, `type-label`; semantic background tint + text/icon using semantic tokens (`--color-success/warning/danger/information` or domain tokens); border optional `1px`.
- **Variants:** neutral, success, warning, danger, info, domain-specific (tier/data_nature/check).
- **Sizes:** sm (table), default.
- **States:** default, muted/disabled (historical).
- **Responsive:** truncates never; wraps in table cell if needed.
- **Accessibility:** text label always present; icon paired; status never relies on color alone.
- **Example:** "Running", "Failed", "LIKELY" (but prefer Tier/DataNature badges for domain axes).
- **Use when:** A short categorical state.
- **Avoid when:** Long explanation (use alert) or a domain axis that needs the specific tier/data_nature mapping.
- **Mapping:** `flux:badge` — **EXTEND** (standardize semantic token mapping).

### Stale / warning badge
- **Purpose:** Flag that a value is stale or needs attention (specialized status).
- **Visual definition (tokens cited):** `--color-warning` text/icon on warning tint background; `type-label`; warning icon.
- **Variants:** "Stale" badge; heading-suffix variant.
- **Sizes:** sm.
- **States:** stale / not stale (hidden).
- **Responsive:** inline with heading/value.
- **Accessibility:** text "Stale" + icon; tooltip explains "last seen/updated"; status never relies on color alone.
- **Example:** `x-stale-badge` on server/storage freshness.
- **Use when:** Data freshness/risk needs explicit flag.
- **Avoid when:** Generic errors (use alert/danger badge).
- **Mapping:** `resources/views/components/stale-badge.blade.php` — **EXTEND**.

### Alert / callout
- **Purpose:** Prominent inline message (info, success, warning, danger, blocking reason).
- **Visual definition (tokens cited):** surface tinted by semantic token (very low opacity) with `--color-border`/semantic border 1px, `radius-lg`; icon + heading `type-h4`/`type-label` + body `type-body`; text `--color-text-primary`.
- **Variants:** info, success, warning, danger, blocking (plan blocked by UNKNOWN/UNRESOLVED).
- **Sizes:** full-width within content.
- **States:** visible, dismissible (optional).
- **Responsive:** stacks content/actions vertically on small screens.
- **Accessibility:** `role="status"`/`alert` as appropriate; icon+label+text; blocking alert names the blocking items; status never relies on color alone.
- **Example:** "Plan is blocked by 2 unresolved paths" (danger/warning, explicit).
- **Use when:** Contextual feedback that affects the current task.
- **Avoid when:** Transient global confirmation (use toast).
- **Mapping:** `flux:callout` — **EXTEND**.

### Toast
- **Purpose:** Transient global confirmation or non-blocking error.
- **Visual definition (tokens cited):** `--color-surface-elevated`, `--color-border`, `shadow-sm`, `radius-lg`; icon + `type-body`; semantic accent stripe/icon color; auto-dismiss timer; positioned top-right.
- **Variants:** success, error, info.
- **Sizes:** max-width 360px.
- **States:** entering, visible, exiting; paused on hover/focus.
- **Responsive:** full-width with margin on very small screens.
- **Accessibility:** `aria-live="polite"` (success/info) / `assertive` (error); dismiss button labeled; status never relies on color alone.
- **Example:** "Server saved."
- **Use when:** Non-blocking result of an action.
- **Avoid when:** The user must act or read details (use alert/modal).
- **Mapping:** `flux:toast` / `flux:toast.group` (persisted in sidebar layout) — **EXTEND**.

### Confirmation dialog
- **Purpose:** Confirm an irreversible or high-impact action before executing.
- **Visual definition (tokens cited):** modal surface `--color-surface-elevated`, `radius-xl`, `shadow-sm`, `--color-border`; title `type-h3`; body `type-body`; actions: secondary cancel + danger/primary confirm; icon `--color-danger`/`--color-warning` where relevant.
- **Variants:** destructive confirm; informational confirm.
- **Sizes:** `max-w-lg` default.
- **States:** open, submitting, closed.
- **Responsive:** actions stack on mobile; modal within viewport.
- **Accessibility:** `role="dialog"` `aria-modal="true"`, focus trapped, Escape cancels (when safe), initial focus on safe action for destructive cases; action labels specific.
- **Example:** Delete server/destination, purge backup.
- **Use when:** Irreversible/destructive or costly action.
- **Avoid when:** Routine saves.
- **Mapping:** `flux:modal` + confirm pattern — **EXTEND**.

### Tooltip
- **Purpose:** Brief non-essential clarification for an icon/control.
- **Visual definition (tokens cited):** `--color-brand-navy`/dark surface, light text `type-secondary`, `radius-sm`, `space-1`/`space-2` padding; no interactive content.
- **Variants:** plain text.
- **Sizes:** max-width 240px.
- **States:** hidden, shown on hover/focus.
- **Responsive:** disabled/alternate on touch where hover is absent; do not hide essential info.
- **Accessibility:** `role="tooltip"` linked by `aria-describedby`; trigger focusable; never the only carrier of meaning.
- **Example:** Explains "Stale" or icon-only action.
- **Use when:** Supplemental hint.
- **Avoid when:** Essential status/meaning (put in label/text).
- **Mapping:** `flux:tooltip` — **EXTEND**.

### Loading indicator (in-flight / progress line)
- **Purpose:** Show an operation is running (backup, restore, verification, migration) with progress where known.
- **Visual definition (tokens cited):** spinner `animate-spin` icon in `--color-interactive` or neutral with text label; progress line track `--color-surface-sunken` fill `--color-interactive` (or semantic) with `duration-slow`/`ease-out` width transition; label `type-secondary` with percent/count in `type-technical-value` tabular.
- **Variants:** indeterminate spinner; determinate progress line; in-flight banner row.
- **Sizes:** inline (16/20px icon) or block progress line.
- **States:** running, paused/queued, completed (hands off to status badge), failed.
- **Responsive:** full-width progress bar; wraps labels.
- **Accessibility:** `aria-busy`/progressbar `aria-valuenow/min/max`; text states "Running backup… 42%"; status never relies on color alone or animation alone (reduced-motion removes spin but keeps label).
- **Example:** `x-ops.in-flight`, `x-ops.progress-line`, activity in-flight section.
- **Use when:** Long-running operations (poll `wire:poll.3s`).
- **Avoid when:** Instant actions (<1s) where a button loading state suffices.
- **Mapping:** `resources/views/components/ops/in-flight.blade.php`, `resources/views/components/ops/progress-line.blade.php` — **EXTEND**.

### Skeleton
- **Purpose:** Reserve layout while content loads.
- **Visual definition (tokens cited):** `--color-surface-sunken` / `--color-border` blocks, `radius-sm`, subtle pulse (`animate-pulse`, disabled under reduced-motion); shapes match final content (text line, card, table row).
- **Variants:** text line, avatar/icon, card, table-row.
- **Sizes:** match target component.
- **States:** loading only.
- **Responsive:** same layout as loaded content to avoid shift.
- **Accessibility:** `aria-hidden="true"` on skeleton shapes; container announces loading via text/`aria-busy`; no color-only meaning.
- **Example:** card/table loading placeholders.
- **Use when:** Known layout loading >300ms.
- **Avoid when:** Unknown layout or very fast loads (use spinner/previous content).
- **Mapping:** `flux:skeleton` — **EXTEND** / **NEW** usage pattern (adopt consistently where missing).

### Empty, error, and success states
- **Purpose:** Explain absence of data, failure, or successful completion with a next step.
- **Visual definition (tokens cited):** icon in `--color-text-muted` (empty) or semantic color (error/success) but message carried by text; heading `type-h3`/`type-h4`, body `type-secondary`/`--color-text-secondary`; optional primary/secondary action; container `space-6` padding, centered or left-aligned in table/card.
- **Variants:** empty (no data yet), no-results (filtered), error, success.
- **Sizes:** card/section/table-empty.
- **States:** static.
- **Responsive:** stacks, centered on small screens.
- **Accessibility:** icon decorative (`aria-hidden`) with text conveying meaning; status never relies on color alone; action is a real button/link.
- **Example:** "No classifications yet" (dashboard/servers) — currently ad-hoc muted text (audit §3 eliminate) -> replace with shared empty state; "No servers" with CTA.
- **Use when:** A view has no content, failed to load, or completed.
- **Avoid when:** Data exists; do not show empty state alongside stale data without explanation.
- **Mapping:** **NEW** `x-empty-state` (shared) — **EXTEND** replaces ad-hoc empty messages (dashboard "No classifications yet", per audit §3).

## 6. Technical content

### Code block
- **Purpose:** Display multi-line scripts/commands/config (generated disk-layout scripts, recovery snippets) read-only.
- **Visual definition (tokens cited):** `--color-surface-sunken` background, `--color-border` 1px, `radius-lg`; `type-code` (`--font-mono`, 12px) `--color-text-primary`; padding `space-4`; `max-h-* overflow-y-auto`; `whitespace-pre-wrap break-words` (or `break-all` for unbroken tokens).
- **Variants:** plain code; command/script with copy.
- **Sizes:** full-width; capped height.
- **States:** default, copied feedback.
- **Responsive:** horizontal safe via wrapping; vertical scroll inside block.
- **Accessibility:** `<pre><code>` semantics; focusable scroll region when overflowing; copy button labeled; text remains selectable.
- **Example:** Disk layout advisor script.
- **Use when:** Multi-line technical content.
- **Avoid when:** Single inline value (use copyable value/technical text).
- **Mapping:** **NEW** `x-code-block` (wraps `<pre>` + copy action) — **EXTEND** replaces bespoke script blocks (server show).

### Terminal / command preview
- **Purpose:** Show command(s) the operator may run (restore relaunch commands) with safe copy.
- **Visual definition (tokens cited):** code-block styling plus optional prompt glyph in `--color-text-muted`; command `type-code`; label `type-label` "Command"/"Relaunch command"; copy control is icon button.
- **Variants:** single command; multi-line.
- **Sizes:** full-width block.
- **States:** default, copied.
- **Responsive:** wrap/break-all for long flags; scroll capped.
- **Accessibility:** label identifies it as a command; copy button `aria-label="Copy command"` with "Copied" feedback text (not color alone).
- **Example:** Restore relaunch commands on restore/show flows.
- **Use when:** Operator-facing runnable command.
- **Avoid when:** Non-runnable log output (use log/output block).
- **Mapping:** `x-copyable-text`/command blocks in restore/report views — **EXTEND** into `x-code-block` variant.

### File path
- **Purpose:** Show a host/filesystem path or restore target precisely.
- **Visual definition (tokens cited):** `type-technical-value` in tables, `type-code` in blocks; `--color-text-primary`; mono, left-aligned; `break-all` for long segments inside constrained width.
- **Variants:** inline; block; with copy.
- **Sizes:** inline or full cell.
- **States:** default, copied, missing (`—` muted).
- **Responsive:** break-all within container; never overflow page.
- **Accessibility:** full path available as text (no truncation without copy); copy control labeled.
- **Example:** `/srv/restores/...` restore target, mount paths.
- **Use when:** Exact path matters.
- **Avoid when:** A friendly name exists and path is irrelevant.
- **Mapping:** path rendering in tables/detail + `x-copyable-text` — **EXTEND**.

### Storage size
- **Purpose:** Display byte sizes consistently.
- **Visual definition (tokens cited):** `type-technical-value` (mono, tabular-nums) for the number+unit; `--color-text-primary`; `—` in `--color-text-muted` for null/unknown.
- **Variants:** inline cell; emphasized.
- **Sizes:** sm/default text.
- **States:** known, unknown/null.
- **Responsive:** no wrap between number and unit where possible.
- **Accessibility:** value is literal formatted text (e.g. "1.5 GB"); no color-only meaning.
- **Example:** `12.4 GB`, `0 B`, `—`.
- **Use when:** Any size/byte value (classification, backup, report).
- **Avoid when:** Raw bytes without formatting (always use `ByteSize::toHuman()`; audit/typography rule).
- **Mapping:** `resources/views/components/storage-size.blade.php` — **EXTEND**.

### Copyable value
- **Purpose:** Let operators copy IDs, fingerprints, keys, commands, paths.
- **Visual definition (tokens cited):** value in `type-technical-value`/`type-code`; copy icon button ghost `--color-text-muted` -> `--color-text-primary`; feedback "Copied" text in `type-secondary`/`--color-success` with check icon; container `--color-surface-sunken` optional.
- **Variants:** inline; block.
- **Sizes:** sm/default.
- **States:** default, hover, copied (transient), copy-failed (error text).
- **Responsive:** value wraps/break-all; button remains reachable.
- **Accessibility:** copy button has `aria-label="Copy <thing>"`; success/failure announced as text, not color alone.
- **Example:** SSH fingerprint, restore command, path.
- **Use when:** Value is likely to be pasted elsewhere.
- **Avoid when:** Non-sensitive short labels with no copy use.
- **Mapping:** `resources/views/components/copyable-text.blade.php` — **EXTEND**.

### Technical metadata / log output
- **Purpose:** Show read-only operational metadata or log lines (run output, audit detail).
- **Visual definition (tokens cited):** label `type-label`/`--color-text-secondary`, value `type-technical-value`; log block `type-code` on `--color-surface-sunken` with `--color-border`; timestamps `type-secondary` tabular-nums.
- **Variants:** key/value metadata grid; scrolling log block.
- **Sizes:** block.
- **States:** empty, streaming/loading, complete.
- **Responsive:** scrollable block, capped height.
- **Accessibility:** log region labeled; preserve text order; no color-only log levels (level text/icon required).
- **Example:** Run detail metadata, audit log details.
- **Use when:** Diagnostic/operational detail.
- **Avoid when:** Primary user-facing summary (summarize first).
- **Mapping:** run/report detail blocks — **EXTEND**.

## 7. Storvanta-specific displays

### Tier and data_nature badges (separate axes)
- **Purpose:** Show classification axes distinctly: `data_nature` = what the data is; `tier` = how sure the engine is.
- **Visual definition (tokens cited):** two separate badge components/columns. Tier uses `--color-tier-explicit/confident/likely/unknown` + icon + label (`Explicit/Confident/Likely/Unknown`). Data nature uses `--color-nature-persistent/regeneratable/derived/not-backable/unresolved` + icon + label (`Persistent/Regeneratable/Derived/Not backable/Unresolved`). Both `type-label`; confidence shown as secondary text `type-secondary`/`--color-text-secondary` (e.g. "92%") beside tier only, never as a control.
- **Variants:** tier badge; data-nature badge; combined row (two badges, visually separated).
- **Sizes:** sm in tables, default in detail.
- **States:** each enum value; unknown/unresolved emphasized (red) but still labeled.
- **Responsive:** badges wrap; never collapse into one.
- **Accessibility:** text label always present; icon paired; status never relies on color alone. `tier=UNKNOWN` and `data_nature=UNRESOLVED` are different labels/icons/axes and must never share a single "Unknown" badge.
- **Example:** `Persistent` (green/archive) + `Confident` (blue/check) + "96%" confidence note.
- **Use when:** Classification lists, plan items, review flows.
- **Avoid when:** Merging into one "status" pill; never color by confidence percentage.
- **Mapping:** classification badges in `pages::servers.classifications` / `pages::classifications.index` — **EXTEND**/**NEW** `x-tier-badge` + `x-nature-badge` (split from ad-hoc badge usage).

### Recovery Score display
- **Purpose:** Present the Recovery Score as a trustworthy, banded evidence summary.
- **Visual definition (tokens cited):** numeric `type-numeric-data-display` with band color (`--color-recovery-*`); band label `type-label` + icon; component breakdown list `type-body`/`type-secondary`; three checks shown as separate line items with `--color-check-backup-completed/integrity-checked/restore-verified` + labels/icons.
- **Variants:** compact (score + band) and full (components + checks).
- **Sizes:** display in card.
- **States:** no data, scored bands (0-39 low, 40-69 medium, 70-89 good, 90-100 excellent).
- **Responsive:** stacks; component list single column on small screens.
- **Accessibility:** "Recovery Score 74, Good" read as text; band not color-only; each check is its own labeled line (backup completed / integrity checked / restore verified) — never merged into one "Verified" badge; status never relies on color alone.
- **Example:** Verification/plan/report recovery score card.
- **Use when:** Verification and report views.
- **Avoid when:** As a generic health percentage without band/component meaning.
- **Mapping:** `resources/views/components/recovery-score-card.blade.php` — **EXTEND**.

### Include/exclude reason row
- **Purpose:** Explain why a path/item is included, excluded, or needs review in the backup plan (policy outcome).
- **Visual definition (tokens cited):** reason text `type-technical-value`/`type-body`; policy outcome badge (INCLUDE/EXCLUDE/REVIEW/ASK) with semantic color + icon + label; path `type-technical-value` mono; data_nature/tier shown as separate badges; blocking ASK uses `--color-danger`/warning treatment.
- **Variants:** included, excluded, needs-review, blocking-unknown.
- **Sizes:** table row or list row.
- **States:** resolved, blocking (UNKNOWN/UNRESOLVED).
- **Responsive:** path wraps/break-all; badges wrap below on small screens.
- **Accessibility:** reason and policy are text; status never relies on color alone; blocking state announced as "Blocked: needs decision" with icon.
- **Example:** Plan row: `/var/lib/postgres` - `PERSISTENT` + `EXPLICIT` - `INCLUDE` - "Tier EXPLICIT: operator-confirmed".
- **Use when:** Backup plan manifest and plan diff.
- **Avoid when:** Hiding the reason (never show a bare include/exclude without reason).
- **Mapping:** `pages::servers.plan` plan item rows — **EXTEND**.

### Stack and plan table
- **Purpose:** Show detected stacks (per-server) and the resolved backup plan (per-path policy) in structured form.
- **Visual definition (tokens cited):** `x-table-scroll` + `flux:table`; headers `type-label`; stack name `type-body` medium, paths/versions `type-technical-value`; plan rows include nature/tier badges, policy badge, reason; sticky action column `--color-surface-secondary`.
- **Variants:** stack inventory table; plan manifest table.
- **Sizes:** full-width, dense rows.
- **States:** normal, blocked (contains ASK), empty.
- **Responsive:** horizontal scroll via `x-table-scroll`; sticky actions.
- **Accessibility:** column headers explicit (Name, Path, Data nature, Tier, Policy, Reason); status never relies on color alone.
- **Example:** Server show stack table; server plan manifest.
- **Use when:** Server detail and plan views.
- **Avoid when:** Single-item summary (use detail section/card).
- **Mapping:** `pages::servers.show` stack sections + `pages::servers.plan` — **EXTEND**.

### Server health and connection status
- **Purpose:** Show server connectivity/health at a glance (connected, failed, pending, stale).
- **Visual definition (tokens cited):** status dot/icon + label badge using semantic tokens (`--color-success` connected, `--color-danger` failed, `--color-warning` pending/attention, `--color-text-muted` unknown) paired with text; "last seen" `type-secondary` with `x-stale-badge` when stale; hostname/IP `type-technical-value`.
- **Variants:** connected, disconnected/failed, pending, stale.
- **Sizes:** inline badge + metadata line.
- **States:** as above.
- **Responsive:** wraps under server name on small screens.
- **Accessibility:** label "Connected"/"Connection failed"/"Pending" always present with icon; status never relies on color alone; stale conveyed by badge+text, not only amber color.
- **Example:** Servers index row status; server show header.
- **Use when:** Server list/detail headers.
- **Avoid when:** Implying backup/restore health (use verification/recovery score for that).
- **Mapping:** server index/show status cells + `x-stale-badge` — **EXTEND**.

### Storage type badge
- **Purpose:** Show mount/storage kind (`mount_type`, tmpfs) as a factual label, distinct from data_nature.
- **Visual definition (tokens cited):** neutral badge `--color-surface-sunken`/`--color-border` with `type-label`/`--color-text-secondary`; icon optional; `—` when absent.
- **Variants:** mount type value; tmpfs; unknown.
- **Sizes:** sm.
- **States:** known, unknown.
- **Responsive:** inline.
- **Accessibility:** literal text label; not a status color; status never relies on color alone (label present).
- **Example:** `ext4`, `tmpfs`, `—`.
- **Use when:** Storage item facts.
- **Avoid when:** Representing backup policy or data_nature (use those badges).
- **Mapping:** `resources/views/components/storage-type.blade.php` — **EXTEND**.
