# The staleness cap

## Rule

When the latest passed verified-restore test is older than twice the scheduled test interval - or no test has ever passed - the total score is capped at 50 no matter how well every other component scores. A clean checksum alone must never read as "safe."

- Spec: `docs/verification-model.md` §4.
- Code: `RecoveryScoreCalculator::checkStalenessCap` (`app/Services/Verification/RecoveryScoreCalculator.php:474-489`); multiplier from `config/verification.php` (`staleness_multiplier` default 2, line 25; `restore_test_interval_minutes` default 10080, line 16). Window computed via `VerificationCadence::stalenessWindowMinutes` (`app/Services/Verification/VerificationCadence.php:26-30`).

## Behavior

- No passed restore test ever → cap applies (`latestCompletedRestoreTest === null` → `true`, `:478-480`).
- Latest passed run older than `restoreTestIntervalMinutes × staleness_multiplier` minutes → cap applies (`:482-484`).
- Otherwise → no cap; full weighted sum stands.

The cap is applied as `min($total, 50)` in `applyModifiers` (`:462-464`).

## See also

- [The Recovery Score](./recovery-score.md) · [The unknown-data penalty](./unknown-data-penalty.md)
