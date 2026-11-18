# The unknown-data penalty

## Rule

Subtract 1 point per 5% of the plan's covered bytes still classified `UNKNOWN`, capped at −15. The numerator is the plan's UNKNOWN bytes (`unknown_size_bytes`); the denominator is the plan's covered bytes (`total_size_bytes`).

- Spec: `docs/verification-model.md` §4.
- Code: `RecoveryScoreCalculator::calculateUnknownDataPenalty` (`app/Services/Verification/RecoveryScoreCalculator.php:491-508`):
  - `$percent = ($unknownSize / $totalSize) * 100;`
  - `$penalty = min(15, floor($percent / 5));`
  - Returns 0 when `totalSize <= 0` or plan is null.

## Why the denominator is "covered bytes"

The penalty measures `UNKNOWN` bytes against the plan's covered bytes, not all host storage - so the smaller the covered base, the larger the UNKNOWN share reads, and the score errs low. Measuring against full host storage is deferred post-release (`docs/verification-model.md` §4).

## See also

- [The Recovery Score](./recovery-score.md) · [The staleness cap](./staleness-cap.md)
