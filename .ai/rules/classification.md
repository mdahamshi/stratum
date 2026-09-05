---
paths:
  - 'app/Services/Classification/**'
---

# Classification

## One matcher class per §3.1 resolution step
ClassificationEngine::resolve() delegates each §3.1 resolution step to its own class in app/Services/Classification/. Step 1 (ExplicitMetadataMatcher — docker `backup` label + `.backup-policy` file) landed 2026-09-05; step 2 (UserClassificationCorrectionLookupMatcher — this user's own personal correction, matched on path_signature) landed 2026-09-05; steps 3–5 still throw "not yet implemented" so their tests fail loudly, never vacuously pass. Seam shape: step 2 sits in resolve() in §3.1 position (after step 1, before steps 3–5) as a real matcher call; steps 3–5 share one throwing resolveRemainingSteps(): never. §3.1 order is structural. Landing a later matcher = replace only the slot it owns (resolveRemainingSteps() wholesale) with a real matcher call — localized swap, never a rewrite of resolve(). Keep ExplicitMetadataMatcher and UserClassificationCorrectionLookupMatcher untouched.

## Matcher contract: return ?Classification, null = fall through, never write
Every matcher resolve() returns a fully-formed (unsaved) `?Classification` — a new `Classification` with tier/nature/confidence/reason when its signal fires, or `null` when it doesn't, so the engine continues to the next §3.1 step. It must never guess/persist on a miss, and never write back to the curated table or any other store (read-only matchers). Step 2 scopes strictly to the owning user via Server.user_id — a different user's matching correction is excluded, never matched cross-user (your own steps 3–5 should follow the same "return null to fall through" shape).

## Reason strings: tier + source + raw signal, preserved non-functionally
Every returning Classification sets reason to "EXPLICIT via <source>: <raw value>" — e.g. "EXPLICIT via docker label: hourly", "EXPLICIT via .backup-policy file: persistent", "EXPLICIT via personal correction: derived, originally unknown". Embed the exact raw signal (label value / file declaration / correction's data_nature + original_tier) that fired, never only the resolved data_nature/tier. Cadence values (hourly/daily/weekly) are schedule signal folded into reason for audit only — never consumed by logic. The source columns (Application.metadata.labels / StorageItem.backup_policy_declaration / UserClassificationCorrection) remain the source of truth; reason is the rendering a future BackupPlanItem.reason / "why was this classified this way" UI will read. Future matchers should follow the same shape: tier + source + the raw signal that fired.