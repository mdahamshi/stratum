# Stage-A Interaction and Accessibility Standards

Interaction and accessibility rules for Storvanta's app UI. Grounded in `audit-findings.md` (conventions and gaps), `design-tokens.md` (color, type, spacing, shape, motion tokens), `typography.md` (type roles), and `components.md` (component catalog). This is a systematization of existing behavior and settled brand rules, not a redesign.

**Global rules (apply to every section).** Use tokens from `design-tokens.md` only (no hex values in Blade, no one-off `text-[...]` sizes). Access Blue (`--color-interactive` / `--color-interactive-hover`, `#2563EB` light / `#60A5FA` dark, always paired) is the only interactive color; teal is decorative/verified only and never used for links, buttons, focus, or interactive states. Status never relies on color alone: every status pairs its semantic color token with a visible label and an icon (and reason text where relevant). `tier` and `data_nature` are separate axes with separate colors and labels; confidence is display-only metadata beside `tier` and never drives behavior. The three check states (backup completed / integrity checked / restore verified) remain distinct line items, never one merged "Verified" pill.

## 1. Interaction state matrix

The matrix defines the visual treatment for each interaction state. Token names reference `design-tokens.md` §1 (color), §3 (spacing), §4 (shape/depth), and §6 (motion). Focus is always visible and uses `--color-focus` (`ring-2`, offset against the surface) with `duration-fast`/`ease-out`; do not replace the focus ring with a color-only change. Hover transitions animate `color`, `background-color`, and `border-color` only at `duration-base`/`ease-out` (never layout properties). Under reduced motion, state changes remain immediate and visible (see §4).

| State | Buttons (primary / secondary / ghost / row action / destructive) | Inputs (text, password, textarea, select) | Links (inline, breadcrumb, nav) | Table rows (data row, selectable/action row) |
|---|---|---|---|---|
| Default | Primary: fill `--color-interactive`, text white (light) / `--color-brand-navy` on dark fill; `type-button`, radius `md`, padding `space-2`/`space-4`, `shadow-none`. Secondary: `--color-surface-secondary` fill, `--color-border-strong` 1px, `--color-text-primary`. Ghost: transparent, `--color-text-secondary`. Row action (`.row-action`): outline `--color-interactive` border/text on `--color-surface-secondary`. Destructive: `--color-danger` fill/outline with text label + icon. | `--color-surface-secondary` background, `--color-border` 1px, radius `md`; value `type-body`/`--color-text-primary`, placeholder `type-body`/`--color-text-muted`; label `type-label`/`--color-text-primary`; field gap `space-2`, field padding `space-2`/`space-3`. | Inline/breadcrumb link: `type-body`/`type-secondary`, `--color-interactive` text, no teal. Nav item: `type-body`, `--color-text-secondary`, icon `--color-text-muted`, radius `md`, padding `space-2`/`space-3`. | Row on `--color-surface-elevated`/transparent table body; cell text `type-body`/`--color-text-primary`; cell padding `px-3 py-2` (dense) inside `x-table-scroll` wrapper (`px-4` container padding). |
| Hover | Primary hover: `--color-interactive-hover` fill; keep white/dark text contrast. Secondary hover: `--color-surface-sunken` background. Ghost hover: `--color-surface-sunken` + `--color-text-primary`. Row action hover: `--color-interactive-hover` tint/border per `.row-action:hover`; danger row action hover uses danger ramp only. Destructive hover: darker danger ramp, never blue/teal. Hover uses `transition-colors duration-base ease-out`. | Input hover (pointer, non-disabled): `--color-border-strong` border; background remains `--color-surface-secondary`. No layout shift on hover. Select trigger shows same hover border treatment. | Link hover: `--color-interactive-hover` text; underline on hover for inline/breadcrumb links. Nav item hover: subtle `--color-interactive` tint background + `--color-text-primary` icon/text; hover feedback is color plus underline/weight, not color alone. | Row hover (when row is interactive/clickable): `--color-surface-sunken` background; hover applies to the whole row, not a single cell. Non-interactive data rows have no hover color change. Sticky action column keeps its `--color-surface-secondary`/row hover background aligned. |
| Focus | Focus-visible: `ring-2` `--color-focus` with offset against the current surface (`ring-offset-*` matches surface). Focus is required for keyboard and programmatic focus-visible; never remove the focus ring. Focus applies to primary, secondary, ghost, row action, and destructive buttons equally. | Focus-visible: `ring-2` `--color-focus` on `[data-flux-control]` (existing `app.css` convention), border transitions to `--color-focus`; keep label visible. Focus ring meets >= 3:1 against adjacent surface. | Focus-visible: same `ring-2` `--color-focus` ring on the link element; underline remains visible. Nav/breadcrumb current item also keeps `aria-current` (state is not color alone). | Focus-visible: when a row or row control receives keyboard focus, show `--color-focus` ring on the focused control; for keyboard-scroll regions (`x-table-scroll`) keep the container focus ring (`tabindex="0"`, `role="region"`). |
| Active / pressed | Active: slightly deeper than hover within the same ramp (`--color-interactive-hover`/pressed equivalent for primary, `--color-surface-sunken` for secondary/ghost). Destructive active stays in danger ramp. No translate/scale motion beyond optional instant feedback; respect reduced motion. | Active text entry shows caret and focus ring; select/menu trigger active/open uses `--color-border-strong` + focus ring. No separate "pressed" color that conflicts with focus. | Active/current nav item: `--color-text-primary` text, `type-body` weight 500, subtle `--color-interactive` tint indicator and `aria-current="page"`. Active pressed link uses `--color-interactive-hover`. | Selected row (when selection exists): subtle `--color-interactive` tint plus a visible selected indicator (checkbox/radio or selected label); selected is never color alone. |
| Disabled | Disabled: reduced emphasis (`--color-surface-sunken`/muted border, `--color-text-muted` text), no hover color change, no pointer action, `cursor-not-allowed` where appropriate. Primary disabled keeps readable label; destructive disabled does not imply confirmation. | Disabled: `--color-surface-sunken` background, `--color-border` border, `--color-text-muted` value/placeholder, no hover or focus ring except programmatic read-only review; label remains `--color-text-secondary`. | Disabled nav/link affordance: render as non-interactive text (`--color-text-muted`, no pointer, no hover underline) or omit the link; do not leave a disabled anchor that appears interactive. | Disabled row action: muted outline/text, no hover, remains labeled. A disabled action is not a confirmation and not a permission explanation by itself (see §2). |
| Loading | Loading: button shows an in-flight indicator (`animate-spin` icon) plus the existing label, becomes non-interactive, and sets `aria-busy`/disabled. Hover is suppressed while loading. Primary loading keeps Access Blue fill; destructive loading keeps danger fill. | Field loading (async validation/options): keep value visible, show a small spinner or helper text, avoid layout jump (`min-h`/reserved space). Input remains readable; do not block the whole form unless submit is in flight. | Nav/link loading (navigation pending): keep label visible; optional spinner beside label; do not rely on animation alone, pair with text/state (`aria-busy` on the control). | Row action loading: replace icon with spinner but keep the action label; row remains identifiable. Bulk table loading uses skeleton/inline progress, not a blank table (see §3). |
| Validation | N/A for standard buttons except form submit summary. Submit buttons remain enabled/disabled by form rules but validation errors are shown at the field/summary, not by button color alone. | Invalid: `--color-danger` border/icon/message with `type-secondary` error text and warning icon; `aria-invalid="true"` and `aria-describedby` error id. Valid (optional, only when helpful): `--color-success` icon/text, never color alone. Help text uses `--color-text-secondary`. | N/A (links do not carry validation). If a link target is unavailable, show an inline error/status message with text + icon. | Row-level validation/error (e.g. failed inline operation): show an error badge/message in the row with `--color-danger` token, label, and icon; keep row data visible. |
| Success | Success action result: transient confirmation uses a toast/inline success message with `--color-success`/`--color-verified-text` token, check icon, and text label; the button returns to default state after completion. | Successful save: optional inline "Saved" text with check icon (`--color-success`), not just a green border. Field returns to default unless still focused. | N/A; navigation success is the destination state. | Row success: status cell/badge shows success label + icon + text (e.g. "Completed"). Do not mark a row as success by green color alone. |
| Error | Error action result: keep the button recoverable (return to default or show retry label). Error feedback appears as inline message/toast with `--color-danger`, icon, and specific text; destructive failures must not silently clear the confirmation context. | Error state persists until corrected or dismissed; message explains the problem and next step. Do not clear the user's input on validation error. | Broken/unavailable destination: show explicit error text near the link/control, not only red styling. | Row error: show `--color-danger` label + icon + reason (e.g. "Failed: connection timed out"); provide retry/details action when applicable. |

**Implementation notes (grounded in audit):** Flux control focus is centralized via `[data-flux-control]` focus ring in `app.css`; row actions use `.row-action` / `.row-action-danger`; table action columns use sticky positioning with a surface-matching background; `x-table-scroll` provides `overflow-x-auto`, `tabindex="0"`, and a focus ring. All hover/focus/active/loading visuals must remain compatible with these shared primitives.

## 2. Destructive actions

Destructive actions (delete, purge, remove, force-remove, overwrite-risk operations) use a confirmation pattern that makes the object, effect, and recovery boundary explicit. The UI follows the domain rules: restores are never in-place, and dangerous operations are never hidden behind hover-only or color-only affordances.

### Confirmation pattern

- **Trigger:** A destructive button uses the destructive variant (`flux:button variant="danger"` or `x-row-action :danger="true"`), with a specific label (`Delete server`, `Purge backup`, `Remove key`) and a danger icon where space allows. It is never the only primary page action.
- **Dialog wording:** The confirmation dialog (`flux:modal`) states the object name, the irreversible effect, and any scope boundary. Structure: title = action + object ("Delete server \"stratum-prod\"?"); body = one sentence on what will be removed and whether it can be undone ("This removes the server record and its related plan/classification history from Storvanta. This cannot be undone."); final action button repeats the action ("Delete server"). Avoid vague copy ("Are you sure?") without the object/effect.
- **Focus behavior:** Opening the dialog moves focus to the dialog container/title region (Flux modal default). Initial focus lands on the safest actionable control: the Cancel/secondary button for irreversible destructive actions. The destructive confirm button is present but not pre-focused. Focus is trapped inside the modal while open; `Escape` closes the modal and returns focus to the trigger; completing/cancelling returns focus to the trigger. All dialog controls show the standard `--color-focus` ring.
- **Action states:** The confirm button uses destructive styling, shows loading (`aria-busy`, spinner + label) while the request runs, and is disabled during submission to prevent double-submit. Cancel remains available unless the operation is already committed server-side.

### Disabling vs confirming

| Pattern | Use when | Behavior | Do not use when |
|---|---|---|---|
| Disabled control | The action is unavailable because a prerequisite is missing, the user lacks permission, or the domain state forbids it (e.g. blocked plan finalization, missing required selection). | Show the control disabled with `--color-text-muted`/`--color-surface-sunken` treatment and no hover. Provide adjacent explanation text (`type-secondary`, `--color-text-secondary`) stating why and what to do next. Disabled is not a confirmation. | The action is available but dangerous. Never disable-danger as a substitute for confirmation. |
| Confirm dialog | The action is available and destructive/irreversible (delete, purge, force-remove, discard data). | Keep the trigger enabled. Require explicit confirmation in a modal with object-specific wording and a deliberate confirm click. | The action is reversible, low-risk, or blocked by state. Do not add confirmation friction to safe toggles. |
| Typed/explicit confirm (rare) | The effect is exceptionally high impact (e.g. deleting a destination with stored backups, or a future operation that destroys recoverable data). | Add a typed name/token field or explicit checkbox acknowledgment in addition to the confirm button. Use only when accidental confirmation would be costly. | Routine deletions where object-specific dialog wording is sufficient. |

Destructive actions never execute on hover, on row click, or on an unlabelled icon alone. For root-written host trees and restore targets, the UI must follow the domain rule: restore lands in a fresh location alongside the original and never overwrites live data in place; removal of root-written trees is handled by the established `RootTree` protocol, not an ad-hoc destructive shell action.

## 3. Long-running operations

Long-running operations include discovery/probe, backup runs, restore runs, verification runs, migration/deploy flows, connection tests, and report generation. The audit evidence includes `x-ops.in-flight` usage on Activity/Plans, `wire:poll.3s` on in-flight/table-scroll regions, progress lines (`transition-[width] duration-300 ease-out` / `duration-500`), and modal-driven operational actions.

### Feedback pattern (in-flight and progress)

- **Immediate acknowledgement:** When an operation starts, the triggering control enters loading state (spinner + label, `aria-busy`, disabled) and the page shows an in-flight surface within the same view. Do not leave a click with no visible result.
- **In-flight surfaces:** Use `x-ops.in-flight` (or the same pattern) for active runs: show operation name, target (server/destination/restore target path), state label, elapsed/started time where available, and a spinner icon (`animate-spin`). Pair animation with text; animation is never the only signal.
- **Progress:** Use `x-ops.progress-line` or equivalent only when real progress/phase is known. Width transitions use `duration-slow`/`duration-progress` with `ease-out`; under reduced motion the width updates instantly. For unknown duration, show an indeterminate state as a labeled "In progress" status with spinner, not a fake percentage.
- **Polling/refresh:** Poll-driven views keep the existing `wire:poll.3s` cadence on the scoped region (e.g. table/in-flight block) rather than whole-page reloads. Polling updates status text/badges; it must not steal focus or reset scroll position.
- **Blocking vs non-blocking:** Non-blocking operations (queued backup/verification) return the user to the page with an in-flight row/card and a link to details. Blocking modal operations (connection test, short validation) keep the modal open with loading state and a clear cancel/close rule.

### Completion and failure surfaces

| Outcome | Surface | Content requirements | Visual treatment |
|---|---|---|---|
| Completed | Inline status update, row badge, toast, or detail card | What completed, what object it affected, and the next useful action (view report, open restore, view verification). Include timestamp where relevant. | `--color-success` / `--color-verified-text` for the icon/accent only as appropriate; label + icon + text. Do not collapse check states into one "Verified" pill (see §5). |
| Completed with warnings | Detail card/callout plus status badge | "Completed with warnings" label, warning icon, and the specific warning/review reason. | `--color-warning` accent, label + icon + text; warning never color alone. |
| Failed | Inline error surface in the same context (row, card, modal, or toast) | "Failed" label, error icon, plain-language reason, and a recovery action (Retry, View logs/details, Check connection). Preserve user input and context. | `--color-danger` accent, label + icon + text; keep retry as a normal/primary action, not danger-styled. |
| Cancelled / dismissed | Status badge/row state | "Cancelled" or "Dismissed" label with neutral/muted treatment and actor/time if available. | `--color-text-muted`/neutral badge, label + icon; no danger color unless data was lost. |
| Stale / needs attention | Badge/callout (`x-stale-badge` pattern) | What is stale, why it matters, and the refresh action. | Amber/warning token with label + icon; stale is a state, not only a color. |

For backup/restore/verification state, the UI must keep domain meanings separate: backup completed, integrity checked, and restore verified are shown as separate check-state line items with their own labels/icons (see §5). A long-running operation finishing does not upgrade a later check state.

## 4. Keyboard and assistive access

### Keyboard navigation

- All interactive controls (links, buttons, inputs, selects, checkboxes, radios, switches, menu items, tabs, icon buttons, row actions) are reachable by keyboard in a logical order.
- Use native elements first (`button`, `a`, `input`, `select`) so Tab/Shift+Tab, Enter/Space, and arrow-key behavior work by default. Custom composites (menus, modals, radio groups, steppers) follow WAI-ARIA keyboard patterns.
- Modal dialogs trap focus while open; `Escape` closes dismissible modals; focus returns to the trigger on close. Non-dismissible blocking flows must still provide a keyboard-accessible cancel/exit path when safe.
- `x-table-scroll` containers are keyboard scrollable (`tabindex="0"`) and expose `role="region"` with an accessible label where needed.
- Skip repetitive navigation where the app shell makes it necessary: provide a visible-on-focus skip link to main content in the app layout.

### Focus visibility

- Focus-visible uses the `--color-focus` token (`#2563EB` light / `#60A5FA` dark) with `ring-2` and an offset against the adjacent surface (`ring-offset-*`). This matches the existing `[data-flux-control]` focus convention and extends it to links, buttons, icon buttons, row actions, and menu items.
- Focus indicators must meet >= 3:1 contrast against adjacent surfaces in both themes (`design-tokens.md` §1 contrast notes). Never remove focus outlines; never rely on color change alone to show focus.
- Hover and focus are independent: a hovered control that receives keyboard focus still shows the focus ring. Focus-visible is shown for keyboard/programmatic focus as appropriate; mouse click should not leave an obtrusive ring where `:focus-visible` would suppress it.
- Sticky action columns, scroll containers, and modal controls keep focus rings unobscured (no `overflow-hidden` clipping of the ring).

### Screen-reader labels

- Every control has an accessible name: visible `<label>` for form fields, text content for buttons/links, and `aria-label`/`aria-labelledby` for icon-only controls (theme toggle, bell, close, copy, overflow).
- Status indicators expose text, not just color/icon: badges and score components include the visible label; icons are decorative (`aria-hidden="true"`) when adjacent text already names the state.
- Images/icons that convey meaning have text alternatives; decorative brand marks use `aria-hidden` or an appropriate label per context.
- Dynamic updates (toasts, validation errors, in-flight status changes, polling refreshes) use polite `aria-live` regions where the user needs awareness without focus theft.
- Tables use semantic table markup (`th`, scope/headers as needed), and action columns have column headers. Empty states use text, not icon-only placeholders.

### Contrast and accessible references

- Text contrast follows WCAG AA: normal text >= 4.5:1, large text >= 3:1, UI component boundaries/focus indicators >= 3:1 (`design-tokens.md` §1).
- Token pairs are chosen for contrast: primary text (`--color-text-primary`) on surface tokens is >= 12:1; secondary >= 7.5:1; muted (`--color-text-muted`) is borderline AA and used only for hints/placeholders, never as the sole carrier of meaning.
- Interactive blue (`--color-interactive`) is >= 4.56:1 on white and >= 5.6:1 on navy; hover (`--color-interactive-hover`) is darker/lighter for stronger contrast. Do not place pale teal (`#36C7B7`) as small text on white/cloud surfaces.
- Status colors are validated for text/icon use (`--color-success` text `#10796B` on white ≈ 4.5:1, danger/warning/tier/nature/recovery values per token table). Graphic-only accents (e.g. `--color-verified-accent`) are never used as normal-size text.

### Reduced motion

- Honor `prefers-reduced-motion: reduce` everywhere. Under this media query, transitions and animations become effectively instant (`duration` reduced to `0.01ms`, no spin/pulse loops), while the state change itself still happens.
- Apply Tailwind's `motion-reduce:transition-none motion-reduce:animate-none` alongside normal motion classes for hover transitions, progress bars, expand/collapse, spinners, and skeletons.
- Motion is never the only signal: loading uses spinner plus text/`aria-busy`; progress uses width plus label/value; expand/collapse uses state (`aria-expanded`, visible content) not animation; hover uses color/border/underline changes that remain visible without transition.
- The reduced-motion rule applies to every motion token in `design-tokens.md` §6 (`duration-instant` through `duration-progress`, `ease-out`, `ease-linear`) and to any new component motion.

## 5. Status communication

Status communication makes operational state understandable at a glance without relying on perception of color. This standard applies to badges, banners, table cells, cards, alerts, recovery/verification surfaces, and inline messages.

### Standard: never color alone

- Every status uses **label + icon + text** (and reason/detail text when the user must act). Color is a secondary reinforcement.
- The label is the canonical state name (enum/value label or plain-language equivalent). The icon is consistent for the state family. The text gives context ("Verified by restore test 2 hours ago", "Needs human decision").
- `tier` and `data_nature` are separate axes: never merge them into one badge, never reuse `UNKNOWN` across axes, and never let confidence change a tier label.
- Confidence is display-only metadata beside `tier` (e.g. "Confident · 92%"); it does not change behavior, color, or tier.
- Recovery Score and the three check states are distinct: backup completed, integrity checked, and restore verified are separate line items. A high score or completed backup never renders as a single merged "Verified" pill.
- For warning/danger states, include the next action where possible ("Review classification", "Retry backup", "Open verification").

### Worked examples

#### Tier states (certainty axis)

| State | Label | Icon | Color token | Text/example | Notes |
|---|---|---|---|---|---|
| `tier=EXPLICIT` | Explicit | check-badge / shield-check | `--color-tier-explicit` | "Explicit · Set by operator" | Operator-confirmed; not a guess. |
| `tier=CONFIDENT` | Confident | information / check-circle | `--color-tier-confident` | "Confident · 96% (display only)" | Confidence shown as metadata; does not change behavior. |
| `tier=LIKELY` | Likely | question-mark / attention | `--color-tier-likely` | "Likely · Needs confirmation" | Heuristic; prompt user review. |
| `tier=UNKNOWN` | Unknown | exclamation-triangle | `--color-tier-unknown` | "Unknown · Needs human decision" | Blocks plan finalization until resolved; never used for `data_nature`. |

#### Data nature states (what the data is)

| State | Label | Icon | Color token | Text/example | Notes |
|---|---|---|---|---|---|
| `data_nature=PERSISTENT` | Persistent | archive / database | `--color-nature-persistent` | "Persistent · Valuable data to keep" | Backed up per policy. |
| `data_nature=REGENERATABLE` | Regeneratable | arrow-path / refresh | `--color-nature-regeneratable` | "Regeneratable · Can be rebuilt" | May be included/flagged; does not block finalization like UNKNOWN. |
| `data_nature=DERIVED` | Derived | document-duplicate / copy | `--color-nature-derived` | "Derived · Disposable/low value" | Low visual weight, still labeled. |
| `data_nature=NOT_BACKABLE` | Not backable | no-symbol | `--color-nature-not-backable` | "Not backable · Cannot be backed up safely" | Distinct from unresolved/unknown. |
| `data_nature=UNRESOLVED` | Unresolved | exclamation-circle | `--color-nature-unresolved` | "Unresolved · Needs resolution" | Participates in blocking; never share one "unknown" badge with `tier=UNKNOWN`. |

#### Recovery Score and check states

| State | Label | Icon | Color token | Text/example | Notes |
|---|---|---|---|---|---|
| Recovery Score 0–39 | Low | exclamation-triangle | `--color-recovery-low` | "Recovery Score: 24 (Low) · Restore confidence is poor" | Show numeric score + band label + reason. |
| Recovery Score 40–69 | Medium | exclamation-circle | `--color-recovery-medium` | "Recovery Score: 58 (Medium) · Review failed checks" | Show which components need review. |
| Recovery Score 70–89 | Good | check-circle | `--color-recovery-good` | "Recovery Score: 81 (Good) · Solid, not fully proven" | Informational, not a CTA. |
| Recovery Score 90–100 | Excellent | shield-check | `--color-recovery-excellent` | "Recovery Score: 96 (Excellent) · Strong recovery evidence" | Verified semantics; still label+icon+number. |
| Backup completed | Backup completed | cloud-arrow-up / archive-box | `--color-check-backup-completed` | "Backup completed · Snapshot captured 10 min ago" | Does not imply integrity or restore proof. |
| Integrity checked | Integrity checked | document-check | `--color-check-integrity-checked` | "Integrity checked · Repository check passed" | Does not imply a restore ran. |
| Restore verified | Restore verified | shield-check / arrow-path-rounded-square | `--color-check-restore-verified` | "Restore verified · Restored to a fresh location and validated" | Strongest proof state; separate line item from the other checks. |

When rendering a server or backup summary, show the check states as separate rows/items (e.g. Backup completed: yes; Integrity checked: yes; Restore verified: no) rather than a single merged status. The Recovery Score card (`x-recovery-score-card`) presents the numeric score, band label, icon, and component breakdown together so the user can see why the score is what it is.
