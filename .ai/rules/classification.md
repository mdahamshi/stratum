---
paths:
  - 'app/Services/Classification/**'
---

# Classification

## One matcher class per §3.1 resolution step
ClassificationEngine::resolve() delegates each §3.1 resolution step to its own class in app/Services/Classification/. Step 1 (ExplicitMetadataMatcher — docker `backup` label + `.backup-policy` file) landed 2026-09-05; steps 2–5 still throw "not yet implemented" so their tests fail loudly, never vacuously pass. Seam shape: step 2's not-implemented guard sits directly in resolve() in §3.1 position (after step 1, before steps 3–5); steps 3–5 share one throwing resolveRemainingSteps(): never. §3.1 order is structural. Landing a later matcher = replace only the slot it owns (the step-2 guard block, or resolveRemainingSteps() wholesale) with a real matcher call — localized swap, never a rewrite of resolve(). Keep ExplicitMetadataMatcher untouched.

## Reason strings: tier + source + raw signal, preserved non-functionally
Every returning Classification sets reason to "EXPLICIT via <source>: <raw value>" — e.g. "EXPLICIT via docker label: hourly", "EXPLICIT via .backup-policy file: persistent". Embed the exact raw signal (label value / file declaration) that fired, never only the resolved data_nature/tier. Cadence values (hourly/daily/weekly) are schedule signal folded into reason for audit only — never consumed by logic. The source columns (Application.metadata.labels / StorageItem.backup_policy_declaration) remain the source of truth; reason is the rendering a future BackupPlanItem.reason / "why was this classified this way" UI will read. Future matchers should follow the same shape: tier + source + the raw signal that fired.