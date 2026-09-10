---
paths:
  - 'app/Services/DiskLayout/**,app/Support/DiskLayoutDiskMapper.php,resources/views/pages/servers/**'
---

# Pages Servers

## Disk Layout Advisory pattern (escalation + idempotent sync + show-page UI)
Disk Layout Advisory: escalation = EscalationResolver (effective nature DERIVED/REGENERATABLE + proxmox_guest + disk match via DiskLayoutDiskMapper). Rows are created idempotently on the server show page mount (syncAdvisories) — existing rows keep their status, so re-scan/re-classify never clobbers DETECTED→SCRIPT_GENERATED progress. UI lives on pages/servers/show (banner + generate + inline script + confirm), not a dedicated route. Script generation is review-only, never auto-executed. 1.4x headroom, pool from host.proxmox_storage_pools (never hardcoded local-lvm except as fallback).
