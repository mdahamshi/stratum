---
paths:
  - 'tests/Support/E2E/**'
---

# E2 E

## Live docker proof: scratch dirs outside the worktree, under /tmp
When a worker's live-proof or adversarial probe needs docker (scratch restic repos, payload trees), the scratch dir lives OUTSIDE the repo worktree under /tmp (e.g. /tmp/restic-proof): docker-created bind-mount files are root-owned with restrictive modes, and in-tree scratch dirs crash Foreman's git add with Permission denied (task-135 run 1, 2026-10-14). Keep probe commands pipe-free (no `| tail`/`| grep`); redirect output to files and read them. Clean the scratch dir with sudo between probes.
