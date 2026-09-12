## 4 — Disk Layout Advisor (Proxmox wedge)
Read `docs/ui-foundations.md` first if this is a fresh session — this phase needs
the script/code display block and the lifecycle/status stepper components the
foundations doc calls out as worth building once and reusing.

**§4 complete 2026-09-10** (`str-012`). The full advisory loop is in: escalation
resolver → DETECTED advisory created on server-page load (idempotent sync on
mount, safe to re-run after re-scan/re-classify) → generate script (pool from
`host.proxmox_storage_pools`, never hardcoded) → inline review + copy → honest
"confirm run" checkbox → USER_CONFIRMED_RUN. Restore-safety verification stays
in Phase 8.

- [x] Escalation check — `data_nature IN (DERIVED, REGENERATABLE)` +
      `host.is_proxmox_guest` + disk match (`classification-model.md` §4) —
      **done 2026-09-10** (`app/Services/DiskLayout/EscalationResolver.php` +
      `app/Support/DiskLayoutDiskMapper.php`)
- [x] Script generator — hypervisor script (`backup-model.md` §5.1): allocate
      a new disk on the chosen storage pool, size = classified path size +
      headroom multiplier, attach as a new scsi/virtio device with `backup=0`.
      Storage pool name sourced from `host.proxmox_storage_pools` — never
      hardcoded. Reviewable shell script output, never auto-executed —
      **done 2026-09-10** (`app/Services/DiskLayout/ScriptGenerator.php`);
      guest script is a separate method, and the UI gates it behind the
      hypervisor step's confirmation
- [x] Script generator — guest script (`backup-model.md` §5.1): mkfs + mount new
      disk, stop affected containers, rsync cache path to new mount, rebind mount
      into containers, restart containers. **The UI must gate the guest script
      behind explicit confirmation that the hypervisor script ran** — its `mkfs`
      target device won't exist otherwise; hard dependency per §5.1, not a
      suggestion
- [x] Dynamic input sourcing (`backup-model.md` §5.2) — explicit checkpoint: disk
      size computed from `StorageItem.size_bytes` (the `du` measurement already
      gathered at discovery) × headroom multiplier, rounded up — never a fixed
      placeholder like `20G`; storage pool name from `host.proxmox_storage_pools`
      or asked of the user at generation time — never hardcoded to `local-lvm`
- [x] Restore-safety warning on BOTH scripts (`backup-model.md` §5.3) — both the
      hypervisor and guest script end with the restore-safety reminder, not just
      the guest script, since a user may run the hypervisor step, get interrupted,
      and forget the guest step exists; point it at the same restore-safety docs
      `verification-model.md` §3 scores against
- [x] `DiskLayoutAdvisory` status lifecycle wired to script generation /
      user-confirmed-run — **done 2026-09-10** (`generateScript` →
      `SCRIPT_GENERATED` + `generated_at`, `confirmRun` →
      `USER_CONFIRMED_RUN` + `confirmed_run_at`, both in `pages/servers/show`)
- [x] Advisory banner/alert — per `roadmap.md`'s mockup ("⚠ 61 GB of Jellyfin
      cache is on the same disk vzdump backs up..."), surfaced wherever relevant
      (server detail page, or a dedicated advisories list) when a
      `DiskLayoutAdvisory` exists with status `DETECTED`
- [x] "Generate migration script" action — triggers script generation, transitions
      `DiskLayoutAdvisory.status` to `SCRIPT_GENERATED`, displays the script for
      review (per `backup-model.md` §5, "User reviews and runs manually — never
      automatic")
- [x] Script display/download — the script must be genuinely reviewable, not
      just a black-box download; show it inline with syntax highlighting or
      similar, plus a copy/download action — inline `<pre>` block + Alpine
      clipboard copy
- [x] "I've run this" confirmation — transitions status to `USER_CONFIRMED_RUN`
      (`confirmed_run_at` timestamp). This is a manual, honest-system checkbox,
      not a verification — the actual verification is Phase 8's restore-safety
      check
- [x] Two-step script flow follow-up (str-016) — scripts stored split into
      `host_script_content` / `guest_script_content`; `host_confirmed_at`
      nullable timestamp gates the guest step (UI unlocks the guest card +
      confirm-run trigger only after host confirmation). `DiskLayoutAdvisoryStatus`
      enum unchanged. Legacy single-blob rows render as-is in the host card. Pool
      free-text placeholder is now "Enter the zfs or lvm pool name on which we can
      create new volume here". — **done 2026-09-11** (`pages/servers/show`)
      + `confirmHostRun`, tests in `DiskLayoutAdvisoryUiTest`
- [x] Status lifecycle display — show where an advisory sits in its lifecycle
      (`DETECTED → SCRIPT_GENERATED → USER_CONFIRMED_RUN → RESTORE_VERIFIED`,
      or `STALE`) clearly, since a user needs to know if an advisory has gone
      stale and needs re-review

