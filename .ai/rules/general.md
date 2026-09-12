---
paths:
  - '**'
  - .env.example
  - AGENTS.md
---

# General

## Quality-gate binaries: all three gates via herd-lite php (single-machine setup)
This is the consolidated dev machine (as of 2026-09-07); there is one canonical gate invocation for every gate. `/home/mohammad/.config/herd-lite/bin/php` (8.5.0 musl) is the ONLY binary used — it ships pdo_sqlite + pdo_pgsql + mbstring, runs pest (verified 388 passed / 1187 assertions on the current tree), pint, and phpstan (with -d memory_limit=1G to beat php.ini's 128M). `/usr/bin/php` (8.5.4) LACKS pdo_sqlite and mbstring — do NOT use it for anything test/pint related. Working commands:
- pest: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pest --compact`
- pint: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`
- phpstan: `/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse`
Verify public/build exists before pest. The OLD note (pest via /usr/bin/php, herd-lite SIGILLs on every pest run) described the previous dev machine — superseded by the consolidation.

## Shared ~/opencode orchestration: master/worker file-based protocol
This repo works via a two-role file-based flow in ~/opencode (outside the repo): a master session writes tasks/<id>/prompt.md, launches a headless worker via bin/launch-worker.sh (opencode run --dir REPO --file prompt.md, continued by session id stored in continuing.md), the worker writes report.md+continuing.md and sets status, the master reviews into gaps.md and calls launch-worker.sh <task-id> --continue. Read ~/opencode/README.md for the full protocol, state machine, and escalation rules. The .ai/rules/general.md binary note now describes THIS consolidated machine (all three gates via herd-lite php) — do not revert it to the old /usr/bin/php pest split.

## Redis + Horizon are required for job dispatch in dev
QUEUE_CONNECTION=redis with no reachable Redis throws RedisException "Connection refused" 500 on the first job dispatch (ServerDiscoveryJob, RunBackupPlanJob). Dev setup: `docker run -d --name stratum-redis -p 6379:6379 redis:alpine` plus a `php artisan horizon` terminal; scans stay CONNECTING until the worker runs. Never set QUEUE_CONNECTION=sync outside tests — the whole point is that workers do the 8+ SSH round trips, not the request cycle.

## Working process: build-order → taskwarrior → worker → tick-in-same-commit
Work is driven from docs/build-order.md via the ~/opencode master/worker protocol (source of truth: ~/opencode/README.md; entry point: AGENTS.md "Working process"). (1) Plan: pick the next build-order item; if bigger than one session, decompose into taskwarrior atomic tasks (project:stratum.<phase>, +atomic plus exactly one of +mechanical/+judgment) via the taskwarrior-atomic skill — never hand a worker a "go implement §X" task; record each task's uuid as a `task_uuid:` line in the worker's prompt.md so the str-<n> ↔ taskwarrior mapping survives a restart. (2) Execute: launch with ~/opencode/bin/launch-worker.sh <task-id>; the supervised run-worker.sh owns the run and sends one Telegram message per terminal state (REPORTED/STUCK/CRASHED/BLOCKED) — inspect with orch_status, never poll-sleep; workers read only tasks/<id>/prompt.md (+gaps.md) and never commit until gaps.md says to. (3) Close: review report.md + diff, run the three gates, tick the build-order item in the SAME commit, record the commit in ~/opencode/tasks.json, and close the atomic task with `task <uuid> done` once its stated "done when" is met (a pending atomic task blocks its depends: chain); commit only on explicit user go, never push. Master takeover only for a trivial diff / worker died on a bad spec / obvious fixture bug, and report.md must say so.

## Worker supervision lives in run-worker.sh; no watch-task.sh; free-only models
The ~/opencode master/worker pipeline is supervised end to end by run-worker.sh (launched detached by launch-worker.sh). launch-worker returns immediately and never polls; watch-task.sh was deleted. run-worker owns the opencode process group, heartbeats, captures the session id into continuing.md, detects stall (default 300s) and wall (2700s), writes STUCK/CRASHED + outcome.json, runs task-preflight.sh on REPORTED, self-heals mechanical gaps up to 2 auto-continues, and sends exactly one Telegram message per terminal state — never add a second poller/notifier. Worker models are resolved free-only from ~/opencode/models.json by the prompt's `model_class:` (judgment|mechanical|docs); CRASHED advances the route, substance gaps do not, exhaustion goes BLOCKED (never paid). Use orch_status, not watch-task.
