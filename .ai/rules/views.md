---
paths:
  - 'resources/views/**/*.blade.php'
---

# Views

## Clipboard copy over plain HTTP is blocked by modern browsers
`navigator.clipboard.writeText()` requires a secure context (HTTPS or localhost). Over plain HTTP non-localhost, it's undefined — and `document.execCommand('copy')` with a hidden textarea is also silently blocked in Chrome 120+. There is no JS workaround; the only fix is HTTPS or localhost. Use the Clipboard API (`navigator.clipboard.writeText`) for production/HTTPS and accept it won't work in dev over plain HTTP, or skip the copy button entirely.
