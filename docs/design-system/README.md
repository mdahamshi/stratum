# Storvanta Design System (Stage-A Closing Index)

## 1. What this is

This directory is the single standard for Storvanta UI work. It is a Stage-A proposal that
systematizes the settled brand decisions and the conventions the audit found already in use,
so every later screen is built from one vocabulary instead of per-page invention. It is the
reference for app, auth, and docs-surface UI decisions once approved; the frozen spec docs in
`docs/` are summarized or linked here, never copied.

Status: **Stage A is a proposal pending user approval** — these documents propose; they do
not change `resources/**`, `site/**`, brand assets, or behavior. **Stage B implementation has
not started.** The order in section 3 is proposed sequencing, not committed work, and the
showcase/site builds there are explicitly post-approval.

## 2. Document index

- `audit-findings.md` — Factual Stage-A audit: stack/styling mechanism, page inventory, RETAIN/ELIMINATE conventions, branding rules with pinned tests, and doc verification. Read first, before any other doc, when you need evidence of what exists today or why a rule exists.
- `brand-identity.md` — Settled brand identity, logo/favicon rules, complete light/dark color system, domain-state and Recovery Score colors, plus the site homepage direction annex. Read before any UI color, brand-mark, status, copy, or homepage decision.
- `design-tokens.md` — The one token source: color, typography scale, spacing, shape/depth, layout, motion, and the `resources/css/app.css` implementation surface. Read whenever you add or change a value, and before hand-picking any color or size.
- `typography.md` — Font families, hierarchy, data/technical text, and usage rules that reference token names without redefining them. Read when writing headings, labels, numeric values, paths, code, or terminal output.
- `components.md` — Component catalog (navigation, actions, forms, information, feedback, technical content, Storvanta-specific displays) with use/avoid rules and Flux mapping. Read when choosing or building a control, badge, table, modal, or domain display.
- `layouts.md` — Application shell, page-header composition, and page-structure patterns with responsive rules. Read when laying out a page or changing sidebar, top bar, breadcrumb, or grid behavior.
- `interaction-patterns.md` — Interaction state matrix, destructive actions, long-running operations, keyboard/assistive access, and status communication. Read before adding any interactive state, confirmation, poll/progress region, or status badge.
- `page-guidelines.md` — Per-area guidance (dashboard, servers, classifications, plans, backups, restore, verification, metrics, alerts, activity, settings, auth/onboarding) tying structure, components, and domain semantics together. Read when working on a specific page area.

## 3. Stage B implementation order (proposed)

The sequence follows the page inventory in `audit-findings.md` §2, moving from shared shell
to individual areas. Each step lands behavior and its claim-site updates in the same task.

1. Application shell — tokenize `resources/css/app.css` from `design-tokens.md`, then apply the shell, sidebar, top-bar, breadcrumb, and page-header standards from `layouts.md` and `components.md` to `x-layouts::app.sidebar`, `top-bar`, and `Breadcrumbs`. This is the prerequisite for every later page.
2. Dashboard — stat grid, coverage/savings cards, shared empty state for "No classifications yet", and label+icon status badges per `page-guidelines.md`.
3. Server management — servers index, create, edit, and migrate: unify row actions on `x-row-action`, standardize form widths/spacing and `data-test` hooks, and use the operational-workflow pattern for migrate.
4. Server detail — break the monolithic `servers/⚡show` into section components while keeping one header and a sectioned body; replace bespoke table/script markup with `x-table-scroll` and `x-code-block`.
5. Discovery/classification — per-server classifications and the cross-server overview: separate `x-tier-badge`/`x-nature-badge` axes, display-only confidence, explicit UNKNOWN/UNRESOLVED blocking, and reason strings in technical text.
6. Backup planning — plan index and per-server manifest: policy outcomes (INCLUDE/EXCLUDE/REVIEW/ASK) with reasons, an unmistakable blocking-ASK callout for UNKNOWN/UNRESOLVED, and clear finalize/run actions with loading and disabled states.
7. Backup operations — destinations, backup runs, activity, alerts, and metrics: shared in-flight/progress surfaces with `wire:poll.3s`, connection-test feedback, and three distinct check states (backup completed / integrity checked / restore verified).
8. Recovery/verification — verification run detail and report: bind `x-recovery-score-card` bands and check states to semantic tokens, show the component breakdown as evidence, and tokenize the restore wizard stepper with its never-in-place safety callout.
9. Settings — secondary nav and sectioned forms for profile, appearance, security, SSH keys, and audit log; treat "Replay welcome tour" as an explicit action, not a navlist item that mimics navigation.
10. Remaining pages — auth and onboarding tour, recovery-kit/export HTML, and any residual pages: apply the shared form, status, and print/export rules; keep the welcome-tour claim site and its five links passing in the same task.
11. Internal design-system showcase page — post-approval, separate work (user decision 2026-12-19): a page that demonstrates the reusable components, tokens, layouts, and interaction states once Stage B primitives exist.
12. Site homepage build — post-approval, separate work (user decision 2026-12-19): implement the homepage direction annexed in `brand-identity.md` using the settled VitePress structure and brand rules, not as part of the app-shell rollout.

## 4. Risks and compatibility

- **Flux component base.** `livewire/flux` remains the primitive layer; extend it with tokens and the shared Blade wrappers. Only `resources/views/flux/icon/*` overrides exist today. Do not introduce a competing component library, a custom JS build step, or a replacement for Flux sidebar/table/modal/form primitives.
- **Pest-pinned brand idioms.** `tests/Feature/BrandAssetsTest.php` pins the logo mark, favicon contents, Access Blue accent tokens with a dark foreground pair, and byte-identical `site/public` assets; peers (`Layout/SidebarTest`, `Layout/TopBarTest`, dashboard/servers/SSH-key/destinations row-action tests, and `Onboarding/WelcomeTourLinksTest`) pin shell and action idioms. A change to a branded surface updates its guard in the same task; never weaken a guard to get green.
- **Site and welcome-tour claim sites.** `site/` is a claim site: a UI change the site documents — flow, button, default, schedule, queue, or new user-visible feature — updates that site page in the same task, with file:line evidence in code. The in-app welcome tour is a claim site too: its five slides and docs links are pinned by `WelcomeTourLinksTest`, so a renamed page, section name, default, or docs path requires the slide to be updated in the same task.
- **Dark-mode pairing.** Every interactive value pairs a light and dark token (`#2563EB` / `#60A5FA`, dark always paired). No dark-unaware color, no teal interactive state, and no status conveyed by color alone — label and icon are mandatory.
- **No new dependencies.** Tailwind CSS v4 is CSS-first (`@theme`, no `tailwind.config.*`), fonts come through Vite/Bunny, and Flux is already installed. Stage B adds no package, no second theme layer, no JS-injected palette, and no external rules repo.
- **One token source.** `design-tokens.md` is the single source of truth; semantic aliases live only in `resources/css/app.css`, with dark remaps beside the existing brand tokens. No value is duplicated in Blade, a standalone config, or a second app token system (the `site/` VitePress theme is a separate surface, and report/export HTML keeps its documented print-only exception).

## 5. Future development rules

- Read this index and the relevant sibling doc before any UI work; do not start from a blank page.
- Use shared components from `components.md` and centralized tokens from `design-tokens.md` — no page-local CSS variables, hex values, or one-off font sizes.
- Follow the established layouts, typography, interaction, and responsive standards in `layouts.md`, `typography.md`, and `interaction-patterns.md`: the page-header composition, grid/table-scroll/empty-state contracts, visible focus, reduced motion, and label+icon status.
- When adding a reusable component, update the internal design-system showcase page so the new primitive is demonstrated.
- When changing an established convention, update the relevant doc here in the same task so the standard and the code never drift.
- Every new page should feel like the same application: same shell, header, actions, badges, density, and dark-mode behavior as its peers.
