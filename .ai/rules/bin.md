---
paths:
  - '~/opencode/bin/**'
---

# Bin

## watch-task.sh for instant worker status
Use ~/opencode/bin/watch-task.sh <task-id> (inotify-tools) for instant worker completion/exit awareness: it fires on status close_write when the worker flips to REPORTED/COMMITTED/DONE, tails report.md, Telegram-notifies, and a 30s companion poller flags a worker that died without REPORTED. Start via: setsid nohup ~/opencode/bin/watch-task.sh <id> > tasks/<id>/watch.log 2>&1 &. Do not poll-then-sleep in loops for this — inotify makes it instant.
