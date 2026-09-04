---
paths:
  - 'app/Services/ConnectionProbe/**'
---

# Connection Probe

## Proxmox guest detection uses no-sudo sysfs/proc signals, not dmidecode
Phase 1.3 detection: VM = `cat /sys/class/dmi/id/sys_vendor` matches /qemu|kvm/i (world-readable; dmidecode needs root). LXC = `cat /run/systemd/container` starts with 'lxc' — NOT /proc/1/environ (root-only). Both run inside the existing single-session probe; no sudoers rule. Storage pools are parsed from the already-captured `lsblk -J` (lvm VG, zpool name, zvol prefix) — never a new command. Proxmox-side names like "local-lvm" are NOT visible from inside guests; the VG/zpool name is the honest signal.
