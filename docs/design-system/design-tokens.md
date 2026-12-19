# Stage-A Design Tokens

Single source of truth for the app's design values. Every value lives in this document;
`docs/design-system/typography.md` references token names and redefines nothing. This is a
systematization of the values the audit marked **RETAIN** (`audit-findings.md` §1, §3) plus
the gaps completed from the settled brand identity's color system (`brand-identity.md` §3),
not a redesign. Dark values are always paired: a token is incomplete without its dark value.
Contrast notes are implementation constraints (WCAG AA: 4.5:1 normal text, 3:1 large text
and UI components), not new values.

## 1. Color tokens

These names are the Stage-B CSS custom properties declared under `@theme` in
`resources/css/app.css`. They resolve to the existing brand tokens (`--color-access-blue`,
`--color-recovery-teal`, `--color-midnight-navy`, `--color-cloud-gray`, `--color-slate`,
`--color-muted-slate`, `--color-mist`) and Flux's neutral scale; semantic names are the
stable surface the UI consumes.

| Name | Light value | Dark value | Usage |
|---|---|---|---|
| `--color-brand-navy` | `#14243A` | `#14243A` | Brand foundation (Midnight Navy). Dark shell surface and favicon background; base in dark, `#0F1C2E` used for the deeper app canvas below. White on navy ≈ 14.7:1. |
| `--color-surface` | `#F4F7FB` (Cloud) | `#0F1C2E` | Application/page background, low-glare canvas. Primary text ≈ 12.6:1 light; light text ≈ 12.8:1 dark. |
| `--color-surface-secondary` | `#FFFFFF` | `#14243A` (Midnight Navy) | Panels and sections on the app background; sidebar/cards on light. Slate on white ≈ 15.4:1; light text on navy ≈ 11.8:1. |
| `--color-surface-elevated` | `#FFFFFF` (border + shadow) | `#1A2C42` | Cards, modals, dropdowns, table containers (`x-stat-card` / `x-recovery-score-card` idiom). Keep border separation ≥ 3:1 against adjacent surface. |
| `--color-surface-sunken` | `#EEF2F7` | `#132033` | Table headers, inset areas, muted blocks. Muted text must still reach 4.5:1 here. |
| `--color-text-primary` | `#1E293B` (Slate) | `#E6EDF5` | Body text, headings, primary values. ≈ 12.6:1 on Cloud, ≈ 12.8:1 on dark canvas. |
| `--color-text-secondary` | `#475569` | `#B6C3D6` | Supporting labels, metadata, secondary descriptions. ≈ 7.6:1 on white, ≈ 8.0:1 on navy. |
| `--color-text-muted` | `#64748B` (Muted Slate) | `#93A4BA` | Hints, placeholders, empty-state helper copy only; never the sole carrier of meaning. ≈ 4.76:1 on white (borderline AA), ≈ 5.6:1 on navy. |
| `--color-border` | `#DCE4EE` (Mist) | `#2A3B52` | Dividers, card/table outlines, input borders. Non-text boundary; ≥ 3:1 where it conveys structure. |
| `--color-border-strong` | `#CBD5E1` | `#3A4F6A` | Emphasized boundaries, table/action containers. ≥ 3:1 against surface. |
| `--color-interactive` | `#2563EB` (Access Blue) | `#60A5FA` | Links, primary actions, interactive accents — the only interactive hue (settled). ≈ 4.56:1 on white; ≈ 5.6:1 on navy. White text on light fills, navy text on dark fills. |
| `--color-interactive-hover` | `#1D4ED8` (blue-700) | `#93C5FD` (blue-300) | Hover/active feedback on interactive blue elements only. ≈ 6.7:1 on white; ≈ 8.6:1 on navy. |
| `--color-focus` | `#2563EB` (Access Blue) | `#60A5FA` | Visible keyboard focus, aligned with the existing `ring-2 ring-accent ...` treatment (audit §3). ≥ 3:1 against adjacent surface. |
| `--color-success` | `#10796B` (text/icon), `#36C7B7` (graphic/badge accent) | `#5FD6C7` (text/icon), `#36C7B7` (graphic) | Verified/healthy/success states. `#10796B` on white ≈ 4.5:1; never use pale teal as small text on white; badge fills carry dark text. |
| `--color-warning` | `#B45309` (text/icon), `#F59E0B` (graphic/badge accent) | `#FBBF24` (text/icon/graphic) | Needs attention or review. ≈ 5.0:1 on white light, ≈ 9.0:1 on navy dark; avoid yellow text on white. |
| `--color-danger` | `#DC2626` (text/icon), `#EF4444` (graphic) | `#F87171` (text/icon/graphic) | Destructive, failed, or blocking-critical states. ≈ 4.6:1 on white; ≈ 5.7:1 on navy. |
| `--color-information` | `#2563EB` (text/icon) | `#60A5FA` (text/icon) | Neutral informational emphasis only when clearly not an interactive affordance; prefer neutral text + icon. Same contrast as interactive. |
| `--color-verified-accent` | `#36C7B7` (graphic only) | `#36C7B7` (graphic only) | Decorative/verified mark accent. Never normal-size text on white/cloud; icon, badge fill, or large graphic only. |
| `--color-verified-text` | `#10796B` | `#5FD6C7` | Readable verified label text where a teal text token is unavoidable. ≈ 4.5:1 on white; always pair with label and icon. |
| `--color-decorative-sky` | `#51A4FB` | `#51A4FB` | Decorative Sky Blue (favicon layer strokes); never interactive and never a status substitute. |
| `--color-tier-explicit` | `#10796B` | `#5FD6C7` | `tier=EXPLICIT`: operator-confirmed/settled. Label `Explicit` + check-badge/shield-check icon required. |
| `--color-tier-confident` | `#2563EB` | `#60A5FA` | `tier=CONFIDENT`: high evidence confidence, non-interactive blue. Label `Confident` + information/check-circle icon required. |
| `--color-tier-likely` | `#B45309` | `#FBBF24` | `tier=LIKELY`: heuristic, needs confirmation. Label `Likely` + question/attention icon required. |
| `--color-tier-unknown` | `#DC2626` | `#F87171` | `tier=UNKNOWN`: needs human decision, blocks plan finalization. Label `Unknown` + exclamation-triangle icon required. Never used for `data_nature`. |
| `--color-nature-persistent` | `#166534` (text/icon), `#22C55E` (graphic) | `#86EFAC` | `data_nature=PERSISTENT`: valuable data to keep. Label `Persistent` + archive/database icon required. `#166534` on white ≈ 7.1:1. |
| `--color-nature-regeneratable` | `#B45309` | `#FBBF24` | `data_nature=REGENERATABLE`: rebuildable but included/flagged. Label `Regeneratable` + refresh icon required. Amber family shared with warning but distinguished by axis label and icon. |
| `--color-nature-derived` | `#475569` (slate/zinc) | `#B6C3D6` | `data_nature=DERIVED`: disposable/low-value, low visual weight. Label `Derived` + copy icon required. |
| `--color-nature-not-backable` | `#6D28D9` (violet) | `#C4B5FD` | `data_nature=NOT_BACKABLE`: distinct from unresolved/unknown. Label `Not backable` + no-symbol icon required. ≈ 5.7:1 on white; ≈ 7.7:1 on navy. |
| `--color-nature-unresolved` | `#DC2626` | `#F87171` | `data_nature=UNRESOLVED`: needs resolution, participates in blocking. Label `Unresolved` + exclamation-circle icon required. Never share one "unknown" badge with `tier=UNKNOWN`. |
| `--color-recovery-low` | `#DC2626` | `#F87171` | Recovery Score band 0–39: poor confidence. Label `Low` + numeric score + exclamation icon. |
| `--color-recovery-medium` | `#B45309` | `#FBBF24` | Recovery Score band 40–69: partial confidence, review components. Label `Medium` + warning icon. |
| `--color-recovery-good` | `#2563EB` | `#60A5FA` | Recovery Score band 70–89: solid but not fully proven; informational emphasis, not CTA. Label `Good` + check-circle icon. |
| `--color-recovery-excellent` | `#10796B` | `#5FD6C7` | Recovery Score band 90–100: strong evidence, verified semantics. Label `Excellent` + shield-check icon. |
| `--color-check-backup-completed` | `#2563EB` | `#60A5FA` | Backup-completed check. Label + cloud-arrow-up/archive-box icon; does **not** imply integrity or restore proof. |
| `--color-check-integrity-checked` | `#10796B` | `#5FD6C7` | Integrity-checked check. Label + document-check icon; does **not** imply a restore ran. |
| `--color-check-restore-verified` | `#166534` (verified green, teal accent allowed secondary) | `#86EFAC` | Restore-verified check: strongest proof state. Label + shield-check/arrow-path-rounded-square icon. |

Rules that travel with the table: status never relies on color alone (label + icon, plus
reason where relevant); blue is the only interactive accent; teal is decorative/verified
only; `tier` and `data_nature` stay separate axes with separate colors and separate labels;
confidence is display-only metadata beside `tier` and never drives behavior; the three
check states stay separate line items, never one merged "Verified" pill.

## 2. Typography tokens

Families (`--font-sans`, `--font-mono`) are declared in `typography.md` §1 with their full
fallback chains. This section is the one size/weight/leading/tracking scale. Each row
`type-<name>` becomes four CSS custom properties under `@theme`: `--text-<name>` (size),
`--font-weight-<name>`, `--leading-<name>`, `--tracking-<name>`. `typography.md` references
these names only; it never restates a value.

| Name (`type-<name>`) | Size | Weight | Line height | Letter spacing | Role / existing evidence |
|---|---|---|---|---|---|
| `h1` | 24px (1.5rem) | 600 | 32px (2rem) | `-0.02em` | Page title, `text-2xl` scale. |
| `h2` | 20px (1.25rem) | 600 | 28px (1.75rem) | `-0.01em` | Section title, `text-xl` scale. |
| `h3` | 18px (1.125rem) | 600 | 28px (1.75rem) | `-0.01em` | Card or subsection heading, `text-lg` scale. |
| `h4` | 14px (0.875rem) | 500 | 20px (1.25rem) | `0` | Compact card/section subhead — the dominant `flux:heading level="3"/"4" class="text-sm font-medium"` idiom (audit §3). |
| `body` | 14px (0.875rem) | 400 | 20px (1.25rem) | `0` | Default UI body text, `text-sm`. |
| `secondary` | 12px (0.75rem) | 400 | 16px (1rem) | `0` | Descriptions, sub-values, helper copy — `text-xs` (audit §3 stat-card). |
| `label` | 12px (0.75rem) | 500 | 16px (1rem) | `0.01em` | Field labels and badge labels; `[data-flux-label]` uses `leading-tight` (audit §3). |
| `button` | 14px (0.875rem) | 500 | 20px (1.25rem) | `0` | Flux button text at default size; row actions use the same style at `size="sm"`. |
| `numeric-data` | 30px (1.875rem) | 500 | 36px (2.25rem) | `-0.02em` | Stat values: `text-3xl font-mono font-medium` with tabular figures (`x-stat-card`). |
| `numeric-data-display` | 48px (3rem) | 700 | 48px (3rem) | `-0.025em` | Recovery Score display: `text-5xl font-bold tracking-tight` (`x-recovery-score-card`). 700 is reserved for this display and wordmark emphasis; confirm Bunny delivers 700 before relying on it (currently 400/500/600 are wired). |
| `technical-value` | 14px (0.875rem) | 500 | 20px (1.25rem) | `0` | Enum labels, reason strings, fingerprints, cron values — mono stack, tabular figures. |
| `code` | 12px (0.75rem) | 400 | 20px (1.25rem) | `0` | Code, shell scripts, terminal output, long file paths — mono stack. |

Supporting sub-scales: weights `400 regular / 500 medium / 600 semibold / 700 display`;
leading `1.0 (tight) / 1.25 (compact) / 1.33 (snug) / 1.43 (normal) / 1.5 (relaxed)`;
tracking `0 (body) / 0.01em (labels) / -0.01em to -0.02em (headings) / -0.025em (display)`.
All sizes are expressed in px with their rem equivalents so Stage B can emit either
Tailwind utilities or `--text-*` custom properties without a second scale.

## 3. Spacing tokens

One 4px-based scale (`space-<n>` maps to Tailwind's `p-*`/`m-*`/`gap-*`): `0` → 0,
`1` → 4px (0.25rem), `2` → 8px (0.5rem), `3` → 12px (0.75rem), `4` → 16px (1rem),
`5` → 20px (1.25rem), `6` → 24px (1.5rem), `8` → 32px (2rem), `10` → 40px (2.5rem),
`12` → 48px (3rem), `16` → 64px (4rem).

Named standards (these are the values new screens reuse, not new scales):

- **page padding:** 24px (`p-6`) on desktop, 16px (`p-4`) on small screens; `flux:main` owns the page region.
- **section spacing:** 24px between major sections (`space-y-6` / `gap-6`); 32px (`space-y-8`) between large settings sections where the existing page already uses `space-y-8`.
- **component spacing:** 16px (`gap-4`) between sibling controls/cards; 12px (`gap-3`) inside compact card rows (`x-recovery-score-card`).
- **card padding:** 24px (`p-6`) for standard cards (`x-recovery-score-card`); 16px (`p-4` with `px-4`) for compact stat cards (`x-stat-card`).
- **form spacing:** 8px (`gap-2`) between a field and its label/input (`[data-flux-field]` in `app.css`); 16px (`gap-4`) between fields; 24px (`gap-6`) between field groups; label leading is `leading-tight`.
- **table cell padding:** 12px horizontal / 8px vertical (`px-3 py-2`) on dense and group-header rows; table wrapper adds `px-4` because `flux:table` renders with zero horizontal padding (audit §3 / `ui-foundations.md`).
- **navigation spacing:** 8px (`gap-2`) between sidebar items and icon/label pairs, 16px (`gap-4`) between sidebar groups, 12px (`gap-3`) in the top bar; sidebar has `p-4` internally.
- **grid gap:** 16px (`gap-4`) for dashboard/card grids; responsive columns follow `sm:grid-cols-2 lg:grid-cols-4` (or `md:grid-cols-2 lg:grid-cols-4` on the dashboard), never a bespoke per-page gap.

## 4. Shape and depth

Border-radius scale: `none` 0 (flush table edges), `sm` 4px (`rounded` — small controls and inline badges), `md` 6px (`rounded-md` — compact interactive chips/focus targets), `lg` 8px (`rounded-lg` — nested table scroll wrappers, welcome buttons), `xl` 12px (`rounded-xl` — standard cards and outer table wrappers, the dominant RETAIN idiom), `full` 9999px (pills/avatars). Keep radii restrained; no oversized rounded cards.

Border widths: `0` for dividers that are pure whitespace separators; `1px` (`border` / `ring-1`) default for cards, table containers, and inputs; `2px` (`ring-2`) reserved for focus indicators. Divider treatment: a single 1px line in `--color-border` (`#DCE4EE` / `#2A3B52`) or `flux:separator`; use `--color-border-strong` only to emphasize a boundary; never double up `border` + `ring-1` on the same edge unless the ring is the focus indicator.

Shadow levels (few, restrained): `none` (default for table rows and dense surfaces), `sm` (`shadow-sm`, the only card shadow — `x-stat-card` / `x-recovery-score-card`), `focus` (`ring-2 ring-accent ring-offset-2 ring-offset-accent-foreground`, not an elevation shadow). No `shadow-md` and above, no colored glows, no 3D.

Surface elevation mapping: `--color-surface` (Cloud / `#0F1C2E`) is the base canvas with no shadow; `--color-surface-secondary` (white / Midnight Navy) is a panel on that canvas with a 1px border; `--color-surface-elevated` (white / `#1A2C42`) adds `shadow-sm` for cards, modals, dropdowns; `--color-surface-sunken` (`#EEF2F7` / `#132033`) is inset with no shadow. In dark mode elevation is carried by surface color plus border contrast, not by larger shadows.

## 5. Layout tokens

| Token | Value | Behavior / evidence |
|---|---|---|
| Content width — page | Fluid inside `flux:main` (no fixed max width) | Dashboard/list screens fill the content region; density is handled by grids and `x-table-scroll`, not by capping the page. |
| Content width — form | 672px (`max-w-2xl`) default; 896px (`max-w-4xl`) for wide settings form sections | Existing `servers/⚡edit` and settings pages; helper text 384px (`max-w-sm`) for readable line length. |
| Content width — modal | 512px (`max-w-lg`) default; 672px (`max-w-2xl`) for wide modals; 896px (`max-w-4xl`) for the file browser | Dominant Flux modal sizes; viewport-capped (`max-h-[85svh]`) for tall content. |
| Sidebar width | 256px (16rem, `w-64`) expanded | Flux sidebar default (`resources/views/layouts/app/sidebar.blade.php`); collapses on mobile via `collapsible="mobile"` and hides at `lg:hidden` for the toggle. |
| Header height | 48px (3rem) content bar | Top bar uses `px-4 py-2` with `gap-3` and a 1px bottom border (`components/top-bar.blade.php`); stays compact and sticky with the app shell. |
| Breakpoint `sm` | 640px | Card grids become two columns; mobile sidebar collapse boundary. |
| Breakpoint `md` | 768px | Dashboard grid two columns; settings layout splits (`md:flex-row`). |
| Breakpoint `lg` | 1024px | Card grids reach four columns; sidebar toggle hidden, full nav shown. |
| Breakpoint `xl` / `2xl` | 1280px / 1536px | Available to Tailwind but no app-specific layout switches today; do not invent new ones per page. |

Grid behavior: `sm:grid-cols-2 lg:grid-cols-4` for stat/metric cards, `md:grid-cols-2 lg:grid-cols-4` for the dashboard, `gap-4` for both. Tables never get a separate mobile layout — wrap every `flux:table` in `x-table-scroll` (`overflow-x-auto`, `tabindex="0"`, `role="region"`, rounded container, optional `wire:poll.3s`). Detail pages keep one header (name + badges) followed by a body of cards/sub-tables, and every list keeps an empty state.

## 6. Motion tokens

| Token | Value | Usage |
|---|---|---|
| `duration-instant` | 0ms | State changes that must feel immediate (checkbox toggles, disclosure content). |
| `duration-fast` | 150ms | Micro-interactions and expand/collapse. |
| `duration-base` | 200ms | Hover/color transitions — the existing `transition-colors duration-200` idiom. |
| `duration-slow` | 300ms | Progress width (`transition-[width] duration-300 ease-out` in `x-ops.progress-line`). |
| `duration-progress` | 500ms | Long report/progress bar fills (`transition-all duration-500` in the report export). |
| `ease-out` | `cubic-bezier(0, 0, 0.2, 1)` | Default for transitions and progress; motion decelerates into the final state. |
| `ease-linear` | `linear` | Indeterminate spinner rotation only. |

Hover transitions: animate `color`, `background-color`, and `border-color` only, with `duration-base`/`ease-out`; interactive elements already carry dark-paired hover colors (`--color-interactive-hover`, `.row-action:hover`). Never transition layout-affecting properties (`width` of a container, `height`, `top/left`) for hover.

Loading animation: `animate-spin` for in-flight icons (`x-ops.in-flight`, file-browser refresh), `animate-pulse` for skeleton/loading opacity — never a new spinner design. Poll-driven views keep the existing `wire:poll.3s` cadence; progress fills use `duration-slow`/`duration-progress`. Loading state must also be conveyed by text/icon, not animation alone.

Expand/collapse behavior: 150ms (`duration-fast`) opacity + height or `grid-template-rows` transition for disclosures and accordions; content is present in the DOM with an accessible state attribute, and the transition never delays the state change. Dense table rows and modal opens stay instant to avoid layout shift.

Reduced-motion rule: honor `prefers-reduced-motion` everywhere. Under `@media (prefers-reduced-motion: reduce)` set transition/animation durations to `0.01ms` (effectively instant), remove spin/pulse loops, and keep the state conveyed by color, label, or icon. In Blade use Tailwind's `motion-reduce:transition-none motion-reduce:animate-none` alongside the normal classes; no component may rely on motion as the only signal. The reduced-motion rule applies to every token above, including progress bars and hover transitions.

## 7. Implementation surface

Stage B implements this system through the Tailwind CSS v4 **CSS-first** mechanism the audit
found (`audit-findings.md` §1): there is no `tailwind.config.*` file and no `@tailwind theme`
at-rule. `resources/css/app.css` imports `@import 'tailwindcss'`, imports the Flux stylesheet,
declares `@custom-variant dark`, and holds the `@theme` block (today: `--font-sans`,
`--color-zinc-*`, `--color-report-blue-*`, and the brand tokens) with the dark remap in
`@layer theme .dark` plus the `@layer base` border-color baseline.

Target files:

- `resources/css/app.css` — the **single token source**. Stage B adds the semantic aliases
  from §1 (`--color-surface`, `--color-text-primary`, `--color-interactive`, tier/nature/
  recovery state tokens, etc.), the scale custom properties from §2, and the spacing/shape/
  layout/motion tokens under `@theme`; dark values are remapped in `@layer theme .dark`
  next to the existing `--color-access-blue` / `--color-recovery-teal` pairs. The existing
  `--color-*` brand tokens stay as the base the aliases point at.
- `vite.config.js` — already loads Instrument Sans via `bunny('Instrument Sans', ...)` and the
  Tailwind Vite plugin; no font/theme build step is added.
- `resources/views/**` — consumers. Screens use Tailwind utilities and shared Blade
  components (`x-row-action`, `x-table-scroll`, `x-stat-card`, `x-recovery-score-card`) that
  read the tokens; no page-local CSS variables or one-off color/font declarations.
- `package.json` / `composer.json` — dependencies already present (`tailwindcss`,
  `@tailwindcss/vite`, `livewire/flux`); Stage B adds no dependency.

Constraints: one token system only (no second theme layer, no JS-injected palette, no
standalone config file, no external rules repo); no new dependencies; values are never
duplicated outside `resources/css/app.css` and this document. Report/export HTML keeps its
print-only self-contained CSS as the documented exception until a deliberate alignment task
(audit §3 ELIMINATE, `brand-identity.md` §3), and site (`site/`) tokens remain a separate
VitePress surface, not a second app token system.
