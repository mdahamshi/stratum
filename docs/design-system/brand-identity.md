# Storvanta Brand Identity (Stage A)

*Proposal — Stage A identity document. Builds on the factual basis in `docs/design-system/audit-findings.md` (read first) and the settled brand decisions in `.ai/rules/branding.md` and `.ai/rules/brand.md`. Settled decisions remain settled: Access Blue (`#2563EB` light / `#60A5FA` dark, the dark variant always paired) is the interactive color; teal is decorative/verified only and never interactive; type is Instrument Sans via Bunny; the existing logo and favicon assets are reused, never redrawn. Where the audit surfaced a real defect, it is recorded below as a proposed exception with evidence — not a redesign.*

## 1. Brand foundation

### Brand personality and characteristics

Storvanta is a storage-intelligence and verified backup recovery product for Docker and self-hosted infrastructure. Its personality is technical, dependable, and calm under pressure — the product a careful operator trusts with recovery, not a generic cloud dashboard.

- **Reliability.** The product proves recovery; it does not merely report that a backup ran. Language, states, and visuals favor evidence over reassurance.
- **Intelligence.** Classification and the policy/plan model are the core IP (see `docs/classification-model.md`, `docs/backup-model.md`). The identity should feel analytical and precise, not decorative.
- **Technical precision.** Storage facts, tiers, data natures, policies, and scores are shown exactly as the domain defines them. The UI names what it means.
- **Security.** Host interaction is SSH-only through a dedicated non-root user (`docs/architecture.md`); restores land in a fresh location, never in place. The identity communicates restraint and safe defaults.
- **Professionalism.** Restrained palette, consistent components, and clear hierarchy. No novelty for its own sake.
- **Transparency.** UNKNOWN/UNRESOLVED states, blocking reasons, and recovery-score components are surfaced plainly (audit §6). Nothing is silently guessed or hidden.
- **Confidence.** Confirmed, verified outcomes read as settled (teal/verified language) without hype; the product earns confidence by showing proof.
- **Control.** Operators review classifications, finalize plans, and trigger restores intentionally. The UI makes the operator the decision-maker.
- **Recoverability.** The end state is a proven restore (Recovery Score, fresh restore target, recovery commands). Identity reinforces "recoverable" over "backed up".

### Design philosophy and visual principles

- **Sophistication from typography, proportions, and consistency — not decoration.** Instrument Sans (400/500/600, already wired via Bunny/Vite per audit §1; 700 reserved for brand/wordmark emphasis per `docs/storvanta-site-identity.md`) provides hierarchy through weight, size, and spacing. Layout uses clear proportions, generous but purposeful whitespace, and consistent radii/elevation.
- **One coherent system across phases.** Reuse Flux primitives and the shared components/conventions already audited (`x-table-scroll`, `x-row-action`, `x-stat-card`, `x-recovery-score-card`, status-badge mappings; audit §3). Extend by convention, not by one-off invention.
- **Semantic clarity.** Color, icon, and label together communicate meaning. Domain distinctions the UI must express (audit §6) drive visual distinction.
- **Calm density.** Infrastructure data can be dense; group it, label it, and align it. Density is acceptable when structured; emptiness is not a substitute for clarity.
- **Accessible by default.** Text/background pairings meet WCAG AA contrast; focus states are visible (existing `ring-accent` treatment, audit §3); status never relies on color alone.

### Avoid-list

- No generic SaaS-dashboard look (gratuitous hero stats, filler cards, decorative charts without meaning).
- No excessive gradients or glassmorphism.
- No decorative illustrations; no skeuomorphism, no 3D, no stock imagery (settled, `.ai/rules/branding.md`).
- No random accent colors; blue is the only interactive accent, teal is decorative/verified only (settled).
- No oversized rounded cards or shadows; keep the existing restrained radius/elevation (`rounded-xl`/`shadow-sm` card idiom, audit §3).
- No overly dense or empty layouts; structured density over clutter, purposeful space over void.
- No unnecessary animation; motion only when it communicates state change (e.g. in-flight progress) and respects reduced-motion preferences.
- No inconsistent iconography; use the existing Flux/Heroicon icon set consistently, sized and colored by role.
- No per-page styling dialects; shared components/tokens over hand-rolled page-local color/button patterns (audit §3 flags mixed action styles and local report CSS as eliminate).

### Intended emotional impression

A competent operator should feel: *"This system is precise, honest about what it knows, and will not surprise me during recovery."* The product feels calm, inspectable, and in control — never playful, never alarming without cause, never vague.

### How identity relates to product usability

- **Trust follows evidence.** Verified/settled states use Recovery Teal; interactive affordances use Access Blue. The color split (interactive vs verified) mirrors the product split (action vs proof).
- **Domain semantics are first-class.** `tier` and `data_nature` remain visually distinct axes (audit §6.1); blocking UNKNOWN/UNRESOLVED is unmistakable (audit §6.5); backup-completed / integrity-checked / restore-verified are three distinct checks (audit §6.8).
- **Consistency reduces operator error.** Shared row-action, table, badge, and card patterns (audit §3) mean the same control looks and behaves the same everywhere.
- **Accessibility is operational.** Focus rings, contrast, labels+icons, and non-color status cues keep the UI usable in light and dark environments and for color-vision deficiencies.

## 2. Logo and branding

Grounded in audit §7 (`public/favicon.ico`, `public/favicon.svg`, `public/apple-touch-icon.png`, `resources/views/components/app-logo.blade.php`, `resources/views/components/app-logo-icon.blade.php`).

### Assets (reuse only — never redrawn)

| Asset | Role | Evidence |
|---|---|---|
| `resources/views/components/app-logo-icon.blade.php` | Primary mark component (stacked storage layers + recovery check). Uses `currentColor` strokes with a `text-recovery-teal` class hook for the decorative teal mark. ViewBox `0 0 40 40`. | Audit §7; `resources/views/components/app-logo-icon.blade.php:1-11`; pinned by `tests/Feature/BrandAssetsTest.php:10-21`. |
| `resources/views/components/app-logo.blade.php` | Brand lockup: icon + "Storvanta" wordmark/name via Flux brand slots; supports sidebar/brand variants. | Audit §7; `resources/views/components/app-logo.blade.php:1-13`; used by sidebar and auth layouts. |
| `public/favicon.svg` | SVG favicon. `viewBox="0 0 32 32"` (32×32), Midnight Navy `#14243A` rounded-rect background (rx 6), Sky Blue `#51A4FB` layer strokes, Recovery Teal `#36C7B7` check stroke, Storvanta title. The layer strokes use Sky Blue `#51A4FB`, an existing token (`--color-sky-blue`, `resources/css/app.css:31`). | Audit §7; `public/favicon.svg:1-16`; pinned by `tests/Feature/BrandAssetsTest.php:23-35`. |
| `public/apple-touch-icon.png` | Apple touch icon, 180×180 RGBA PNG. | Audit §7; referenced by `resources/views/partials/head.blade.php:15`. |
| `public/favicon.ico` | Legacy ICO favicon. | Audit §7; referenced by `resources/views/partials/head.blade.php:13`. |
| `site/public/*` copies | Docs-site copies of favicon/logo assets; must remain byte-identical to app copies. | `.ai/rules/branding.md`; `tests/Feature/BrandAssetsTest.php:54-75`. |

### Usage

- **Application shell:** `x-app-logo` renders in the sidebar brand link (`resources/views/layouts/app/sidebar.blade.php:16`) and the auth simple layout (`resources/views/layouts/auth/simple.blade.php:11`). The mark is decorative brand identity; it is not an interactive control.
- **Favicon / app icon:** `resources/views/partials/head.blade.php` references the favicon trio (`favicon.ico`, `favicon.svg`, `apple-touch-icon.png`) and theme-color. The SVG favicon is the primary vector source; ICO/PNG are platform fallbacks.
- **Color behavior:** The icon inherits `currentColor` for strokes and uses `text-recovery-teal` as a decorative hook (teal is decorative only, never interactive — settled). On dark surfaces the mark remains legible because strokes follow current text color while the teal accent keeps the brand signal.

### Sizing and clear space

- **Sidebar lockup:** rendered at the compact nav size provided by the app-logo component (`h-8` icon container in the component) with the product name beside it; keep the component's internal gap and do not compress the name below legible size.
- **Auth mark:** icon renders at a larger standalone size (`size-9` in the auth layout usage) above the auth card; centered with comfortable vertical separation (existing `mb-7` pattern).
- **Favicon:** use the provided assets as-is; do not regenerate from ad-hoc screenshots. SVG scales; PNG/ICO are fixed-size fallbacks.
- **Clear space:** maintain clear space around the mark equal to at least the height of one storage-layer step on all sides. Never crowd the mark with borders, badges, or adjacent controls.
- **Minimum size:** do not render the full lockup below 24 px icon height in-app; for 16–32 px contexts use the icon-only favicon/mark (no wordmark).

### Background compatibility (light and dark)

- **Light backgrounds (Cloud/white surfaces):** mark strokes use the current dark text color; teal accent reads as brand decoration. Wordmark uses the default foreground.
- **Dark backgrounds (Midnight Navy / dark surfaces):** mark strokes follow light currentColor; teal accent remains the decorative Recovery Teal token (`#36C7B7`, remapped in dark theme context per existing token system). The favicon SVG carries its own Midnight Navy (`#14243A`) background, so it is self-contained on light/dark browser chrome.
- **Do not** place the logo on unvetted saturated backgrounds; prefer Cloud/white/Midnight Navy or neutral surfaces that preserve contrast.

### Restrictions on modification

- Never redraw, stretch, skew, rotate, recolor, outline, shadow, or animate the mark.
- Never replace the teal decorative accent with Access Blue (blue is interactive only) or any other accent.
- Never add gradients, glow, 3D, or container shapes around the mark.
- Never substitute another typeface for the wordmark.
- Keep `site/public/*` favicon/logo copies byte-identical to `public/*` (pinned by `tests/Feature/BrandAssetsTest.php`).

### Limitations found in audit (evidence) and proposed improvements

1. **Wordmark is component text, not a path/locked asset (audit §7, `app-logo.blade.php`; site identity notes wordmark-to-paths for production/favicon use).** *Proposed improvement:* for standalone/exported logo assets only, produce a path-outlined wordmark variant; keep the in-app component as Instrument Sans text for accessibility and localization. Do not replace the in-app component in this proposal.
2. **Favicon SVG is a 32×32 icon carrying the full mark (Midnight Navy background, `#51A4FB` layer strokes, `#36C7B7` check) and may lose detail at very small render sizes (audit §7, `public/favicon.svg:1-16`).** *Proposed improvement:* validate legibility at 16/32/48 px and provide a simplified icon-only SVG variant if small-size rendering blurs the stacked layers. Reuse the same geometry; simplify only if a rendering defect is confirmed.
3. **No documented monochrome/one-color logo variant (audit §7 lists only the current assets).** *Proposed improvement:* define an approved one-color (currentColor) variant for constrained monochrome contexts (receipts/embeds), derived from the same mark with the teal accent set to currentColor. Use only when color is technically unavailable.
4. **Site/app asset parity is manually copy-based (audit §7, `BrandAssetsTest` pins byte identity).** *Proposed improvement:* keep the guard test; document the copy rule in contributor guidance (already settled in `.ai/rules/branding.md`). No build-time duplication magic.

## 3. Color system

### Evaluation of the existing palette (audit §1, §3)

**What is used (evidence):** The app defines a CSS-first Tailwind v4 `@theme` in `resources/css/app.css` (audit §1): `--font-sans` (Instrument Sans), `--color-accent`/`--color-accent-*` (zinc scale), brand tokens `--color-midnight-navy: #14243a`, `--color-access-blue: #2563eb`, `--color-sky-blue: #51a4fb`, `--color-recovery-teal: #10796b` (light/default; dark remap `#36c7b7`), `--color-cloud-gray: #f4f7fb`, `--color-slate: #1e293b`, `--color-muted-slate: #64748b`, `--color-mist: #dce4ee`. Dark remapping in `@layer theme .dark` sets `--color-access-blue: #60a5fa` and `--color-recovery-teal: #36c7b7` (6.1:1 on Midnight Navy `#14243A`) and remaps slate/muted-slate for dark surfaces (audit §1, §3). Flux components supply the neutral zinc scale used by `--color-accent-*`.

**What works:**
- Access Blue is the interactive accent with an explicit dark pair (`#2563EB` / `#60A5FA`) and is pinned by `tests/Feature/BrandAssetsTest.php` (audit §4). This matches the settled rule.
- Teal is isolated to decorative/verified use (logo, verified status semantics) and not used as an interactive accent (audit §4, `.ai/rules/branding.md`).
- Neutral slate/mist/cloud tokens give a coherent light foundation; dark remap exists.
- Focus treatment uses `ring-accent` (audit §3), consistent and visible.

**What is accidental / defective (recorded as proposed exceptions, not redesign):**
- **Teal contrast on white is a real defect.** `#36C7B7` (Recovery Teal) as text on white is below AA for normal text (used as decorative/status accent today; audit §3 notes `verify-email` uses `text-recovery-teal` as a one-off status color). *Exception/proposal:* never use Recovery Teal as normal-size text on white/cloud; use it as icon/badge-fill with dark text or as a large/graphic accent only, and use Midnight Navy/Slate text for readable verified labels. For text-on-light verified emphasis, use a darker teal text token (`#10796B`, already the "teal decorative" value noted in branding rules) only where contrast passes, paired with a visible label/icon.
- **Dark token remap is partial.** Only some tokens are remapped in `.dark` (access-blue, recovery-teal, slate, slate-muted, mist, cloud) (audit §1). The zinc accent scale is not explicitly remapped in the theme block (Flux/Tailwind handles zinc in dark mode), but semantic/status surfaces need explicit dark guidance below.
- **One-off status color usage.** `verify-email` uses `text-recovery-teal` for a status message (audit §3 eliminate). *Exception/proposal:* route status/success messaging through the semantic "success/verified" pattern (icon + label + accessible text color), not ad-hoc teal text.
- **Export/report HTML uses detached local CSS variables (`--report-blue-*`)** instead of app tokens (audit §3 eliminate). *Exception/proposal:* when report styling is next touched, align it to the same brand tokens or document an intentional print-only palette.

### Complete color system

Each color lists light and dark values (dark variant always paired), purpose, and a contrast note for text-on-background pairs. Contrast notes are design constraints to enforce in implementation (WCAG AA: 4.5:1 normal text, 3:1 large text/UI components).

#### Core / brand / interactive

| Role | Light | Dark (paired) | Purpose / rationale | Contrast note (text-on-background) |
|---|---|---|---|---|
| Primary interactive (Access Blue) | `#2563EB` | `#60A5FA` | Links, primary actions, focus-relevant interactive accents. The only interactive accent (settled). | `#2563EB` on white `#FFFFFF` ≈ 4.56:1 (AA normal). `#60A5FA` on Midnight Navy `#14243A` ≈ 5.6:1 (AA). Use white text on `#2563EB` fills (≈4.56:1); use Midnight Navy `#14243A` text on `#60A5FA` fills in dark contexts where fill is used. |
| Interactive hover/active (blue) | `#1D4ED8` (blue-700) | `#93C5FD` (blue-300) | Hover/active feedback for interactive blue elements while keeping blue as the only interactive hue. | `#1D4ED8` on white ≈ 6.7:1 (AA). `#93C5FD` on `#14243A` ≈ 8.6:1 (AA). |
| Focus ring | `#2563EB` (Access Blue) | `#60A5FA` | Visible keyboard focus; aligns with existing `ring-accent` treatment (audit §3). | Focus indicator must have ≥3:1 against adjacent surface in both light and dark modes (blue on cloud/white and on midnight navy meets this). |
| Brand decorative / verified accent (Recovery Teal) | `#36C7B7` (graphic/accent), `#10796B` (dark-teal text only where needed) | `#36C7B7` (graphic/accent, dark remap) | Brand mark accent and verified/success semantics. Decorative only; never interactive (settled). | **Do not use `#36C7B7` as normal text on white/cloud.** Use as icon/badge accent with Slate/Midnight text labels. `#10796B` on white ≈ 4.5:1 (AA normal) for small text use only when a teal text token is unavoidable; prefer neutral text + teal icon. Dark `#36C7B7` is a graphic/accent on Midnight Navy (≈6.1:1), not small body text. |
| Brand foundation (Midnight Navy) | `#14243A` | `#14243A` (base) / `#0F1C2E` (deeper) | Deep brand surface, dark-mode base, favicon background. | White `#FFFFFF` on `#14243A` ≈ 14.7:1 (AAA). Cloud `#F4F7FB` on `#14243A` ≈ 13.6:1 (AAA). |

#### Surfaces

| Role | Light | Dark (paired) | Purpose / rationale | Contrast note |
|---|---|---|---|---|
| Application background | `#F4F7FB` (Cloud) | `#0F1C2E` | Primary app/page background; calm, low-glare canvas. | Primary text (`#1E293B`) on Cloud ≈ 12.6:1. Light text (`#E6EDF5`) on `#0F1C2E` ≈ 12.8:1. |
| Secondary background | `#FFFFFF` | `#14243A` (Midnight Navy) | Panels/sections that sit on the app background; sidebar/cards on light. | `#1E293B` on white ≈ 15.4:1. `#E6EDF5` on `#14243A` ≈ 11.8:1. |
| Elevated surface | `#FFFFFF` (with border/shadow) | `#1A2C42` | Cards, modals, dropdowns, table containers (`x-stat-card` / `x-recovery-score-card` idiom). | Same text rules as secondary background; keep border separation ≥3:1 against adjacent surface. |
| Subtle/sunken surface | `#EEF2F7` | `#132033` | Table headers, inset areas, muted blocks. | Muted text must still meet 4.5:1 on this surface (use secondary/muted text tokens below). |

#### Text

| Role | Light | Dark (paired) | Purpose / rationale | Contrast note |
|---|---|---|---|---|
| Primary text | `#1E293B` (Slate) | `#E6EDF5` | Body text, headings, primary values. | On Cloud: `#1E293B` ≈ 12.6:1. On dark app bg `#0F1C2E`: `#E6EDF5` ≈ 12.8:1. |
| Secondary text | `#475569` | `#B6C3D6` | Supporting labels, metadata, secondary descriptions. | On white: `#475569` ≈ 7.6:1. On `#14243A`: `#B6C3D6` ≈ 8.0:1. |
| Muted text | `#64748B` (Muted Slate) | `#93A4BA` | Hints, placeholders, empty-state helper copy (not the only carrier of meaning). | On white: `#64748B` ≈ 4.76:1 (AA normal, borderline—use for secondary/muted only). On `#14243A`: `#93A4BA` ≈ 5.6:1. Do not use muted text for critical status. |

#### Borders / separators

| Role | Light | Dark (paired) | Purpose / rationale | Contrast note |
|---|---|---|---|---|
| Border / separator | `#DCE4EE` (Mist) | `#2A3B52` | Dividers, card/table outlines, input borders. | Non-text UI boundary; maintain ≥3:1 against adjacent surfaces where border conveys structure. |
| Strong border | `#CBD5E1` | `#3A4F6A` | Emphasized boundaries, table/action containers. | ≥3:1 against surface. |

#### Semantic state colors (non-domain)

| Role | Light | Dark (paired) | Purpose / rationale | Contrast note |
|---|---|---|---|---|
| Success / verified | `#10796B` (text/icon), `#36C7B7` (graphic/badge accent) | `#5FD6C7` (text/icon), `#36C7B7` (graphic) | Verified/healthy/success states; aligns with Recovery Teal brand meaning. | Use `#10796B` on white for text (≈4.5:1). Never use pale teal as small text on white. Badge fills should carry dark text. |
| Warning | `#B45309` (text/icon), `#F59E0B` (graphic/badge accent) | `#FBBF24` (text/icon/graphic) | Needs attention/review; caution. | `#B45309` on white ≈ 5.0:1. `#FBBF24` on `#14243A` ≈ 9.0:1. Avoid yellow text on white. |
| Danger / critical | `#DC2626` (text/icon), `#EF4444` (graphic) | `#F87171` (text/icon/graphic) | Destructive/failed/blocked-critical states. | `#DC2626` on white ≈ 4.6:1. `#F87171` on `#14243A` ≈ 5.7:1. |
| Information | `#2563EB` (text/icon) | `#60A5FA` (text/icon) | Neutral informational emphasis; reuses Access Blue value but only for informational/non-CTA emphasis when clearly not an interactive affordance. Prefer neutral text + icon; do not create a second interactive-looking blue. | Same contrast as primary interactive. |

### Semantic product-state colors (domain)

Rules (settled, restated): status never relies on color alone — every semantic color pairs with a label and an icon. `data_nature` and `tier` are separate concepts; they never share one color mapping and never share a single "UNKNOWN" value/label. Confidence is display-only metadata.

#### `tier` (confidence / evidence axis) — `data_nature` is separate

| tier value | Light color | Dark (paired) | Label / icon (required with color) | Rationale / contrast note |
|---|---|---|---|---|
| EXPLICIT | `#10796B` (teal text/icon accent) | `#5FD6C7` | Label: `Explicit`; icon: check-badge/shield-check style. | Settled, operator-confirmed. Teal = verified/settled (grounded in §1 "Confidence" and this section's teal semantics; see `.ai/rules/branding.md`). Text on white ≈4.5:1; dark text on light teal badge fill. |
| CONFIDENT | `#2563EB` (blue) | `#60A5FA` | Label: `Confident`; icon: information/check-circle style (non-interactive). | High confidence, still evidence-based. Blue reads as strong/trustworthy; not an interactive CTA. Contrast as primary blue. |
| LIKELY | `#B45309` (amber) | `#FBBF24` | Label: `Likely`; icon: question/attention style. | Heuristic; needs confirmation click (audit §6.3). Amber signals review. |
| UNKNOWN | `#DC2626` (red) | `#F87171` | Label: `Unknown`; icon: exclamation-triangle style. | Needs human decision; blocks plan finalization (audit §6.5). Red signals blocking. Never used for `data_nature`. |

#### `data_nature` (what the data is) — `tier` is separate

| data_nature value | Light color | Dark (paired) | Label / icon (required with color) | Rationale / contrast note |
|---|---|---|---|---|
| PERSISTENT | `#166534` (green-800 text/icon) / `#22C55E` graphic accent | `#86EFAC` | Label: `Persistent`; icon: archive/database style. | Valuable data to keep; calm "safe/keep" signal distinct from blue interactive and teal verified. Text `#166534` on white ≈7.1:1. |
| REGENERATABLE | `#B45309` (amber) | `#FBBF24` | Label: `Regeneratable`; icon: arrow-path/refresh style. | Can be rebuilt but costs effort; included but flagged (audit §6.2/§6.5). Shares amber family with review/warning but is distinguished by label+icon and by being on the `data_nature` axis. |
| DERIVED | `#475569` (slate/zinc) | `#B6C3D6` | Label: `Derived`; icon: document-duplicate/copy style. | Disposable/low-value; low visual weight (audit §6.2). |
| NOT_BACKABLE | `#6D28D9` (violet) | `#C4B5FD` | Label: `Not backable`; icon: no-symbol style. | Explicitly not backable (distinct from unknown). Violet avoids collision with tier/danger/interactive blue. `#6D28D9` on white ≈5.7:1; `#C4B5FD` on `#14243A` ≈7.7:1. |
| UNRESOLVED | `#DC2626` (red) | `#F87171` | Label: `Unresolved`; icon: exclamation-circle style. | Needs resolution; participates in blocking semantics (audit §6.5). Distinct from tier `UNKNOWN` by axis label and icon; never share one "unknown" badge. |

#### Recovery Score bands

| Band | Light color | Dark (paired) | Label / icon (required with color) | Rationale / contrast note |
|---|---|---|---|---|
| 0–39 (low) | `#DC2626` | `#F87171` | Label: `Low` + numeric score; icon: x-circle/exclamation. | Recovery confidence is poor; immediate attention. |
| 40–69 (medium) | `#B45309` | `#FBBF24` | Label: `Medium` + numeric score; icon: exclamation-triangle. | Partial confidence; review components. |
| 70–89 (good) | `#2563EB` | `#60A5FA` | Label: `Good` + numeric score; icon: check-circle. | Solid but not fully proven; informational emphasis, not CTA. |
| 90–100 (excellent / verified-strong) | `#10796B` | `#5FD6C7` | Label: `Excellent` + numeric score; icon: shield-check. | Strong recovery evidence; uses verified/teal semantic. |

#### Backup-completed vs integrity-checked vs restore-verified (three-way distinction)

These are different checks and must never collapse into one "verified" badge/state (audit §6.8).

| State | Light color | Dark (paired) | Label / icon (required with color) | Meaning |
|---|---|---|---|---|
| Backup completed | `#2563EB` | `#60A5FA` | Label: `Backup completed`; icon: cloud-arrow-up/archive-box. | Backup ran and completed. Does **not** imply integrity or restore proof. |
| Integrity checked | `#10796B` (teal, verified semantic) | `#5FD6C7` | Label: `Integrity checked`; icon: document-check. | Dump/checksum integrity evidence exists. Does **not** imply a restore was executed. |
| Restore verified | `#166534` / verified-green + teal accent allowed as secondary | `#86EFAC` | Label: `Restore verified`; icon: shield-check/arrow-path-rounded-square. | An actual restore/boot/health verification path ran (per verification model). This is the strongest proof state. |

*Presentation rule:* show these as separate line items/components (as `x-recovery-score-card` already does) with their own labels and icons; never merge into a single green "Verified" pill.

### Color rules (restated)

- **Status never relies on color alone.** Every semantic color pairs with a label and an icon (and where relevant, helper text/reason).
- **Blue is the only interactive accent.** Access Blue `#2563EB` light / `#60A5FA` dark, always with dark-paired variants (settled).
- **Teal is decorative/verified only; never interactive.** Never use teal for links, buttons, or interactive states (settled).
- **`tier` and `data_nature` are visually distinct concepts.** Never merge them; never use one shared color or one shared "UNKNOWN" for both axes.
- **Confidence is secondary metadata.** Display it near `tier`; never style it as a control and never branch behavior on the percentage (audit §6.4).

## 4. Site homepage direction (annex)

*Direction only — no `site/` file changes. This section states how the identity extends to the VitePress landing page; implementation is a separate task.*

### Inputs reviewed

- `site/index.md`: VitePress home layout (`layout: home`), hero (`name` Storvanta, `text` "Verified recovery, not a smaller backup.", tagline, hero image `/screenshots/dashboard.png`, actions Get Started / How it works / GitHub), six feature cards (Classify before you back up; Smaller backups, automatically; Every restore is proven; Nothing gets guessed; SSH-only, no agent; Any S3-compatible destination), body sections (The problem, How it works with mermaid pipeline + six steps, Demo screenshots, Quick start, Who it is for / Not for, Honest status, CTA). Also contains TODO demo-capture warnings.
- `site/.vitepress/theme/custom.css`: sets Access Blue brand tokens (`--vp-c-brand*` `#2563EB` light / `#60A5FA` dark, identical brand-1/2/3 ladder, soft alpha) and `--vp-font-family-base: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif`.

### How the identity extends

- **Hero treatment.** Keep the calm, evidence-first hero: product name + the concrete value statement ("Verified recovery, not a smaller backup.") + the one-line mechanism tagline. The hero image remains a real product screenshot (dashboard) to reinforce transparency; no decorative illustration, no gradient hero banner, no stock photography. Primary CTA uses Access Blue (already the brand token); secondary actions remain neutral/outline links. Maintain generous vertical spacing and a readable line length.
- **The six feature cards.** Keep the six-card structure and factual copy style (each card = one concrete claim + one doc link). Visual treatment should stay flat: light surface, subtle Mist border, no oversized radius/shadow, no colored icon blobs per card. If icons are added later, use one consistent icon style (outline) and neutral/brand-consistent color (teal only as a small decorative mark where it signals "verified/proven", never as interactive link color). Card titles use Instrument Sans weight hierarchy; details stay short and scannable.
- **Typography scale.** Carry Instrument Sans through hero, section headings, body, and cards (already set in `custom.css`). Use a restrained scale: hero name/text prominent but not marketing-loud; section `##` headings clear and consistent; body at comfortable reading size/line-height; code/CLI blocks remain monospace. Avoid mixing additional display faces.
- **Color usage.** Access Blue `#2563EB` / `#60A5FA` remains the only interactive color for links, buttons, focus, and active nav states (as `custom.css` already does). Teal is reserved for verified/success meaning in diagrams or small accents only; never for links/buttons. Background stays light/cloud with Midnight Navy used for dark surfaces where appropriate; keep the flat brand ladder (no invented hover shades beyond component transitions).
- **What stays (VitePress structure).** Keep the VitePress home layout and frontmatter-driven hero/features structure; keep the existing information architecture (problem → how it works → demo → quick start → who it is for → honest status → CTA). Keep the mermaid pipeline, the six-step list, real screenshots, the quick-start code block, the honest "Early v0.1 / known limitations" status, and the GitHub/docs/roadmap CTA set. Do not add marketing sections that the product cannot substantiate.

### Annex constraints

- Direction only: this document proposes; it does not change `site/` files.
- Any future homepage implementation must preserve the settled rules in `.ai/rules/branding.md` and update brand-guard tests in the same task when a branded surface changes.
- Demo screenshot TODOs in `site/index.md` remain content gaps to resolve with real captures, not illustration substitutes.
