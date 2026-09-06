---
paths:
  - 'resources/views/**/*.blade.php'
---

# Views

## Clipboard copy must not rely solely on navigator.clipboard
navigator.clipboard is undefined in insecure contexts (plain HTTP non-localhost). Always use a fallback: try navigator.clipboard.writeText() first, then fall back to a hidden readonly textarea + document.execCommand('copy'). Use a @script or inline helper (e.g. window.copyText) to avoid repeating the pattern in x-on:click. This bug shipped in the SSH keys page, confirmed via Alpine "Cannot read properties of undefined (reading 'writeText')" in browser logs.
