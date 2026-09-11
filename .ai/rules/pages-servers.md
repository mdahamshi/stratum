---
paths:
  - 'app/Services/DiskLayout/**,app/Support/DiskLayoutDiskMapper.php,resources/views/pages/servers/**'
---

# Pages Servers

## Disk Layout Advisory pattern (escalation + idempotent sync + show-page UI)
Disk Layout Advisory: escalation = EscalationResolver (effective nature DERIVED/REGENERATABLE + proxmox_guest + disk match via DiskLayoutDiskMapper). Rows are created idempotently on the server show page mount (syncAdvisories) — existing rows keep their status, so re-scan/re-classify never clobbers DETECTED→SCRIPT_GENERATED progress. UI lives on pages/servers/show (banner + generate + inline script + confirm), not a dedicated route. Script generation is review-only, never auto-executed. 1.4x headroom, pool from host.proxmox_storage_pools (never hardcoded local-lvm except as fallback).

## Two-step script flow (host/guest split, `host_confirmed_at`)
Since 2026-09-11 (str-016): scripts are stored split into `host_script_content` and `guest_script_content` (the legacy single `script_content` blob is no longer written by new generations — legacy rows render the blob as-is in the Step 1 card; NEVER re-split a legacy blob by the `═` separator heuristically). The SCRIPT_GENERATED card is two stacked cards: Step 1 "Host script — run on the Proxmox host (PVE)" with a `confirmHostRun()` action setting `host_confirmed_at = now()` (idempotent, SCRIPT_GENERATED-only, authorize update); Step 2 "Guest script — run inside the VM/LXC" is locked (disabled/opacity + warning callout) until `host_confirmed_at` is set, at which point the existing confirm-run modal trigger unlocks and `confirmRun()` transitions to USER_CONFIRMED_RUN as before. The frozen `DiskLayoutAdvisoryStatus` enum does not change — `host_confirmed_at` is a gate column on top of it.
