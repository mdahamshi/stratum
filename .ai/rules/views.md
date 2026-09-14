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
