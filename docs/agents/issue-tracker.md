# Issue Tracker

Issues for this repo live in the self-hosted **Gitea** instance at `https://git.l`, owner/repo `mdahamshi/stratum` (SSH: `git@git.l:mdahamshi/stratum.git`).

## How to read and write issues

- **Create / list / update** via the Gitea REST API using an access token:
  - Create: `POST https://git.l/api/v1/repos/mdahamshi/stratum/issues`
    with header `Authorization: token <TOKEN>` and JSON body `{"title": "...", "body": "...", "labels": [<label-id>]}`.
  - List open: `GET https://git.l/api/v1/repos/mdahamshi/stratum/issues?state=open`
  - Update (state/labels): `PATCH .../issues/<number>` with `{"state": "closed"}` or `{"labels": [...]}`.
- **Or use the `tea` CLI** once installed and logged in:
  `tea login add --url https://git.l --token <TOKEN>` then `tea issue create`, `tea issue ls`, etc.
- **Labels** are resolved by name against the `triage-labels.md` mapping before being sent to the API.

## Availability caveat (important)

git.l's HTTP/API is currently returning `503 no available server` (SSH still reaches the git
daemon). While the API is down:

- **New tickets fall back to `.scratch/<feature>/` markdown** in this repo until creation
  succeeds against the Gitea API. Files follow the same shape `to-tickets` would generate;
  `triage` operates on them locally.
- When the API comes back, existing `.scratch/` work can be migrated once (not automatically).

If this paragraph's token/CLI details are stale, edit here — the file is the single source of truth.