<?php

namespace App\Services\ConnectionProbe;

use App\Enums\ProxmoxGuestType;

/**
 * Derives Proxmox guest facts from the raw probe signals.
 *
 * Two world-readable signals decide whether the probed host is a Proxmox
 * guest and which kind it is:
 *
 *   - /run/systemd/container — systemd's copy of the $container env var it
 *     received as PID 1, written exactly so unprivileged processes can detect
 *     a container (/proc/1/environ itself is root-only). LXC containers (and
 *     Incus/LXD, which use the LXC runtime) report "lxc"; bare metal and VMs
 *     have no such file, so the command returns empty output.
 *   - /sys/class/dmi/id/sys_vendor — the DMI system vendor, world-readable
 *     via sysfs where dmidecode would need root. Proxmox VMs boot under
 *     QEMU/KVM, so they report "QEMU" (or "KVM"); bare metal reports the
 *     physical vendor (e.g. "Dell Inc."). LXC containers expose no real DMI.
 *
 * LXC is checked first: the container signal is unambiguous, and a QEMU/KVM
 * DMI string can only mean a VM — QEMU guests are never also containers.
 *
 * Storage pools are only gathered for confirmed guests, read out of the same
 * `lsblk -J` output the probe already captures: LVM volume-group names (the
 * segment before the first "-" of any `lvm`-typed device, e.g. "pve" from
 * "pve-root"), ZFS zpool names (a `zpool`-typed device's NAME *is* the pool,
 * e.g. "rpool"), and ZFS zvol names (the segment before the first "/", e.g.
 * "tank" from "tank/data/vm-100-disk-0"). These are the pool identifiers
 * visible from *inside* the guest; Proxmox-side storage names ("local-lvm",
 * "local-zfs") are not, so this returns the underlying VG/ZFS pool where one
 * is visible and an empty list otherwise.
 */
class ProxmoxGuestDetector
{
    /**
     * Derive the three Proxmox facts from the raw probe signals.
     *
     * @return array{is_proxmox_guest: bool, proxmox_guest_type: ProxmoxGuestType|null, proxmox_storage_pools: list<string>|null}
     */
    public static function detect(string $containerSignal, string $dmiVendor, string $lsblk): array
    {
        $guestType = self::detectGuestType($containerSignal, $dmiVendor);

        return [
            'is_proxmox_guest' => $guestType !== null,
            'proxmox_guest_type' => $guestType,
            'proxmox_storage_pools' => $guestType === null ? null : self::storagePools($lsblk),
        ];
    }

    public static function detectGuestType(string $containerSignal, string $dmiVendor): ?ProxmoxGuestType
    {
        if (str_starts_with(trim($containerSignal), 'lxc')) {
            return ProxmoxGuestType::LXC;
        }

        if (preg_match('/qemu|kvm/i', $dmiVendor) === 1) {
            return ProxmoxGuestType::VM;
        }

        return null;
    }

    /**
     * Pool names (LVM VG / ZFS pool) visible from inside the guest.
     *
     * @return list<string>
     */
    public static function storagePools(string $lsblkRaw): array
    {
        $data = json_decode($lsblkRaw, true);
        $devices = is_array($data['blockdevices'] ?? null) ? $data['blockdevices'] : [];

        $pools = [];
        $visit = function (array $nodes) use (&$visit, &$pools): void {
            foreach ($nodes as $node) {
                $name = $node['name'] ?? null;
                $type = $node['type'] ?? null;

                if (is_string($name) && $type === 'lvm') {
                    $vg = explode('-', $name, 2)[0];

                    if ($vg !== '' && ! in_array($vg, $pools, true)) {
                        $pools[] = $vg;
                    }
                }

                if (is_string($name) && $type === 'zpool') {
                    if ($name !== '' && ! in_array($name, $pools, true)) {
                        $pools[] = $name;
                    }
                }

                if (is_string($name) && $type === 'zvol') {
                    $pool = explode('/', $name, 2)[0];

                    if ($pool !== '' && ! in_array($pool, $pools, true)) {
                        $pools[] = $pool;
                    }
                }

                if (is_array($node['children'] ?? null)) {
                    $visit($node['children']);
                }
            }
        };
        $visit($devices);

        sort($pools);

        return $pools;
    }
}
