---
paths:
  - '~/opencode/bin/**'
  - ~/opencode/bin/launch-worker.sh
---

# Bin

## watch-task.sh for instant worker status
Use ~/opencode/bin/watch-task.sh <task-id> (inotify-tools) for instant worker completion/exit awareness: it fires on status close_write when the worker flips to REPORTED/COMMITTED/DONE, tails report.md, Telegram-notifies, and a 30s companion poller flags a worker that died without REPORTED. Start via: setsid nohup ~/opencode/bin/watch-task.sh <id> > tasks/<id>/watch.log 2>&1 &. Do not poll-then-sleep in loops for this — inotify makes it instant.

## Worker model default: never local qwen3-8b except truly tiny tasks
launch-worker.sh defaults to opencode/nemotron-3-ultra-free (free cloud, good at code). The local llama.cpp/qwen3-8b has an 8192-token context and killed worker str-029 with an un-catchable context overflow; it is a last resort for very small mechanical tasks only and must be picked explicitly via TASK_MODEL. Route any task with judgment/multiple files to a cloud model.
