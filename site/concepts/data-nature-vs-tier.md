# `data_nature` vs `tier`

Storvanta classifies each storage item along **two separate axes** that answer different questions and never promote or demote each other:

- **`data_nature`** — *what is this data?* (`PERSISTENT` / `REGENERATABLE` / `DERIVED` / `NOT_BACKABLE` / `UNRESOLVED`)
- **`tier`** — *how was it determined, and how sure is the engine?* (`EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN`)

The planner reads `data_nature` to decide *how* to treat a match; `tier` governs whether the user must be asked. A path can be `DERIVED` + `CONFIDENT` (e.g. a curated cache path) or `DERIVED` + `LIKELY` (something that merely looks cache-shaped) — same nature, different certainty and behavior (`docs/classification-model.md` §0, lines 5–12). The enums live in `app/Enums/DataNature.php:5-14` and `app/Enums/Tier.php:5-11`.

## Data nature values

| Value | Meaning | Default policy leaning |
|---|---|---|
| `PERSISTENT` | Original user data that cannot be regenerated. | Always backed up, regardless of tier. |
| `REGENERATABLE` | Derived but genuinely costly to rebuild (CPU-hours, re-scan/re-encode time). | Excludable, but the planner surfaces rebuild cost (REVIEW) rather than silently dropping it when confidence is high. |
| `DERIVED` | Derived data that is cheap and fast to rebuild. | Safe to exclude by default once tier allows it. |
| `NOT_BACKABLE` | Data that can never be copied: device nodes, sockets, pipes, or single-file bind mounts (e.g. `/var/run/docker.sock`, `/etc/localtime`). | Always `EXCLUDE`. |
| `UNRESOLVED` | No signal on what the data actually is. | Never defaults to any policy — always `ASK`. |

Definitions per `docs/classification-model.md` §0.1 (lines 15–23); labels/badges in `app/Enums/DataNature.php:16-37`. `NOT_BACKABLE` is a host fact about the mount root's filesystem object type, recorded on the `StorageItem` during discovery (batched `stat` probe, parsed on the Laravel side) — not a curated app rule or heuristic (`docs/classification-model.md` §0.1, line 25). `data_nature` is unaffected by host-specific context such as whether a host is a Proxmox guest (`docs/classification-model.md` §0.1, line 29).

## Tier values

| Tier | Meaning | Behavior |
|---|---|---|
| `EXPLICIT` | User/app-declared intent, or a hard host fact settles the nature (`NOT_BACKABLE`). | Final — never asked again, never overridden by heuristics. |
| `CONFIDENT` | Known app + known path matched against the curated rule table. | Auto-classified, shown for review (not confirmation). |
| `LIKELY` | Heuristic pattern match, no specific app rule. | Ask for confirmation on first backup; a confirmed answer is remembered per exact path as a personal correction. |
| `UNKNOWN` | No rule fires. | Always ask; never auto-exclude. |

Per `docs/classification-model.md` §1 (lines 35–42). Enum labels/badges in `app/Enums/Tier.php:13-32`.

### Confidence is display-only

A confidence number is only a display detail within a tier — it never changes behavior. Only an actual rule/matcher result promotes a tier (`docs/classification-model.md` §1, line 58). In code, matchers assign fixed/authored confidence values (e.g. step 0/1/2 return 100 — `app/Services/Classification/NotBackablePathMatcher.php:49-53`, `app/Services/Classification/ExplicitMetadataMatcher.php:71-76,108-113`, `app/Services/Classification/UserClassificationCorrectionLookupMatcher.php:59-66`; heuristics use fixed band values `app/Services/Classification/HeuristicPatternMatcher.php:58-62,104-107`; the UNKNOWN fallback uses 0 — `app/Services/Classification/UnknownFallbackMatcher.php:54,73-76`). No policy or planner logic branches on a raw confidence percentage — policy is a pure `(data_nature, tier)` function (`app/Services/BackupPolicyResolver.php:11-49`, `app/Services/BackupPlanBuilder.php:151-154,170-173`).

## Naming note: `UNRESOLVED` vs `UNKNOWN`, and `NOT_BACKABLE` vs `UNRESOLVED`

- **`DataNature::UNRESOLVED` is deliberately not named `UNKNOWN`.** Tier `UNKNOWN` means *"we don't know how confident to be"*; data nature `UNRESOLVED` means *"we don't know what this is."* Different names avoid collisions in comparisons, payloads, logs, and casts (`docs/classification-model.md` §0.1, line 27; `app/Enums/DataNature.php:11`, `app/Enums/Tier.php:10`).
- **`NOT_BACKABLE` is not `UNRESOLVED`.** `UNRESOLVED` is a knowledge gap → `ASK`. `NOT_BACKABLE` is a certainty — *"we know exactly what this is, and it cannot be copied"* → `EXCLUDE` (`docs/classification-model.md` §0.1, line 27).

## See also

- Spec source (summarized): [`docs/classification-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md) §0, §0.1, §1.
- [Rule resolution order](./rule-resolution-order.md) · [The policy matrix](./policy-matrix.md) · [NOT_BACKABLE](./not-backable.md)
