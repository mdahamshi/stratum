# Classification review

After discovery, Storvanta classifies each discovered storage path so the planner can decide what to back up. The review UI shows the engine's result per path and lets you confirm or correct uncertain cases before plan finalization.

Open a server's classifications at **Servers → (server) → Classifications** (route `servers.classifications`, `routes/web.php:18`; page `resources/views/pages/servers/⚡classifications.blade.php:727-731,756-760`).

## What each path shows

Each row displays the application, mount path, data nature, tier, confidence, reason, and resolution state; you can filter by data nature and tier (`resources/views/pages/servers/⚡classifications.blade.php:733-751,802-811`). `data_nature` (what the data is) and `tier` (how sure the engine is) are separate fields and are never collapsed into one value ([AGENTS.md:54-57](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L54-L57); `app/Enums/DataNature.php:7-13`; `app/Enums/Tier.php:7-10`). Confidence is a display detail within the assigned tier, not a behavior switch ([AGENTS.md:58-60](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L58-L60); `resources/views/pages/servers/⚡classifications.blade.php:681-686,840-846`).

## How classifications are resolved

The engine applies signals in a fixed order and returns the first match: a `NOT_BACKABLE` host fact, then app-declared metadata, then your personal correction, then a curated rule, then a heuristic, then the UNKNOWN fallback (`app/Services/ClassificationEngine.php:60-127`; `app/Services/ClassificationRunner.php:38-73`; [docs/classification-model.md:224-233](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md#L224-L233)). Curated rules live in-repo and personal corrections are a separate model — they are not merged into the curated table ([AGENTS.md:66-69](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L66-L69); [docs/classification-model.md:204-233](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md#L204-L233)).

## Review and resolve paths

Actions depend on the path's tier and whether you have already resolved it:

- **Likely (unresolved)** — **Confirm as &lt;nature&gt;** keeps the heuristic nature, or **Disagree** lets you mark it persistent/regeneratable/derived (`resources/views/pages/servers/⚡classifications.blade.php:853-875`; `confirmLikely`/`overrideLikely` at `:225-250,318-344`).
- **Unknown (unresolved)** — choose **Mark as persistent**, **Mark as regeneratable**, or **Mark as derived** (`resources/views/pages/servers/⚡classifications.blade.php:911-922`; `resolveUnknown` at `:171-197`). Unresolved `UNKNOWN` paths block plan finalization by design ([AGENTS.md:70-71](https://github.com/mdahamshi/stratum/blob/main/AGENTS.md#L70-L71)).
- **Confident (unresolved)** — **Disagree** to override with persistent/regeneratable/derived (`resources/views/pages/servers/⚡classifications.blade.php:953-970`; `overrideConfident` at `:275-301`).
- **Resolved paths** — show a resolved/confirmed badge and can be edited or removed when a personal correction applies; correction-derived explicit rows can also be edited/removed (`resources/views/pages/servers/⚡classifications.blade.php:876-910,923-952,971-1030,1001-1030`; `toggleEdit`/`editCorrection`/`removeCorrection` at `:593-641,540-583,606-641`).
- **Bulk resolve** — when unresolved paths exist, **Resolve N unresolved…** opens a modal to apply one data nature to all unresolved paths for the server (`resources/views/pages/servers/⚡classifications.blade.php:766-770,349-443,1044+`).

After a correction or re-classification, Storvanta writes the correction, re-runs classification, and rebuilds the backup plan when no scan is in flight (or defers the re-run until the current scan completes) (`resources/views/pages/servers/⚡classifications.blade.php:460-527,188-197,244-249,294-300,337-343,414-442,576-582,634-640,657-672`). Use **Re-classify** to append a fresh classification run for the server's current non-stale items, plus any stale item whose path has a personal correction (so the correction folds in) (`resources/views/pages/servers/⚡classifications.blade.php:762-764,653-672`; `app/Services/ClassificationRunner.php:38-73`).

## Personal corrections and logged context

Confirming or overriding a path writes/updates a `UserClassificationCorrection` scoped to the user and keyed by `path_signature`, recording the chosen `data_nature`, the original tier, and the source classification (`resources/views/pages/servers/⚡classifications.blade.php:460-480`; `app/Models/UserClassificationCorrection.php:34-46,60-67`). Each correction also captures audit context at resolution time (size, mount type, host OS, host application) as specified for UNKNOWN/correction logging ([docs/classification-model.md:254-256](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md#L254-L256); `resources/views/pages/servers/⚡classifications.blade.php:691-706`). A matched personal correction is treated as an explicit resolution in effective results (`app/Services/Classification/ClassificationResolution.php:32-71`, `:43-45,64-66`).

## See also

- [Servers & discovery](./servers-and-discovery.md) — how paths are discovered before review
- [Data nature vs tier](../concepts/data-nature-vs-tier.md) — the two-axis model
- [Rule resolution order](../concepts/rule-resolution-order.md) and [The policy matrix](../concepts/policy-matrix.md)
- [Why UNKNOWN blocks finalization](../concepts/why-unknown-blocks-finalization.md)
- [Plans & finalization](./plans-and-finalization.md)
- [Classification model spec](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md) — tiers, corrections, and logging (frozen)
