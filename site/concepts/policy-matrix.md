# The policy matrix

Backup policy is a **pure function** of `(data_nature, tier)`, computed at plan-build time — not a persisted entity and never cached independently of the classification it derives from.

- Spec: `docs/backup-model.md` §1 (lines 5–16) defines the matrix and states the policy is "resolved fresh whenever a plan is built rather than stored as a separate persisted 'recommendation' record."
- Code (pure resolver): `app/Services/BackupPolicyResolver.php:11-92` — `resolve(DataNature $dataNature, Tier $tier): Policy` is a deterministic `match` over all combinations; it throws on the impossible `UNRESOLVED×EXPLICIT` case (`app/Services/BackupPolicyResolver.php:44-50,76-79`).
- Planner application: `app/Services/BackupPlanBuilder.php:151-154,170-173` computes policy via the resolver (or early-step overrides) and stores it on `BackupPlanItem.policy` with the item (`app/Services/BackupPlanBuilder.php:397-406`). The plan builder does not persist a separate recommendation model (AGENTS.md rule 6).

## `(data_nature, tier)` → policy

| `data_nature` ↓ \ `tier` → | `EXPLICIT` | `CONFIDENT` | `LIKELY` | `UNKNOWN` |
|---|---|---|---|---|
| `PERSISTENT` | REQUIRED | REQUIRED | REQUIRED | REQUIRED |
| `DERIVED` | EXCLUDE | EXCLUDE | ASK | ASK |
| `NOT_BACKABLE` | EXCLUDE | EXCLUDE | EXCLUDE | EXCLUDE |
| `REGENERATABLE` | REVIEW | REVIEW | ASK | ASK |
| `UNRESOLVED` | — * | ASK | ASK | ASK |

\* `UNRESOLVED×EXPLICIT` cannot occur: every path to `EXPLICIT` (docker label, `.backup-policy`, personal correction) sets a concrete `data_nature` (`docs/backup-model.md` §1; `app/Services/BackupPolicyResolver.php:39-50,76-79`).

Rationales (per `docs/backup-model.md` §1): persistent data is always kept; derived data is excluded only when confident, otherwise asked; `NOT_BACKABLE` is never copyable; `REGENERATABLE` defaults to `REVIEW` (surface rebuild cost / keep-by-default when confident) rather than silent exclusion — that distinction is why it is separate from `DERIVED`.

## Planner early steps (before/around the matrix)

The matrix is the default, but the plan builder applies host-fact and user-intent gates around it (`docs/backup-model.md` §1, lines 18–28; `app/Services/BackupPlanBuilder.php:129-189`):

| Step / condition | Effect | Evidence |
|---|---|---|
| `NOT_BACKABLE` classification | Matrix yields `EXCLUDE` for all tiers; shared gate is skipped so NOT_BACKABLE wins | `app/Services/BackupPolicyResolver.php:84-89`; `app/Services/BackupPlanBuilder.php:150,165` |
| Manual per-path skip (`StorageItem.plan_skip`) | `SKIP`, not included; wins over shared auto-skip and matrix; `NOT_BACKABLE` still wins first; clearing restores matrix/shared policy | `docs/backup-model.md` §1; `app/Services/BackupPlanBuilder.php:139-148,161-172,174-175` |
| Backup exclusion (stack/app excluded) | `SKIP`, not included, with reason suffix; wins over PERSISTENT/REQUIRED, shared gate, and matrix; non-blocking for UNKNOWN; `NOT_BACKABLE` still wins first | `docs/backup-model.md` §1 (stack/application backup exclusions); `app/Services/BackupPlanBuilder.php:84-92,116-128,161-162` |
| `shared_remote` mount (default) | `SKIP` via shared-mount early step (host-managed), reason names source when resolvable | `app/Services/SharedMountPolicyResolver.php:56-80`; `app/Services/BackupPlanBuilder.php:165-173,178-184` |
| `shared_remote` + personal correction opt-in | Shared gate stands down; normal `(data_nature, tier)` matrix decides | `app/Services/SharedMountPolicyResolver.php:62-64`; `app/Services/BackupPlanBuilder.php:132-138,156-159,167-173` |

::: info Verification pending — exclusion service internals
Stack/application exclusion resolution is delegated to `App\Services\Backup\BackupExclusionResolver` / `BackupExclusionSet` (`app/Services/BackupPlanBuilder.php:12-13,37,99`). Their internal query rules are not documented on this page; the plan-builder integration and spec semantics above are evidenced. Treat fine-grained exclusion edge cases as requiring those classes for authoritative detail.
:::

## Policy meanings

`Policy` values (`REQUIRED` / `EXCLUDE` / `REVIEW` / `ASK` / `SKIP`) are the planner's decisions recorded on plan items (`app/Services/BackupPlanBuilder.php:397-406`). `ASK` is the blocking/needs-decision state (see [Why UNKNOWN blocks finalization](./why-unknown-blocks-finalization.md)); `REVIEW` (regeneratable, confident/explicit) defaults to included-but-flagged; `SKIP` is used for host-managed shared mounts, manual skips, and exclusions as above.

## See also

- Spec source (summarized): [`docs/backup-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/backup-model.md) §1.
- [data_nature vs tier](./data-nature-vs-tier.md) · [Why UNKNOWN blocks finalization](./why-unknown-blocks-finalization.md) · [Shared mounts](./shared-mounts.md)
