## 2 — Classification engine (the core IP)

- [x] Tier/data_nature matrix as unit tests *first* — table-by-table from
      `classification-model.md` §1–§2, before matcher implementation — **done
      2026-09-05** (`tests/Unit/Classification/ClassificationEngineTest.php` — 15 cases,
      all failing against the `ClassificationEngine` stub, exactly as intended;
      `app/Services/ClassificationEngine.php` exists as an empty resolver stub whose
      `resolve()` throws "not implemented"). Covers §3.1's five steps in isolation
      (docker label, `.backup-policy` file, UserClassificationCorrection, curated rule,
      heuristic pattern, UNKNOWN fallback), the priority order itself (EXPLICIT label >
      LIKELY heuristic, EXPLICIT correction > CONFIDENT rule, CONFIDENT rule > LIKELY
      heuristic, EXPLICIT `.backup-policy` > CONFIDENT rule), the confidence-is-display-
      only constraint (as a documented test-writing constraint, see §3 note in the test
      file — no implementation to assert against yet), and the UNRESOLVED×EXPLICIT
      impossible-state guard asserted at assignment time (already enforced at policy
      time by `BackupPolicyResolver` since Phase 0.4). **Follow-up 2026-09-05 — both
      design gaps the matcher session needed resolved before implementation**: (1) the
      `.backup-policy` signal now lives on a real `StorageItem.backup_policy_declaration`
      column (single nullable string, not the earlier provisional bool+value pair),
      gathered by a new StorageDiscoveryService step 4 → tests updated to the real
      column name; (2) the docker-label → data_nature mapping (`none`→DERIVED, `hourly`/
      `daily`/`weekly`→PERSISTENT) is now an explicit, reasoned table in
      `classification-model.md` §2.1, and the tests assert all four label values.
- [x] EXPLICIT matcher — docker label convention, `.backup-policy` file — **done
      2026-09-05** (`app/Services/Classification/ExplicitMetadataMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the
      ConnectionProbe/StorageDiscovery precedent). Implements resolution step 1 of
      §3.1 only. Two sub-signals, in order: (1a) the docker `backup` label on
      `Application.metadata.labels` — `none`→DERIVED, `hourly`/`daily`/`weekly`→
      PERSISTENT, per the confirmed table in `classification-model.md` §2.1; (1b)
      `StorageItem.backup_policy_declaration` — `persistent`→PERSISTENT, `cache`→
      DERIVED; unrecognized content stored but treated as no signal (falls through,
      never guessed). Both are read as host facts gathered during discovery, never
      re-derived over SSH. Each returning `Classification` sets `reason` to the
      non-functional-but-lossless signal audit trail (e.g. `EXPLICIT via docker
      label: hourly`), preserving the raw label/declaration value for the eventual
      `BackupPlanItem.reason` material (`build-order.md` §3). `ClassificationEngine`
      now delegates step 1 to this matcher; steps 2–5 throw "not yet implemented"
      so their tests fail loudly instead of vacuously passing. 10 of 18
      `ClassificationEngineTest` cases pass (all EXPLICIT-via-metadata cases,
      both EXPLICIT-over-lower priority-order cases, the UNRESOLVED×EXPLICIT
      guard, and a new unrecognized-declaration fall-through case); the 8 cases
      exercising steps 2–5 still error as intended.
- [x] EXPLICIT matcher — `UserClassificationCorrection` lookup (path_signature match)
      — **done 2026-09-05** (`app/Services/Classification/UserClassificationCorrectionLookupMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the
      ExplicitMetadataMatcher precedent). Implements resolution step 2 of §3.1
      only: computes the item's normalized `path_signature` (detected app slug via
      `ContainerMountParser::imageSlug()` + `mount_path`, bare `mount_path` when no
      app) and matches it against the *owning* user's corrections (scoped via
      `Server.user_id` from the Phase 0 patch-session fix) — never cross-user, never
      a shared/global lookup. A match returns EXPLICIT + the correction's
      `data_nature` + confidence 100 + reason `EXPLICIT via personal correction:
      <data_nature>, originally <original_tier>` (preserving the raw signal per the
      reason-string convention). No match returns null and falls through — step 3
      still errors (the throwing seam). Read-only: never merges into
      `config/classification_rules.php`. Normalizing by app_slug + relative path is
      what makes one correction apply across hosts. `ClassificationEngine` now
      delegates step 2 to this matcher and derives `$currentUserId` from the item's
      server (`getRelation('server')`, so a not-loaded server never lazy-loads);
      steps 3–5 still throw via `resolveRemainingSteps()`. New
      `tests/Unit/Classification/UserClassificationCorrectionLookupMatcherTest.php`
      (exact-match EXPLICIT + data_nature, no-match fall-through, cross-user
      exclusion, cross-host via normalized signature, bare-path signature, exact
      reason format). **ClassificationEngineTest:** 12 of 18 pass now (the two
      step-2 cases — isolated + over-CONFIDENT priority — moved from error to pass
      and now assert confidence + reason); the 6 cases exercising steps 3–5 still
      error as intended.
- [x] CONFIDENT matcher — curated rule table (`config/classification_rules.php`, ~25 apps)
      — **done 2026-09-05** (`app/Services/Classification/CuratedRuleMatcher.php`, one-concern
      per class in `App\Services\Classification`, following the step-2 precedent). Implements
      resolution step 3 of §3.1 only: reads the item's detected app slug
      (`Application.slug`, derived by `ContainerMountParser::imageSlug()` at discovery —
      the single source of app identification, not a second detection scheme) and matches
      its `mount_path` against that app's curated entries in `config/classification_rules.php`.
      A wildcard-free rule `match` fires on exact equality; a `*` match is a glob (any
      characters, incl. `/`) — e.g. Jellyfin `/cache*` → `/cache/transcodes`. A match returns
      `Classification` at CONFIDENT tier with `data_nature` taken **directly** from the matched
      rule entry (never inferred by the matcher), `confidence` from the rule's curated value
      (see the confidence-scoring scheme committed in `.ai/rules/classification.md`), and
      reason `CONFIDENT via curated rule: <slug>:<match>` (embeds the actual rule that fired).
      Malformed entries — missing/invalid `data_nature`, non-CONFIDENT tier, or an invalid
      confidence — are surfaced loudly as config errors, never silently defaulted. Never
      touches step 1 (docker label / `.backup-policy`) or step 2 (`UserClassificationCorrection`).
      Rules are **injected** into the matcher (bound in `AppServiceProvider` from the config
      file) so it stays a pure, DB-less testable lookup. `ClassificationEngine` now delegates
      step 3 in its proper §3.1 position (after step 2, before the steps-4/5 seam), and
      `resolveRemainingSteps()` narrows to steps 4–5. New
      `tests/Unit/Classification/CuratedRuleMatcherTest.php` (exact known path → CONFIDENT 95–99%,
      partial/pattern within a known tree → CONFIDENT 85–94% via Immich `/data/thumbs*`, no-app
      fall-through null, unknown-app fall-through null, known-app-but-unmapped-path fall-through
      null, Jellyfin `/cache/transcodes` → DERIVED + 98, exact reason format, malformed
      data_nature → loud config error). **ClassificationEngineTest:** 15 of 18 pass now — the
      three CONFIDENT cases (isolated known-app/known-path, isolated DB config path, and
      CONFIDENT-over-LIKELY priority) moved from error to pass; the 3 cases exercising steps 4–5
      (two LIKELY, one UNKNOWN) still error as intended. Confidence is display-only — it never
      influences tier selection (curated rule match alone promotes to CONFIDENT).
- [x] LIKELY matcher — generic heuristic patterns (`cache`, `tmp`, `tmpfs` mount, etc.)
      — **done 2026-09-05** (`app/Services/Classification/HeuristicPatternMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the step-3 precedent).
      Implements resolution step 4 of §3.1 only — the "no app identified" fallback tier with
      no app-identity awareness. Two independent signals: (a) a **strict full-path-SEGMENT**
      match against the seven §2.3 patterns (mount_path split on `/`; single-segment patterns
      fire only on exact segment equality, so `/app/mycache_data` does NOT match `cache`; the
      two-segment `.next/cache` fires as consecutive `.next`+`cache` segments), and (b)
      `StorageItem.is_tmpfs` — **tmpfs alone fires LIKELY**, per the §2.3 "strong independent
      signal" reading ("or ... the mount type itself is tmpfs"): a tmpfs mount is ephemeral by
      construction, so no name-pattern corroboration is required. Both signals map to DERIVED:
      tmpfs's one unambiguous assertion is non-durability, which rules out PERSISTENT and
      REGENERATABLE (UNRESOLVED would claim "no signal" when there is a strong one);
      DERIVED×LIKELY resolves to ASK at plan time (backup-model.md §1), so nothing is excluded
      silently. Confidence is three **authored constants** contract-tested in-band by the new
      unit test: pattern-only 60 / tmpfs-only 65 / both 75 (the 50–75% band) — never recomputed
      from path shape, never allowed to promote/demote tier. Both signals score higher than one.
      Reason strings follow the convention, embedding exactly which signal(s) fired
      (`LIKELY via heuristic pattern: cache` / `LIKELY via tmpfs mount type` / comma-joined
      patterns when several segments match / both, `;`-joined). The matcher reads only facts
      StorageItem already carries (mount_path, is_tmpfs) — never touches curated rules,
      corrections, or metadata (steps 1–3), never re-runs discovery (architecture.md's
      discovery/classification boundary). The §3 within-tier confidence corroboration (file
      count / modification frequency under a cache-like path) is deliberately NOT built here —
      nothing in this checklist item calls for it; StorageItem.file_count /
      recently_modified_file_count / cache_dir_hits are the raw facts a future adjustment pass
      reads. `ClassificationEngine` now delegates step 4 in its proper §3.1 position (after
      step 3, before the now step-5-only UNKNOWN seam); `resolveRemainingSteps()` narrows to
      step 5. New `tests/Unit/Classification/HeuristicPatternMatcherTest.php` (all 7 patterns
      → LIKELY DERIVED; tmpfs-alone fires; strict-segment non-matches fall through —
      `/app/mycache_data`, `/app/.next`, `.cache` vs `cache` distinctness; both-signals scores
      75 > 65 > 60; exact reason formats; total miss → null; confidence display-only).
      **ClassificationEngineTest:** 17 of 18 pass now — the two LIKELY cases (isolated
      cache-shaped path, isolated tmpfs mount) moved from error to pass; ONLY the true-UNKNOWN
      case (`/data/foo`: no pattern, not tmpfs) still errors at the step-5 seam, as intended.
      The `ClassificationEngineTest` count in the CONFIDENT item above is a session snapshot; 18
      of 18 becomes reachable only when the UNKNOWN fallback item below lands.
- [x] UNKNOWN fallback — always ask, log resolution (`classification-model.md` §5)
      — **done 2026-09-05** (`app/Services/Classification/UnknownFallbackMatcher.php`,
      one-concern-per-class in `App\Services\Classification`, following the step-4
      precedent). The terminal, unconditional step of §3.1 (classification-model.md §2.4):
      because there is no step 6, this matcher is the only one that never returns null.
      `ClassificationEngine::resolve()` calls it only after steps 1–4 have each returned
      null, and it unconditionally constructs a `Classification` of tier `UNKNOWN` +
      data_nature `UNRESOLVED`. Confidence is a **fixed authored constant of 0**,
      documented as non-functional: §2.4's UNKNOWN confidence means "how close it came
      to tripping a heuristic", and a path that tripped none has no closeness to measure
      — 0 ("no signal → no confidence estimate") is the honest display value, never gates
      behavior (AGENTS.md rule 5: UNKNOWN always asks regardless). Reason is
      `UNKNOWN: no signal matched` — the "TIER via SOURCE: raw signal" shape drops the
      "via SOURCE" fragment because there is no source; nothing fired is the whole point.
      The matcher is read-only and writes nothing. **resolve() now has zero throwing
      seams** — `resolveRemainingSteps()` is deleted wholesale, replaced by a real step-5
      call; all five §3.1 steps are real, structural blocks. **This checklist item's
      "always ask, log resolution" wording is scoped to the log-only meaning only**: the
      UNKNOWN *classification* (this session) is what makes a path "always ask" at the
      plan step (backup-model.md §1 → ASK, and UNKNOWN blocks finalization per AGENTS.md
      rule 7), but writing the `UserClassificationCorrection` / §5 resolution-log until a
      user actually resolves an UNKNOWN is the **UNKNOWN resolution UI** item
      below — now built (**done 2026-09-06**). New
      `tests/Unit/Classification/UnknownFallbackMatcherTest.php` (always UNKNOWN/UNRESOLVED,
      never null — terminal contract, fixed 0 non-functional confidence, identical result
      for any item it reaches). **ClassificationEngineTest:** all **18 of 18 pass** — the
      previously-erroring true-UNKNOWN case (`/data/foo`, no pattern, not tmpfs) and the
      unrecognized-declaration fall-through case now return real UNKNOWN/UNRESOLVED results
      (asserting confidence 0 + reason), zero errors, zero skips. Every matcher in the
      Phase 2 matrix is now structural; the "tests first" approach from the phase's start
      finally closes the loop.
- [x] Full resolution-order integration test (§3.1's five-step order, end to end)
      — **done 2026-09-06** (`tests/Feature/ClassificationEngineResolutionOrderTest.php`,
      7 cases, 32 assertions). Deliberately DIFFERENT from the 18-case unit matrix:
      it boots the app (Feature suite, RefreshDatabase) and resolves the engine out of
      the real container (`app(ClassificationEngine::class)`), so the production
      dependency chain itself is what's under test — the AppServiceProvider
      `CuratedRuleMatcher` binding fed the real `config/classification_rules.php`; real
      DB rows (Server / Application / StorageItem / UserClassificationCorrection)
      re-read via Eloquent with relations eager-loaded; and a real whole-table
      `UserClassificationCorrection` query passed into `resolve()`. One realistic
      end-to-end case per tier: docker `backup: none` label → EXPLICIT DERIVED; a real
      owning-user correction → EXPLICIT PERSISTENT (with a second user's identical-
      signature correction in the same collection proving cross-user exclusion on real
      data); a real Immich curated rule → CONFIDENT PERSISTENT 99 (entry exists only in
      the shipped config, never in the unit slice — behavioral proof the container-bound
      matcher read the real file); a real tmpfs mount → LIKELY DERIVED 65; a no-signal
      item → UNKNOWN/UNRESOLVED. Priority proven on real data, not synthetic cases:
      Jellyfin `/cache/transcodes` matches BOTH the curated `/cache*` rule and the
      `cache` heuristic (verified via a real `HeuristicPatternMatcher` call on the same
      item), yet the engine resolves CONFIDENT 98, never LIKELY. Determinism confirmed:
      resolving each item twice yields identical tier/nature/confidence/reason. **Caught
      nothing the unit matrix missed** — the container-wired engine behaved exactly as the
      hand-constructed engine did (no DI, config, or DB-cast surprises).

**Phase 2 complete (2026-09-06).** All classification-engine checklist items — the
tier/matrix unit tests through the full resolution-order integration test — are checked
off, closing out the engine itself. Phase 3 (backup planner) is unblocked. The
remaining Phase 2 items below (classification results view, UNKNOWN/LIKELY confirmation
UI, CONFIDENT/EXPLICIT display-only review, manual re-classification trigger) are UI
work, tracked the same way Phase 1's 1.6/1.7 sit after Phase 1's banner — they don't
block the backup planner.
Read `docs/ui-foundations.md` first if this is a fresh session — reuse its component
conventions (Flux, badge colors, list/detail layout patterns) rather than improvising.

- [x] Classification results view per Server — list every `StorageItem` with its
      resolved `Classification` (data_nature, tier, confidence, reason string).
      Group or filter by tier for scannability (EXPLICIT/CONFIDENT shown for
      review; LIKELY/UNKNOWN need action). — **done 2026-09-06**: `pages::classifications.index`,
      server-grouped, data_nature + tier filters, badge colors per `ui-foundations.md`.
      **Fix 2026-09-09**: view now renders effective state (correction nature + EXPLICIT tier + 100%
      confidence) for resolved paths; filters apply to effective values, not raw classification row.
      **Follow-up 2026-09-09 (str-011):** Servers render as click-to-expand accordions; header `server-toggle-{id}`, body `server-section-{id}`. LIKELY rows
      gained "Disagree" dropdown; all resolved rows gained inline "Edit" affordance. Accordion tests
      added to `ClassificationResultsPageTest.php`.
      **Follow-up 2026-09-10:** accordion sections toggle independently — all start closed,
      each header opens/closes only its own section (multiple open at once), state
      `array $expandedServerIds`.
- [x] UNKNOWN resolution UI — the actual "[Mark as persistent] [Mark as
      regeneratable] [Mark as derived]" buttons from the roadmap mockup. On
      click: create a `UserClassificationCorrection` row (user_id, path_signature,
      data_nature, original_tier = the UNKNOWN tier being corrected,
      source_classification_resolution_id). This is the first place that model
      actually gets written to — read the model's exact current columns before
      building this, and re-read `classification-model.md` §5 for the full list
      of what should be captured at this moment (path, size, mount type, host
      OS/app context).
      — **done 2026-09-06**: three resolution buttons on UNKNOWN rows in
      `pages::classifications.index`, writing a `UserClassificationCorrection` via
      `App\Services\PathSignatureBuilder` (`{app_slug}:{mount_path}` / bare
      `mount_path` — byte-for-byte the frozen step-2 matcher's rule, pinned by
      contract tests incl. a real-engine re-match at EXPLICIT). The `(user_id,
      path_signature)` unique collision updates the existing correction in place
      rather than erroring; the row flips to a green "Resolved: …" badge + success
      toast. Schema writes exactly the model's columns (user_id, path_signature,
      data_nature, original_tier, source_classification_resolution_id); §5's size /
      mount-type / host-OS context tables don't exist on the model, so they are
      deliberately not captured. Does NOT re-run the engine — that's the manual
      re-classification trigger item below.
- [x] LIKELY confirmation UI — per `classification-model.md` §1, LIKELY tier
      "ask for confirmation on first backup; remember the answer per exact path
      afterward." Confirm what "remember" means concretely — does confirming a
      LIKELY match also write a `UserClassificationCorrection` (promoting it to
      EXPLICIT for next time), or is there a different, lighter-weight
      "confirmed" flag directly on `Classification`? This is a real design
      question worth resolving before building the button, not guessing.
      — **done 2026-09-06**: **design decision (recorded in
      `.ai/rules/classification.md`): the CORRECTION mechanism.** "Remember per
      exact path afterward" maps onto the `(user_id, path_signature)` correction
      key + §3.1 step-2 matcher re-match at EXPLICIT — the only "per exact path"
      persistence that re-resolves future runs (the engine is frozen, so a
      confirmation flag on `Classification` has no read path and would re-ask
      every run — a spec violation). Confirming is a first-class declaration of
      the path's data_nature, identical in epistemic weight to an UNKNOWN
      resolution, so it writes the same table: a single "Confirm as Derived"
      button on LIKELY rows calls the page's `confirmLikely()` (mirrors
      `resolveUnknown()` — authorize `update`, validate `tier === LIKELY` and
      data_nature not UNRESOLVED, `PathSignatureBuilder::forItem`,
      `updateOrCreate` on `(user_id, path_signature)` with `original_tier =
      Tier::LIKELY` + `source_classification_resolution_id`, drop the cached
      corrections, success toast). The policy consequence is intended:
      `backup-model.md` §1's `DERIVED×LIKELY→ASK` becomes `EXPLICIT DERIVED→
      EXCLUDE` on the next run — "the user said this is fine" means the plan
      stops asking and excludes. A pre-existing correction for the signature is
      updated in place (most recent user answer wins, same as the UNKNOWN flow).
      Confirmed LIKELY rows flip to a green "Confirmed: [nature]" badge, both
      the heuristic data_nature and confidence badges unchanged. Re-running the
      real container `ClassificationEngine` settles the confirmed path at
      EXPLICIT DERIVED (`EXPLICIT via personal correction: derived, originally
      likely`) — regression-tested in
      `tests/Feature/ClassificationLikelyConfirmationTest.php`. No engine or
      matcher files touched.
      **Follow-up 2026-09-09 (str-011):** LIKELY rows gained a "Disagree"
      dropdown (`overrideLikely()`, original_tier = LIKELY) mirroring the
      CONFIDENT row's affordance; every resolved row (LIKELY confirmed, UNKNOWN
      resolved, CONFIDENT overridden) gained an inline "Edit" that re-opens the
      three-nature picker — same tier-specific action, `updateOrCreate` writes
      the correction in place, Cancel writes nothing. Tests added:
      `ClassificationLikelyOverrideTest.php`, `ClassificationEditCorrectionTest.php`.
- [x] CONFIDENT/EXPLICIT display-only review — these tiers don't need a
      confirmation action per the tier definitions, just visibility, but
      consider whether a user should be able to override an EXPLICIT/CONFIDENT
      classification if they disagree (e.g. a mis-detected app). If yes, that's
      effectively a new correction path worth designing explicitly rather than
      accidentally allowing it through a generic "edit" button.
      — **done 2026-09-07**: **design decision (recorded in
      `.ai/rules/classification.md`): CONFIDENT is overridable, EXPLICIT
      app-declared is not.** A "Disagree" dropdown on CONFIDENT rows writes a
      `UserClassificationCorrection` (`original_tier = Tier::CONFIDENT`) via
      `PathSignatureBuilder` + `updateOrCreate` on `(user_id, path_signature)`
      — byte-for-byte the UNKNOWN-resolution write path — because the frozen
      engine's step-2 matcher already outranks the step-3 curated rule
      (`classification-model.md` §3.1), so the path settles at EXPLICIT with
      the user's nature on the next run with zero engine/schema changes. Both
      EXPLICIT and CONFIDENT rows render their full review surface (tier +
      data_nature badges, confidence, reason string). EXPLICIT app-declared
      (docker label / `.backup-policy`) is deliberately display-only: step 1
      runs before step 2, so a correction can never outrank app-declared
      metadata without reordering the frozen engine — flagged, not built. The
      per-server empty state is now filter-aware so an EXP/CONF-only server
      reads sensibly unfiltered and under a LIKELY/UNKNOWN filter.
      Regression-tested in `tests/Feature/ClassificationConfidentOverrideTest.php`
      (write surface, cross-user forbidden, in-place update, pre-existing
      correction overwrite, EXPLICIT/UNKNOWN rejection, real-engine re-match
      at EXPLICIT) + `tests/Feature/ClassificationResultsPageTest.php`
      (EXP/CONF render, no-confirm/no-generic-edit affordance). No matcher,
      engine, or migration touched.
      **Follow-up 2026-09-09 (str-011):** Every resolved row (CONFIDENT
      overridden, LIKELY confirmed, UNKNOWN resolved) gained an inline "Edit"
      that re-opens the three-nature picker — same tier-specific action,
      `updateOrCreate` writes the correction in place, Cancel writes nothing.
      Tests added: `ClassificationEditCorrectionTest.php`.
- [x] Manual re-classification trigger — re-run `ClassificationEngine` for a
      Server's `StorageItem`s on demand (e.g. after correcting several UNKNOWNs,
      confirm re-running doesn't re-ask already-resolved paths).
      — **done 2026-09-08 (fix)**: the classification results view renders the
      latest `Classification` per `StorageItem` only (`latest('id')->first()`) —
      rows are append-only run history, so showing every row re-ran the *duplicate
      "same volume twice" bug* after each re-classify. Filters apply before
      `latest('id')`; see `.ai/rules/classifications.md`.
      — **done 2026-09-07**: new `App\Services\ClassificationRunner` (`run(Server): int`)
      appends a fresh `Classification` row per non-stale `StorageItem` per run —
      real engine from the container, owner's `UserClassificationCorrection`s loaded
      once and passed to every `resolve()`. Stale items are skipped, never an error,
      never aborting the run. A run is purely the appended rows: no correction writes,
      no `StorageItem` mutation, no `ClassificationRun`/`ClassificationBatch` model.
      The step-2 matcher re-matches corrections on `path_signature`, so a path the
      user already resolved/confirmed settles at **EXPLICIT via personal correction**
      on re-run — never re-asked (regression-tested end to end). Button on
      `pages::classifications.index` (per-server `Re-classify`, authorizes `update`,
      `data-test="reclassify"`), toasts `Re-classified :count volume(s).` /
      info `No storage items to classify.`. Tests:
      `tests/Feature/ClassificationRunnerTest.php` (5 — no items → 0, stale skipped,
      correction re-match at EXPLICIT, append-only second run, cross-user isolation)
      + `tests/Feature/ClassificationsReclassifyTest.php` (5 — button render, real row
      persists + renders, end-to-end UNKNOWN→resolved re-match, zero-items info toast,
      cross-user 403). No engine/matcher/migration/model changes.
      — **amended 2026-12-06 (task-1252):** the stale skip now EXCEPTS items whose path signature has a user correction; the correction folds in via the engine's step-2 matcher; the runner masks is_stale in-memory around the engine call and the StorageItem is never persisted; the live contract home is .ai/rules/classification.md.

