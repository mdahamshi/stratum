---
paths:
  - 'resources/views/**/*.blade.php'
---

# Views

## Blade `@switch`/`@case` compares strictly — one `@case` per value, never an array
`@case(['connecting', 'discovering'])` silently never matches. Blade compiles each `@case` to a
native `case <expr>:` against the `@switch` subject, so an array literal is compared by value and
is never equal to a string — the branch is dead. Enumerate the set with fall-through cases
(`@case('connecting')` then `@case('discovering')` on the next line, one `@break` after) or leave
the switch for `@if (in_array($value, [...], true))`. The same trap applies to int-vs-string
subjects — normalize the value before the switch.

## Clipboard copy over plain HTTP is blocked by modern browsers
`navigator.clipboard.writeText()` requires a secure context (HTTPS or localhost). Over plain HTTP non-localhost, it's undefined — and `document.execCommand('copy')` with a hidden textarea is also silently blocked in Chrome 120+. There is no JS workaround; the only fix is HTTPS or localhost. Use the Clipboard API (`navigator.clipboard.writeText`) for production/HTTPS and accept it won't work in dev over plain HTTP, or skip the copy button entirely.

## `flux:button` has no `warning` (or `success`) variant
The installed Flux button only accepts `variant="primary|filled|outline|danger|ghost|subtle"` — its internal `match` has no `warning` arm, so `variant="warning"` throws `UnhandledMatchError` and 500s the whole page on every render (str-072 burned a full gate round on 45 collateral failures from two buttons). Warning/success coloring exists on `flux:callout` and `flux:toast`, not on buttons: destructive/irreversible confirms use `variant="danger"` (the `confirmRevoke` modal pattern), page-header actions use `outline`/`primary`, and warning prose uses Tailwind classes (e.g. `text-amber-600`).

## Never interpolate Tailwind class fragments — dynamic class names are invisible to the scanner
A blade expression inside a class attribute (`text-{{ $size }}`) builds the final class at render time; the Tailwind content scanner only sees literal strings, so the rule is generated only while that exact class happens to appear *verbatim* in some other scanned view — correctness silently coupled to a coincidence of elsewhere (str-089: `text-{{ $valueSize }}` depended on `text-lg` existing in `layouts/auth/split.blade.php`). Carry literal classes instead: map the prop to full class strings in the component (`@php $sizeClass = match($size) { 'lg' => 'text-lg', '3xl' => 'text-3xl' }; @endphp`) or safelist explicitly.

## Row actions
Table row actions render through `<x-row-action>` (it supplies `size="sm" variant="outline"` and `class="row-action"`), pass an `icon` and a visible label, and forward `wire:click`/`href`/`data-test` as ordinary attributes; destructive row actions use `<x-row-action danger>`; icon-only row actions use `<x-row-action square icon="…" aria-label="…" title="…">` with an empty slot. Secondary/toolbar actions use `variant="outline"`/`"filled"` at default size; compact filter toolbars and form helpers may use size="sm"; page-header/main and modal confirms use `variant="primary"`/`"danger"` at default size. `variant="ghost"` is reserved for icon-only controls. Flux applies `color` only with `variant="primary"` (`vendor/livewire/flux/stubs/resources/views/flux/button/index.blade.php:147`), so `.row-action` and `.row-action-danger` are emitted by `<x-row-action>` and defined unlayered in `resources/css/app.css`.

## Absolute timestamps render through LocalTime
- User-facing absolute timestamps in Blade use `\App\Support\LocalTime::format(...)`.
- Storage, calculations, logs, and JSON/API payloads stay UTC.
- Relative `diffForHumans()` is timezone-agnostic and stays.
- The per-plan `schedule_timezone` is the scheduling anchor and the account timezone does not affect it.
