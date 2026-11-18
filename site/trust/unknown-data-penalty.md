# The unknown-data penalty

## Rule

Subtract 1 point per 5% of the plan's covered bytes still classified `UNKNOWN`, capped at −15. The numerator is the plan's UNKNOWN bytes (`unknown_size_bytes`); the denominator is the plan's covered bytes (`total_size_bytes`).

- Spec: `docs/verification-model.md` §4.
- Code: `RecoveryScoreCalculator::calculateUnknownDataPenalty` (`app/Services/Verification/RecoveryScoreCalculator.php:491-508`):
  - `$percent = ($unknownSize / $totalSize) * 100;`
  - `$penalty = min(15, floor($percent / 5));`
  - Returns 0 when `totalSize <= 0` or plan is null.

## Why the denominator is "covered bytes"

Because the denominator is what the plan covers rather than total host storage, the penalty is conservative: when the plan covers only a subset of the host, the UNKNOWN share is measured against a smaller base, so the score lands on the lower side. A host-storage measurement is deferred post-release (`docs/verification-model.md` §4).

## See also

- [The Recovery Score](./recovery-score.md) · [The staleness cap](./staleness-cap.md)
