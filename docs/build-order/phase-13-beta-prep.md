## 13 — Beta prep
Read `docs/ui-foundations.md` first if this is a fresh session — the metrics
dashboard likely needs a chart component, which is explicitly flagged there as a
Flux-Pro-or-alternative decision point, not something to build blind.
- [ ] Metrics instrumentation (classification accuracy, backup size reduction, RTO, etc.
      per `roadmap.md` "Metrics that matter in beta")
- [ ] Simple internal metrics dashboard — classification accuracy (UNKNOWN rate
      trend, using Phase 3's plan-diffing work), backup size reduction, restore
      success rate, verified-restore pass rate (per `roadmap.md`'s "Metrics that
      matter in beta" list). This can be minimal/internal-only — it's for you to
      watch beta health, not a polished customer-facing feature.

---

