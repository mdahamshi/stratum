# Stage-A Typography

This document names the type styles and where they apply. The one size/weight/line-height/
letter-spacing scale lives in `design-tokens.md` §2 (`type-<name>` and its `--text-*`,
`--font-weight-*`, `--leading-*`, `--tracking-*` properties). Nothing here restates a token
value; this file only declares the font families and maps styles to tokens and usage.

## 1. Families

- **`--font-sans` — Instrument Sans** via Bunny, primary UI face for every product and auth
  screen. Full fallback chain, identical to the existing `@theme` declaration in
  `resources/css/app.css`: `'Instrument Sans', ui-sans-serif, system-ui, sans-serif,
  'Apple Color Emoji', 'Segoe UI Emoji', 'Segoe UI Symbol', 'Noto Color Emoji'`.
  Delivery evidence: `vite.config.js` configures
  `bunny('Instrument Sans', { weights: [400, 500, 600] })`, and
  `resources/views/partials/head.blade.php` loads the built assets through `@vite` (no
  separate Google Fonts link). Settled brand rules allow 700 for wordmark/display emphasis;
  it is not a new face.
- **`--font-mono` — system mono stack** for code, terminal output, and technical values.
  Full fallback chain: `ui-monospace, 'SFMono-Regular', Menlo, Monaco, Consolas,
  'Liberation Mono', 'Courier New', monospace`. Source: the settled "system mono stack"
  decision in `docs/storvanta-site-identity.md` §4/§8 and the technical-value convention in
  `docs/ui-foundations.md`; Tailwind v4's default mono stack supplies the chain, so no mono
  webfont or dependency is added.
- No third face, no separate display font, and no docs-site font swap as a side effect.
  The sans chain and mono chain above are the complete fallback chains; keep them intact when
  tokens are emitted under `@theme`. Instrument Sans carries prose and headings, mono carries
  technical data only — never the other way around.

## 2. Hierarchy

Semantic heading levels and visual styles map to the token names from `design-tokens.md` §2.
Color references (`--color-text-primary`, `--color-text-secondary`, `--color-text-muted`) point
at `design-tokens.md` §1; no color or size value is repeated here.

| Style | Token set (from `design-tokens.md` §2) | Applies to |
|---|---|---|
| Page title / `h1` | `type-h1` | One per page, in the page header beside any primary action. |
| Section title / `h2` | `type-h2` | Major sections inside a page or settings region. |
| Card / subsection heading / `h3` | `type-h3` | Prominent card titles where density allows. |
| Compact card heading / `h4` | `type-h4` | Dense card titles and subheads — the dominant `flux:heading level="3"/"4"` idiom; use this rather than an ad-hoc size override. |
| Body | `type-body` | Default prose, descriptions, table cell text. |
| Supporting text | `type-secondary` | Helper copy, sub-values, metadata, descriptions under card titles. |
| Labels | `type-label` | Form labels, badges, short column captions, the app-version line. |
| Button | `type-button` | Flux buttons at default size and `size="sm"` row actions; `variant`/`icon=` carry action weight, never a font-size change. |

Rules: the token set supplies size, weight, line height, and tracking together — do not mix
parts of one style with another. Body and supporting text use `--color-text-primary` /
`--color-text-secondary`; muted copy uses `--color-text-muted` only for hints and
placeholders, never as the sole carrier of meaning. Headings use Instrument Sans weight from
the token; the mono face is reserved for §3. Heading markup levels follow the page structure,
while the compact card style is a visual choice from this table, not a new heading level.

## 3. Data and technical text

- **Numeric data.** Stat values use `type-numeric-data` (Instrument Sans, tabular figures
  via `font-variant-numeric: tabular-nums`) and the numeric color tokens from
  `design-tokens.md` §1. The Recovery Score display uses `type-numeric-data-display` with the
  same tabular setting so digits do not jitter as scores update. Right-align numeric columns
  in tables and keep the unit adjacent to the value; `x-stat-card` is the reference.
- **Storage sizes.** Render through `App\Support\ByteSize` (`toHuman()`), not inline
  formatting: auto-scaled B/KB/MB/GB/TB/PB with binary units, one decimal for KB and two for
  MB+ (trailing zeros stripped), `0 B` for a measured zero, and `—` reserved exclusively for
  null/unknown. Use `type-technical-value` for the value and `type-body` for its label;
  right-align size columns per `docs/ui-foundations.md`.
- **Enum labels and reason strings.** `tier`, `data_nature`, and policy labels, classification
  reason strings (`TIER via SOURCE: raw signal`), cron values, fingerprints, and version
  strings use `type-technical-value` on the mono stack with tabular figures. Keep the label
  and its color token from `design-tokens.md` §1 together — color never replaces the text
  label or its icon.
- **Code and terminal output.** Generated scripts, shell commands, logs, and diagnostics use
  `type-code` on the mono stack. Preserve whitespace (`whitespace-pre-wrap`, `break-words`, or
  `break-all` for unbroken tokens) with `min-w-0` and `max-h-* overflow-y-auto` rather than a
  page-wide `overflow-auto`; prefer wrapping over truncation and route copy affordances
  through `x-copyable-text`.
- **File paths.** Host paths, restore targets, and repository paths use
  `type-technical-value` in tables and `type-code` in blocks or log lines — always mono,
  left-aligned, never abbreviated into an ambiguous label. Long unbroken paths use
  `break-all` inside a capped, scrollable block and stay copyable; never truncate a path
  without a copy control.
- Mixed-family lines are limited to a mono value inside an Instrument Sans sentence; never
  set a whole page or table in mono.

## 4. Usage rules

- New pages use this scale and the shared components. Pick the closest named style
  (`type-h1` … `type-code`); do not invent a local size for a one-off heading or value.
- No arbitrary one-off font sizes (`text-[13px]`, `text-[11px]`, inline `style="font-size…"`,
  or page-local `<style>` blocks). If a style is missing, add it once to `design-tokens.md` §2
  and use its name here — do not duplicate it per page.
- No arbitrary weights, line heights, or tracking either: weight 700 stays reserved for the
  Recovery Score display and wordmark emphasis, and body copy never drops below the
  `type-secondary` style for meaningful text.
- Use the dark-paired color tokens from `design-tokens.md` §1 with every text style; never
  hand-pick a hex value in a Blade file. Interactive text uses `--color-interactive` /
  `--color-interactive-hover`; teal never becomes a link or button color.
- Status, `tier`, `data_nature`, and Recovery Score text always pairs its semantic color with
  a label and icon from `design-tokens.md` §1; text alone or color alone is not a state.
- Keep emotionally neutral, precise copy: no marketing display face, no oversized type, no
  animated text. The settled logo/wordmark assets and the welcome tour claim sites are not
  restyled by typography tokens.
- Verify each new screen in light and dark themes before shipping; the font stack and token
  names are shared across both.
