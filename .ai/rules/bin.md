---
paths:
  - '~/opencode/bin/**'
  - ~/opencode/bin/launch-worker.sh
---

# Bin

## Supervision lives in run-worker.sh (no watch-task.sh)
`launch-worker.sh` only prepares a round and detaches `run-worker.sh`; it does not poll. `run-worker.sh` runs `opencode run` in its own process group, heartbeats, captures the session id into `continuing.md`, detects stall (no `run.log` growth for 300s) / wall (2700s), writes `STUCK`/`CRASHED` + `outcome.json`, runs `task-preflight.sh` on REPORTED, self-heals mechanical gaps up to 2 auto-continues, and sends exactly one Telegram message per terminal state. There is no `watch-task.sh` anymore — use `orch_status` to inspect (run id, heartbeat age, pid alive, round, model). Never re-introduce a second poller/notifier (it duplicates messages).

## Worker model routing is free-only via models.json
`model_class:` (judgment|mechanical|docs) in prompt.md selects the route in `~/opencode/models.json`; `launch-worker.sh` filters to `*-free`/`:free`/`/free` and refuses to run a non-free model. CRASHED advances the route; substance gaps do not. Exhaustion → BLOCKED, never a paid fallback. Local llama.cpp/qwen3-8b (8192 ctx, killed worker str-029) is last resort via explicit `TASK_MODEL`.

## taskwarrior export is an array — use .[0] for a single task
`task <uuid> export` returns a single-element JSON array, so fields must be read as `.[0].tags`, `.[0].annotations`, etc. Writing `.tags` on the export output errors with `Cannot index array with string "tags"` (hit in close-task.sh). `task export` (no uuid) is a multi-element array — iterate `.[]` there. `task rc.verbose=nothing rc.confirmation=off <uuid> export` is the safe form.

## Preflight diff must include untracked files (and COMMITTED/DONE ≠ no_report)
task-preflight.sh must treat UNTRACKED files as changes. `git diff <base>` (and `git diff HEAD`) only compare tracked files, so a worker that adds new files without `git add` looked like "nothing changed" → false preflight fail → spurious auto-continue (str-048). Correct check: changed = `git diff --name-only <base>` ∪ `git ls-files --others --exclude-standard`; derive code_changed from that union (new test files are code). Related: a round where the master finalized mid-run (COMMITTED/DONE) must not be classified as no_report (str-036) — run-worker treats COMMITTED/DONE at child exit as already-finalized.
