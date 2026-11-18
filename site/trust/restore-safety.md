# Restore-safety (Proxmox VM vs LXC)

This check exists because an excluded disk is not recreated from an empty state automatically or consistently across VM vs. LXC, and LXC mount points can be wiped on restore. It only runs as part of a verified restore test on a host with an escalated cache path — not a standing daily check.

## Branching on `proxmox_guest_type`

The check branches on the advisory's `proxmox_guest_type` field (mirrored host fact, `app/Models/DiskLayoutAdvisory.php:18,32,81`; `app/Models/HostFact.php:21,34,59`):

- **VM** (`ProxmoxGuestType::VM`): pass = no excluded path leaked into the restored tree **AND** the stack's application service health check passed. Code: `RestoreSafetyChecker::evaluateVm` (`app/Services/Verification/RestoreSafetyChecker.php:54-71`).
- **LXC** (`ProxmoxGuestType::LXC`): pass = no excluded path leaked into the restored tree **AND** the mount outcome is `SURVIVED` or `RECREATED_PER_PROCEDURE`. Mount absent + unhealthy = `SILENTLY_WIPED`. Code: `RestoreSafetyChecker::evaluateLxc` (`app/Services/Verification/RestoreSafetyChecker.php:73-107`).

## Outcomes

- `NEUTRAL` when no escalated advisory is present (not applicable).
- `FAIL` when guest type is unknown (fail-closed; never neutral, which would fold 10 safe points).
- `PASS` / `FAIL` otherwise, per the branch above.

## Persisted hook

`DiskLayoutAdvisory.last_restore_safety_result_id` is the persisted hook the score reads (`docs/verification-model.md` §3; `app/Models/DiskLayoutAdvisory.php`). The Recovery Score's restore-safety component is `10` when the run passed, else `0` (or `null`/folded when no escalated advisory). Code: `RecoveryScoreCalculator::restoreSafetyScore` (`app/Services/Verification/RecoveryScoreCalculator.php:181-205`).

## See also

- [`docs/verification-model.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/verification-model.md) §3.
- [The Recovery Score](./recovery-score.md) · [Disk Layout Advisor](../advanced/proxmox-disk-layout-advisor.md)
