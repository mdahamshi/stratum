# Running the quality gates

Storvanta runs three code gates on every task — Pint, PHPStan (Larastan), and Pest — plus
a documentation build gate. Every invocation lives in `.foreman/gates.json`, and
`.ai/rules/general.md` pins which PHP binary may run them.

## The gates

### Pint — PHP style (`pint` in `.foreman/gates.json`)

Command (`.foreman/gates.json:6`):

```
/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/pint --format agent
```

The standing rule is "fix, don't just report" (`.ai/rules/general.md:22`), run with the
`--format agent` reporter the gate expects.

### PHPStan — static analysis (`phpstan` in `.foreman/gates.json`)

Command (`.foreman/gates.json:7`):

```
/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse --memory-limit=1G
```

The `-d memory_limit=1G` is mandatory: the php.ini default of 128M crashes the analysis
(`.ai/rules/general.md:24`).

### Pest — test suite (`pest` in `.foreman/gates.json`)

Command (`.foreman/gates.json:8`):

```
bin/ci/test-postgres.sh --parallel --processes=8 --compact
```

The runner boots a throwaway `postgres:16-alpine` container, exports the 5433 gate DB
vars, and runs the suite on Postgres (`.ai/rules/general.md:12, 93`). `phpunit.xml` pins
1 ms poll intervals, `BCRYPT_ROUNDS=4`, array cache/session/mail, and a sync queue
(`.ai/rules/general.md:95`).

Measured wall-clock at the 2026-09-07 consolidation (task-364/365, `.ai/rules/general.md:94-95`):

- serial: 257.9 s (task-364 proof)
- parallel/8: 140.5 s (task-364)
- parallel/8 after the DUMPS outlier fix: 36.9 s (task-365 accept)

At the 2026-09-07 consolidation the suite measured 388 tests / 1187 assertions
(`.ai/rules/general.md:12`). The suite has grown since — current counts ride the gate output
(3991 tests on the latest runs).

### Documentation build (`docs_build` in `.foreman/gates.json`)

Command (`.foreman/gates.json:2`):

```
cd site && npm ci --no-audit --no-fund && npm run docs:build
```

This runs `vitepress build` for `site/` and must exit 0 with zero dead-link warnings.
`npm ci` runs first because vitepress is a site-local devDependency and foreman worktrees start without `site/node_modules`.
`npm run docs:build` also runs `npm run docs:generate` first (`site/package.json:9`).

## Machine rule: one PHP binary only

`/home/mohammad/.config/herd-lite/bin/php` (8.5.0 musl) is the only binary used for
Pint, PHPStan, and Pest — it ships pdo_sqlite + pdo_pgsql + mbstring. `/usr/bin/php`
(8.5.4) lacks pdo_sqlite and mbstring and must not be used for anything test- or
Pint-related (`.ai/rules/general.md:12`).

## Other gates in `.foreman/gates.json`

- `build` — `npm run build` (line 9)
- `blade` — `./node_modules/.bin/blade-formatter --check-formatted "resources/views/**/*.blade.php"` (line 10)
- Compose/image gates: `docker_build`, `image_runtime_deps`, `compose_config`,
  `compose_config_prod`, `compose_config_local`, `restic_binary`, `compose_config_docs`,
  `docs_image` (lines 11-18)

## When Pest runs

Pint, PHPStan, and Pest run on every task and must exit 0 before a task is done
(`.ai/rules/general.md:21`); the docs build is required whenever a change touches
anything the site documents (`AGENTS.md`, "Documentation site"). Pest runs inside the
Foreman gate run for each task — the worker session itself does not run the test suite.
