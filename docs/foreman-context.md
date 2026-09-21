# Foreman context — stratum

How the foreman pipeline (planner + workers) drives THIS repo. Two audiences; the
planner reads the whole file, workers receive the worker section injected into their
bootstrap (missing file = generic bootstrap).

## Planner section

### Frozen docs (escalate, never edit without the user)

- `docs/architecture.md` — system architecture
- `CONTEXT.md` — domain model + glossary
- `docs/adr/` — architecture decision records
- A change touching any of these, or the domain model they describe, is an escalation:
  stop and ask the user; never invent or re-litigate a decision.

### Explicitly don't build (user-owned scope)

Go agent, RBAC, K8s, Proxmox API integration. A request from this list is an
escalation, not a planning decision.

### laravel-boost tool denials (why)

planner.md denies every `laravel-boost_*` tool: their output is session-heavy and
planning-irrelevant (app info, logs, DB schema are worker-round evidence, read via
task artifacts). Do not re-enable for planning sessions.

### Quality gates (what the deck runs)

`.foreman/gates.sh` (deck, P2.2): `pint` (style, --format agent), `phpstan`
(memory_limit=1G), `pest` (--compact). gates.json carries those three names. A full
scope=full run is the only REPORTED evidence; targeted runs are DEBUG-only.

### Build-order narrative

`docs/build-order/` is the roadmap; phase close ticks items + the index. Completed
phases are frozen narrative — edit only at close (the pipeline tooling does it).

## Worker section (injected into the worker bootstrap)

- **pest/PHPUnit `--filter` is a SINGLE regex.** Chaining multiple `--filter` flags
  silently runs only a subset and the JSON still reports green (str-076: intended 7,
  ran 1). Use alternation `--filter='A|B|C'`, or run the whole file(s). When a prompt
  names an expected test count, reconcile the run's reported count — a green line for
  the wrong number is not green.
- **Top-level functions in Pest test files are global to the process.** Before
  declaring a helper (e.g. `createUserWithKey()`), grep sibling test files for an
  existing declaration and reuse it — a redeclaration is a PHP fatal at suite load
  (str-076). A task spanning two+ test files carries this warning in its annotations.
- **Direct pest/phpstan invocations go through the memory+timeout wrapper:**
  `timeout 100 php -d memory_limit=1G ./vendor/bin/pest --filter=<Name>` — the suite
  (even some single page tests) exceeds the CLI's 128M default, and a crash there is
  a memory artifact of the invocation, not the code (str-090's fake 128M crash).
- **Full gates run ~230s.** Launch `bin/gates.sh <task>` detached, poll ONLY
  `rounds/<n>/gates.json` until status done — never /proc, never a parallel suite
  run, never a report written while gates are still running.
- **Targeted gates are DEBUG-only:** `bin/gates.sh --target <task>` runs pint/phpstan
  full + pest only on modified test files → gates.target.json. Never REPORTED
  evidence (str-077). Iterating a red suite: use it to avoid burning the full ~230s
  per iteration; the REPORTED gate evidence must be a full run.
- **laravel/pao (⚡ agent-optimized output) is forced ON** for every gate run
  (PAO_FORCE=1): gates.json/<gate>.log are machine-checked evidence in the uniform
  JSON shape. A gate that exits nonzero with an EMPTY log is retried once with
  PAO_DISABLE=1 by the runner (pao's shutdown handler dropped the evidence) — the
  retry's exit code is the verdict.
