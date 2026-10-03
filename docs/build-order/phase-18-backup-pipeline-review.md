# Phase 18 — Full backup-pipeline review (design / bugs / gaps / holes) + end-to-end verification

Out-of-band review phase (2026-10-03), user-approved in chat. Produces **one written
report** (`docs/reviews/backup-pipeline-review-2026-10-03.md`) and **end-to-end tests**
(`tests/Feature/E2E/`). Changes **no application code** — findings are documented and
proven by tests, never fixed in this phase. Remediation is a separate, later phase.

The full mission brief (scope boundary, required reading, 20 scenarios, report format,
verification block) is reproduced in each task's `prompt.md`; taskwarrior annotations
carry the per-task contract.

## Checklist

- [ ] Backup pipeline review Part A — prior-finding reconciliation + seam hunt; draft report sections 1–4, 7–10 (p18a, task 4)
- [ ] Tier A e2e scenario suite — realistic-wire canned ServerExecutor + scenarios 1–20 (p18b, task 5)
- [ ] Tier B live docker run (or documented runbook) + report assembly + verification block (p18c, task 6)

## Task registry

| Tag | taskwarrior uuid | depends on |
|---|---|---|
| p18a | `6cdd5f97-ad72-48fd-8244-d4c5ac4198d5` | — |
| p18b | `9aa42822-2a9a-43b9-84b4-980d81f135c8` | p18a |
| p18c | `69b4c6de-499a-4eba-91b9-da9d6b3318f3` | p18b |

## Deliberately out of scope (per mission)

- Fixing any finding, however small — remediation is a separate session/phase.
- Creating taskwarrior remediation tasks or editing other build-order phase files.
- Editing frozen docs (`docs/architecture.md`, `CONTEXT.md`, `docs/adr/`) — a finding
  that needs a spec/ADR change is stated in the report and stops there.
- Tier B results may never be fabricated: Docker unusable ⇒ runbook only.
