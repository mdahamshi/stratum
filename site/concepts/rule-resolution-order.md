# Rule resolution order

Classification resolves each storage item by applying matchers in a fixed order. A higher-priority signal always wins for the same path. The engine stops at the first match.

The canonical ladder is documented in `docs/classification-model.md` §3.1 (lines 231–244). The live implementation runs the same sequence in `app/Services/ClassificationEngine.php:62-150`:

| Step | Result | Source (matcher) | Evidence |
|---:|---|---|---|
| 0 | `EXPLICIT` | `NOT_BACKABLE` host fact (`is_not_backable`: device/socket/pipe/single-file bind mount) | `app/Services/Classification/NotBackablePathMatcher.php:37-55`; called first in engine after stale guard `app/Services/ClassificationEngine.php:73-79` |
| 1 | `EXPLICIT` | App-declared metadata: Docker Compose `backup` label, else `.backup-policy` file | `app/Services/Classification/ExplicitMetadataMatcher.php:59-114`; engine `app/Services/ClassificationEngine.php:81-88` |
| 2 | `EXPLICIT` | This user's own `UserClassificationCorrection`, matched on `path_signature` (scoped to server owner) | `app/Services/Classification/UserClassificationCorrectionLookupMatcher.php:41-103`; engine resolves owner via `item.server.user_id` and may carry curated `exclude_subpaths` forward `app/Services/ClassificationEngine.php:90-118` |
| 3 | `CONFIDENT` | Curated rule table (`config/classification_rules.php`) matched by app slug + mount path | `app/Services/Classification/CuratedRuleMatcher.php:56-99,109-172,183-290`; engine `app/Services/ClassificationEngine.php:120-129` |
| 4 | `LIKELY` | Generic heuristic: disposable path patterns and/or `tmpfs` mount type | `app/Services/Classification/HeuristicPatternMatcher.php:87-133`; engine `app/Services/ClassificationEngine.php:131-141` |
| 5 | `UNKNOWN` | No signal matched — terminal fallback | `app/Services/Classification/UnknownFallbackMatcher.php:66-77`; engine returns it unconditionally `app/Services/ClassificationEngine.php:143-149` |

## Ordering guarantees (as implemented)

- **Step 0 runs before step 1.** A not-backable mount root can never be copied, so it wins over an app-declared Docker label or `.backup-policy` declaration (`app/Services/Classification/NotBackablePathMatcher.php:18-25`, `app/Services/ClassificationEngine.php:73-88`).
- **Steps 1–4 are first-match-wins; step 5 is terminal.** Each matcher returns a classification or `null`; the engine returns on the first non-null result, and the UNKNOWN fallback always returns a classification (`app/Services/ClassificationEngine.php:81-149`, `app/Services/Classification/UnknownFallbackMatcher.php:22-27,66-77`).
- **Stale items are refused.** The engine throws before step 0 if `StorageItem.is_stale` is true (`app/Services/ClassificationEngine.php:64-70`).

## Step details (evidence)

- **Step 1a — Docker `backup` label:** values `none` → `DERIVED`, `hourly|daily|weekly` → `PERSISTENT` (cadence collapsed), reason preserves the raw label (e.g. `EXPLICIT via docker label: hourly`), confidence 100 (`app/Services/Classification/ExplicitMetadataMatcher.php:21-41,71-77`). Step 1b — `.backup-policy`: `persistent` → `PERSISTENT`, `cache` → `DERIVED`, unrecognized content is no signal (`app/Services/Classification/ExplicitMetadataMatcher.php:43-49,95-114`).
- **Step 2 — personal correction:** matched per owning user on a normalized `path_signature` (`slug:mount_path` when an application is present, else bare `mount_path`), returns `EXPLICIT` with `reason` `EXPLICIT via personal correction: <nature>, originally <tier>` (`app/Services/Classification/UserClassificationCorrectionLookupMatcher.php:41-103`). When the same item also matches a curated rule with `exclude_subpaths`, those excludes are carried onto the correction (`app/Services/ClassificationEngine.php:106-117`).
- **Step 3 — curated rules:** confidence must be 85–99 (CONFIDENT band), `data_nature`/`tier` come from the rule (never inferred); invalid config is rejected loudly (`app/Services/Classification/CuratedRuleMatcher.php:29-34,209-263`). Glob `*` in `match` is supported (`app/Services/Classification/CuratedRuleMatcher.php:154-172`).
- **Step 4 — heuristics:** disposable segment patterns (with `cache` matched case-insensitively as a substring of any segment; others strict/sequence as coded) and/or `is_tmpfs` produce `DERIVED` + `LIKELY` with fixed confidences 60/65/75 (`app/Services/Classification/HeuristicPatternMatcher.php:58-63,87-133`).
- **Step 5 — UNKNOWN fallback:** `UNRESOLVED` + `UNKNOWN`, confidence 0, reason `UNKNOWN: no signal matched`; it never writes corrections/logging itself (`app/Services/Classification/UnknownFallbackMatcher.php:46-77`).

## See also

- Spec source (summarized): [`docs/classification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/classification-model.md) §2.1, §2.2, §2.3, §2.4, §3.1.
- [data_nature vs tier](./data-nature-vs-tier.md) · [NOT_BACKABLE](./not-backable.md)
