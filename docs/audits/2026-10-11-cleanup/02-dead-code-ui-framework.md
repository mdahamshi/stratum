## Method and searches

Scope: the UI and framework layers — `resources/views` (Blade views, partials,
anonymous components, Flux overrides, Livewire single-file pages), `routes/`,
`app/Http` (Controllers, Form Requests), `app/Jobs`, `app/Notifications`,
`app/Policies`, `app/Listeners`, `database/factories`, `database/seeders`. The
domain and service layers were audited separately (see sibling
`docs/audits/2026-10-11-cleanup/01-dead-code-domain-service.md`, "AUD-01"); no
AUD-01 finding is re-reported here.

Searches run (against `app/ resources/ routes/ config/ database/ bootstrap/`, with
`tests/` counted separately so production references can be distinguished from
test-only ones; `graphify-out/` and `vendor/` excluded as generated/third-party):

1. **View-name sweep** — every `resources/views/**/*.blade.php` path checked for a
   `view('…')`, `<x-…>`, `@include`/`@component`, `@extends`/`@layout`, or
   `<livewire:…>` reference (dotted paths resolved to their file).
2. **Layout resolution** — how the Livewire page layout is chosen
   (`vendor/livewire/livewire/config/livewire.php` `component_namespaces.layouts`
   → `resource_path('views/layouts')`, `component_layout` → `layouts::app`; no
   local `config/livewire.php` override). Confirms `layouts::app.sidebar` and
   `layouts::auth.simple`/`layouts::auth` are the live layouts.
3. **Livewire component sweep** — every `pages::*` / `layouts::*` component name in
   `routes/`, views and tests resolved to its `⚡*.blade.php` file, and every page
   file checked for a route or reference pointing at it.
4. **Route-name sweep** — every `->name('…')` and `Route::livewire`/`Route::view`
   target checked against `route('…')`, string route names and direct URLs.
5. **Method / lifecycle-hook sweep** — every public and `#[On]`-annotated method in
   each `⚡*.blade.php` checked for a call site (Blade `wire:*`, `$this->method(`,
   `#[On('…')]`, or a Livewire lifecycle name `updated<Property>`/`mount`/etc.).
6. **Unused-import sweep** — each `use` import in every `app/**` and
   `resources/views/**/*.blade.php` checked for a second occurrence of its short
   name in the same file.
7. **Job wiring sweep** — every `app/Jobs/*` class checked against `::dispatch(` /
   `dispatch(` / `dispatchSync(` and `bootstrap/app.php` `Schedule` entries.
8. **Notification wiring sweep** — every `app/Notifications/*` class checked against
   `->notify(` / `Notification::send` call sites.
9. **Listener wiring sweep** — every `app/Listeners/*` class checked against
   `Event::listen(` / `->listen(` and the auto-discovered `handle` signatures.
10. **Policy sweep** — every `Gate::policy(...)` registration and every policy
    method checked against `authorize(` / `Gate::allows|denies|authorize` / `@can`
    / `->can(` call sites in `app/` and `resources/views/`, tests counted separately.
11. **Factory sweep** — every `database/factories/*Factory` checked for a
    `::factory()` / `new XFactory` reference in `app/`, `resources/`, `database/`
    and `tests/`.
12. **Seeder sweep** — every `database/seeders/*Seeder` checked against
    `DatabaseSeeder` `call(...)` entries and `db:seed --class` usage.
13. **Flux override sweep** — every `resources/views/flux/**` override checked for
    a matching `<flux:…>` tag; SVG icons under `flux/icon/*` checked separately.
14. **Controller sweep** — `extends Controller` / `App\Http\Controllers` references
    and route-controller targets.

Findings from prior audits are referenced by ID in the final section and are **not**
re-reported as new.

---

## Findings

### ID AUD-02-01 · bucket SHOULD-FIX · category: dead-code / unreferenced view · location: resources/views/layouts/app/header.blade.php:1 · evidence: no `<x-layouts::app.header>` / `@extends('layouts.app.header')` / `view('layouts.app.header')` reference exists anywhere in `app/ resources/ tests/`; the app shell uses `x-layouts::app.sidebar` (resources/views/layouts/app.blade.php:1) and the Livewire default layout is `layouts::app` (vendor/livewire/livewire/config/livewire.php:47). The file is an alternate full-page starter-kit layout (dot-grid `<main>` + sticky header) never selected · impact: ~84 lines of dead markup; its Flux icon references (`folder-git-2`, `layout-grid`, `book-open-text`) would otherwise look like live icon usage. · proposed fix: Delete `resources/views/layouts/app/header.blade.php`. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-02 · bucket SHOULD-FIX · category: dead-code / unreferenced views · locations: resources/views/layouts/auth/card.blade.php:1, resources/views/layouts/auth/split.blade.php:1 · evidence: neither is referenced by any `<x-layouts::auth.card|split>`, `@extends`, `view('…')` or test; the auth pages use `layouts::auth.simple` / `layouts::auth` (apps' `FortifyServiceProvider::configureViews()` maps login/register/forgot/reset/verify/confirm/two-factor to `auth.*` views). `split.blade.php` is cited only as a historical coincidence in `.ai/rules/views.md:23` (str-089 Tailwind-safelist anecdote), not as a live render target · impact: Two unused alternate auth shells (~33 and ~50 lines); `split`'s `text-lg` also silently backs a Tailwind safelist rule for a class that no longer needs it. · proposed fix: Delete both layouts (and, if desired, reword the str-089 example in `.ai/rules/views.md` to a live file). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-03 · bucket SHOULD-FIX · category: dead-code / unreferenced component · location: resources/views/components/placeholder-pattern.blade.php:1 · evidence: zero references to `<x-placeholder-pattern>` (or any `placeholder-pattern` use) in `app/ resources/ tests/`; the only other hits are generated graphify artifacts (`graphify-out/graph.json`, `graphify-out/.graphify_labels.json`). It is a Laravel starter-kit decorative component (`@props(['id' => uniqid()])`) · impact: Dead anonymous component shipped in the default skeleton; no runtime impact but pure surface. · proposed fix: Delete the component. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-04 · bucket SHOULD-FIX · category: dead-code / unreferenced Flux override · location: resources/views/flux/navlist/group.blade.php:1 · evidence: no live `<flux:navlist.group>` tag exists in the repo (the only `flux:navlist` hits are the vendor package's own stub); the live navigation sidebar uses `flux:sidebar.group` (resources/views/layouts/app/sidebar.blade.php). The override is therefore never resolved · impact: A 51-line component override that shadows a Flux component nothing uses; dead weight and a maintenance trap if `<flux:navlist>` is introduced later. · proposed fix: Delete `resources/views/flux/navlist/` (or wire it to a real `<flux:navlist.group>` if navigation is intended to move to navlist). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-05 · bucket SHOULD-FIX · category: dead-code / unreferenced method · location: resources/views/pages/backups/⚡destinations.blade.php:427 · evidence: `public function driverUpdated(string $value): void { $this->driver = $value; }` has exactly one occurrence in the repo (its own declaration). It is not a Livewire hook: the driver `<flux:select>` binds `wire:model="driver"` (resources/views/pages/backups/partials/destination-form.blade.php:10), which sets `$this->driver` directly and would fire `updatedDriver`/`updated('driver')`, not `driverUpdated()`. No `$this->driverUpdated(` call site, no `#[On]`, no test reference · impact: Dead public method; also misleading because it implies a manual sync step that does not exist. · proposed fix: Delete the `driverUpdated()` method. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-06 · bucket IDEA · category: dead imports · locations: resources/views/pages/alerts/⚡index.blade.php:3 (`use App\Enums\AlertType;`), resources/views/pages/dashboard/⚡index.blade.php:3 (`use App\Enums\BackupStatus;`), resources/views/pages/dashboard/⚡index.blade.php:13 (`use Illuminate\Support\Collection;`), resources/views/pages/servers/⚡migrate.blade.php:12 (`use App\Models\BackupDestination;`), resources/views/pages/servers/⚡migrate.blade.php:17 (`use App\Models\StorageItem;`), resources/views/pages/backups/⚡destinations.blade.php:10 (`use App\Http\Requests\UpdateBackupDestinationRequest;`), resources/views/pages/backups/⚡destinations.blade.php:14 (`use App\Models\User;`) · evidence: each imported short name occurs exactly once in its file (the `use` line), verified by second-occurrence grep · impact: Noise; the stale `User` import misstates the dependency direction of a page that actually scopes everything by the authenticated user; `Collection`/`BackupStatus`/`AlertType` imports suggest helpers that are no longer used. · proposed fix: Remove the seven unused `use` statements. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-07 · bucket IDEA · category: production-unused Form Request (TEST-ONLY) · location: app/Http/Requests/UpdateBackupDestinationRequest.php:16 · evidence: the class has no production call site — its only non-declaration references are an unused `use` in the page (AUD-02-06) and `tests/Feature/Backup/BackupDestinationRequiredFieldsTest.php:72` (`(new UpdateBackupDestinationRequest)->rules()`). The edit path validates through `StoreBackupDestinationRequest` (the page imports it at resources/views/pages/backups/⚡destinations.blade.php:9 and calls the store-side rule set); `UpdateBackupDestinationRequest::rules()` merely delegates to `StoreBackupDestinationRequest::destinationRules()` · impact: Low. A redundant request class that only exists as a test entry point; a reader may assume update validation differs from create validation when it does not. · proposed fix: Either delete the class and point the test at `StoreBackupDestinationRequest::destinationRules()`, or actually route update validation through it if a distinct update rule set is intended. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-08 · bucket IDEA · category: dead-code / unused scaffolding · location: app/Http/Controllers/Controller.php:5 · evidence: the abstract base declares `namespace App\Http\Controllers` but `app/` contains no concrete controller and no `extends Controller` / `App\Http\Controllers` reference exists in `app/ routes/ bootstrap/` (routes use `Route::view` + `Route::livewire`, and Livewire pages live in `resources/views/pages/**/⚡*.blade.php`). It is the untouched Laravel skeleton base class · impact: Dead scaffolding implying an HTTP-controller layer that this app does not use; low risk, but misleading to new contributors. · proposed fix: Delete `app/Http/Controllers/Controller.php` if no controller layer is planned, or leave with a comment if kept intentionally for Laravel conventions. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-02-09 · bucket IDEA · category: latent / policy registered but never consulted in production · locations: app/Policies/{HostFact,Application,StorageItem,BackupPlanItem,Backup,Restore,Alert,VerificationRun,RecoveryScore,DiskLayoutAdvisory,UserClassificationCorrection}Policy.php · evidence: all 16 policies are registered as model → policy maps in `AppServiceProvider::boot()` (app/Providers/AppServiceProvider.php:203-218). Only five are ever consulted by production code: `ServerPolicy`, `ClassificationPolicy`, `BackupPlanPolicy`, `BackupDestinationPolicy`, `UserSshKeyPolicy` (the sole targets of `$this->authorize(...)` in `app/` and `resources/views/`, e.g. of the 11 unused ones `Server`/`Classification`/`BackupPlan`/`BackupDestination` appear at resources/views/pages/backups/⚡destinations.blade.php:179,215,257,345 and resources/views/pages/classifications/⚡index.blade.php:183). The other 11 are exercised only by `tests/Feature/Authorization/ServerOwnedModelPoliciesTest.php` via `registerAuthorizationProbe()` (tests/TestCase.php:38) and `Gate::forUser()->denies(...)`. No `Gate::allows|denies|authorize`, `@can`, or `->can(` call site in `app/ resources/views/` names those 11 models · impact: Latent, not dead — the policies are real and tested, but no production route currently gates on them, so ownership of those records is enforced only transitively (through their owning `Server`) or not at all. This is the same "registered-but-unconsulted" shape as AUD-01-02 (`BackupDestinationPolicy::viewAny`) · proposed fix: Keep the policies (they are the intended authorization surface for not-yet-built routes), but track the gap: audit which of the 11 models are reachable without a production gate before shipping any route that returns them, and reference this finding from the phase that adds those routes. · size: M · depends-on: AUD-01-02 (same class of gap) · confidence: VERIFIED

---

## Referenced prior findings (not re-reported)

- **`AuditAction` cases without business-logic call sites** — already known as `P14C-5` in `.scratch/phase-14c-findings.md:58-80`; appears on `resources/views/pages/servers/⚡migrate.blade.php:3` only inside a Blade label map. Not re-reported.
- **`SYSTEM_DISK_METHOD`, dead inverse relations, `viewAny()`** — AUD-01-01..03 (domain/service layer). Not re-reported.
- **`reason` config field** — AUD-01 referenced-prior section. Not re-reported.

---

## Bucket-count summary

**MUST-FIX: 0 · SHOULD-FIX: 5 · IDEA: 4.** No MUST-FIX findings — none of the items
here causes data loss, false recoverability, an invariant violation, a security gap,
or false assurance; every item is unused surface with no runtime impact. The five
SHOULD-FIX items are unambiguous removals: the unreferenced `layouts/app/header`
layout (AUD-02-01), the two unreferenced auth layouts (AUD-02-02), the starter-kit
`placeholder-pattern` component (AUD-02-03), the unreferenced Flux `navlist/group`
override (AUD-02-04), and the `driverUpdated()` method (AUD-02-05). The four IDEA
items need a judgement call rather than a mechanical delete: seven dead imports
(AUD-02-06); `UpdateBackupDestinationRequest`, which exists only as a test entry
point (AUD-02-07); the unused `Controller` base class (AUD-02-08); and the latent
group of 11 policies that are registered and tested but never consulted by a
production authorization call (AUD-02-09), which pairs with AUD-01-02. Every other
job, notification, listener, factory, seeder, route, route name (`well-known.passkeys`
is reachable by URL/spec), Livewire component, Flux override, icon, and Fortify auth
view checked in this sweep is actively referenced; the layouts and unreferenced views
above are the only dead files, and `driverUpdated()` plus the seven imports are the
only dead in-file symbols.
