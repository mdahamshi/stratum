# Issue Tracker

Issues for this repo live in GitHub Issues at `https://github.com/mdahamshi/stratum/issues`
(repo `mdahamshi/stratum`).

## How to read and write issues

Use the `gh` CLI (authenticated via `gh auth login`):

- **Create:** `gh issue create --repo mdahamshi/stratum --title "..." --body "..." --label "needs-triage"`
- **List open:** `gh issue list --repo mdahamshi/stratum --state open`
- **View:** `gh issue view <number> --repo mdahamshi/stratum`
- **Comment:** `gh issue comment <number> --repo mdahamshi/stratum --body "..."`

Labels are resolved by name against the `triage-labels.md` mapping before being
passed to `--label`. The five canonical labels are `needs-triage`, `needs-info`,
`ready-for-agent`, `ready-for-human`, and `wontfix`. See `docs/agents/triage-labels.md`.

## Availability caveat (important)

When `gh` is unavailable (auth failure or network outage):

- **New tickets fall back to `.scratch/<feature>/` markdown** in this repo until
  creation succeeds against GitHub. Files follow the same shape `to-tickets` would
  generate; `triage` operates on them locally.
- When `gh` is available again, existing `.scratch/` work can be migrated once
  (not automatically).

If this file's CLI details are stale, edit here — the file is the single source of truth.