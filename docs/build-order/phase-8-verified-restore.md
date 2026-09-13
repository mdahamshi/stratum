## 8 — Verified restore + Recovery Score
 Read `docs/ui-foundations.md` first if this is a fresh session — the Recovery
 Score card is explicitly called out there as worth its own real design pass, not
 a one-off inline build.
- [x] Scratch-container restore test (spin up → restore → health check → teardown)
- [x] `RecoveryScoreCalculator` — one test per component in `verification-model.md` §2
- [x] Staleness cap + unknown-data penalty as independent, separately-tested modifiers
- [x] Restore-safety check — VM vs. LXC branching per `verification-model.md` §3
- [x] Regression tests against the two worked examples in §5 (94/100, 41/100)
- [x] The Recovery Score card itself — per `verification-model.md` §5's two
      worked examples (94/100 and 41/100 mockups) and §2's component table.
      Should be legible to a non-technical client at a glance, per `roadmap.md`'s
      explicit framing ("makes this legible to a non-technical client instantly").
- [x] Component-level breakdown — each of the six scored components (backup
      completed, DB dump integrity, persistent volumes, derived-data exclusion,
      restore-safety, verified restore test) shown individually with pass/fail,
      not just the rolled-up number.
- [x] Staleness cap / unknown-data penalty explanation — when either modifier
      applies (per §4), the UI should say so explicitly ("capped at 50 — restore
      not verified within 2x interval"), not just show a lower number with no
      explanation.
- [x] Manual "run verification now" trigger.
- [x] Verification run history.
- [x] Restore-safety check display for Proxmox guests (§3) — VM vs. LXC branch
      result shown clearly, tied to the relevant `DiskLayoutAdvisory` if one
      exists.

