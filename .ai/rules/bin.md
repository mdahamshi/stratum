---
paths:
  -
---

# Bin

## Supervision
Inspect the worker state via the supervisor..

## Worker model routing is free-only
`model_class:` (judgment|mechanical|docs) in prompt.md selects the route in `models.json`. The model is free-only from the project's models.json; non-free models are refused. CRASHED advances the route; substance gaps do not. Exhaustion → BLOCKED, never a paid fallback. Local llama.cpp/qwen3-8b (8192 ctx) is last resort via explicit `TASK_MODEL`.

## taskwarrior export is an array — use .[0] for a single task
`task <uuid> export` returns a single-element JSON array, so fields must be read as `.[0].tags`, `.[0].annotations`, etc. Writing `.tags` on the export output errors with `Cannot index array with string "tags"` (hit in script). `task export` (no uuid) is a multi-element array — iterate `.[]` there. `task rc.verbose=nothing rc.confirmation=off <uuid> export` is the safe form.

## Preflight diff must include untracked files (and COMMITTED/DONE ≠ no_report)
task-preflight.sh must treat UNTRACKED files as changes. `git diff <base>` (and `git diff HEAD`) only compare tracked files, so a worker that adds new files without `git add` looked like "nothing changed" → false preflight fail → spurious auto-continue (str-048). Correct check: changed = `git diff --name-only <base>` ∪ `git ls-files --others --exclude-standard`; derive code_changed from that union (new test files are code). Related: a round where the master finalized mid-run (COMMITTED/DONE) must not be classified as no_report (str-036).