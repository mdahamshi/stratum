# Interface

Storvanta's top bar provides route-derived breadcrumbs, a theme control, and a user menu. This page documents each surface.

## Top bar

The top bar (`resources/views/components/top-bar.blade.php:1-47`) renders beside the full-height sidebar on desktop (RustFS-style shell, user decision 2026-11-28), holding the breadcrumbs at the bar's left edge and the bell/theme/user cluster at its right; the bar is in normal document flow (it scrolls with the page — no sticky/fixed class). It contains three main areas, left to right:

### Breadcrumbs

Route-derived breadcrumbs render at the bar's left edge (`resources/views/components/top-bar.blade.php:5-16`). The toggle itself is `lg:hidden` (mobile only) (`resources/views/components/top-bar.blade.php:2`). The `Breadcrumbs` support class (`app/Support/Breadcrumbs.php:15-81`) resolves the current route name and builds a `Collection` of `Crumb` objects from a defined spec map. Each crumb has a `label`, an optional `url`, and a `current` flag. The **last crumb always represents the current page** — its `url` is set to `null` and it receives `aria-current="page"` (`Breadcrumbs.php:67-78`).

The breadcrumb spec is defined in `Breadcrumbs.php:84-163` under `definitionsMap()`. Examples relevant to the top bar:

- `'home'` → `[{'label' => 'Home'}]`
- `'dashboard'` → `[{'label' => 'Dashboard'}]`
- `'servers.show'` → `[{'label' => 'Servers', 'route' => 'servers.index'}, {'label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']}]`
- `'alerts.index'` → `[{'label' => 'Alerts'}]`
- `'appearance.edit'` → `[{'label' => 'Settings', 'route' => 'profile.edit'}, {'label' => 'Appearance'}]`

The top bar calls `Breadcrumbs::resolve(request()->route())` (`top-bar.blade.php:5`) and renders each crumb inside a `<flux:breadcrumbs>` component (`top-bar.blade.php:8-16`). Fragments like `{server}` are resolved from the route model profile (`app/Support/Breadcrumbs.php:184-186`).

### Theme control

The top-right area of the top bar contains a theme toggle dropdown (`top-bar.blade.php:23-42`). It is implemented as a `flux:dropdown` with three store-bound menu items:

- **System** (`top-bar.blade.php:30` — `onclick="window.Flux.appearance = 'system'"`)
- **Light** (`top-bar.blade.php:34` — `onclick="window.Flux.appearance = 'light'"`)
- **Dark** (`top-bar.blade.php:38` — `onclick="window.Flux.appearance = 'dark'"`)

Each row writes the `window.Flux.appearance` store directly via a native `onclick` handler and shows a trailing check icon whose visibility is driven by CSS off the `html[data-appearance]` attribute (`top-bar.blade.php:30-40`). The theme is persisted in browser `localStorage` under the key `flux.appearance` by an inline pre-paint script in `resources/views/partials/head.blade.php:21-52` (`window.Flux.applyAppearance`); the same key is read by the Alpine `$flux.appearance` store at init. When the key is absent, the script seeds `'dark'` (`head.blade.php:47-50`), so users who have never chosen a theme get the dark default. Choosing **System** applies the OS preference for the session only — the vendor system branch removes the key (`head.blade.php:31`), so the next boot re-seeds dark. **Light** and **Dark** persist across visits.

The same control is also available in **Settings > Appearance** (`resources/views/pages/settings/⚡appearance.blade.php:54-58`), where the identical `flux:radio.group` with system/light/dark options lets the user change the preference account-wide.

### User menu

The far-right element of the top bar is the user menu (`top-bar.blade.php:45` — `<x-desktop-user-menu />`). This is a Blade component (not a Livewire component) that renders the authenticated user's avatar, name, and account actions (sign out, profile edit, etc.) and serves every breakpoint from the top bar.

## Breadcrumbs

Breadcrumbs are derived from the current route name via `Breadcrumbs::resolve()`. The last crumb in the series is always marked as current (its URL is nulled and `aria-current="page"` is set), so the user always knows their present location within the app's navigation hierarchy. See the breadcrumb spec definitions in `app/Support/Breadcrumbs.php:84-163` for the full map of route names to crumb sequences.

## Theme control

The theme selector persists the user's choice (system/light/dark) to browser `localStorage` key `flux.appearance` and defaults to **dark** when never chosen (`resources/views/partials/head.blade.php:47-50`). The same three-option radio group lives in **Settings > Appearance** for account-wide changes.

## User menu

The user menu in the top bar (`top-bar.blade.php:45`) provides account-level actions for the authenticated user, including sign out and profile navigation. It is rendered via the `<x-desktop-user-menu />` Blade component.
