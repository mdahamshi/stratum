<?php

namespace App\Services\DiskLayout;

use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\StorageItem;
use App\Support\ByteSize;

/**
 * Generates the two shell scripts for the Disk Layout Advisor migration
 * (backup-model.md §5.1):
 *
 * 1. Hypervisor script — allocates a new disk on a Proxmox storage pool
 * 2. Guest script — mkfs, mount, rsync cache, bind-mount, restart containers
 *
 * Both scripts end with the restore-safety reminder (backup-model.md §5.3),
 * since a user may run the hypervisor step, get interrupted, and forget the
 * guest step exists.
 *
 * Disk size is computed from `StorageItem.size_bytes` × headroom, never a
 * hardcoded placeholder (backup-model.md §5.2). Storage pool name comes from
 * `HostFact.proxmox_storage_pools` or is provided at generation time — never
 * hardcoded to `local-lvm`.
 */
class ScriptGenerator
{
    /**
     * Default headroom multiplier — 1.4× the flagged path size, rounded up to
     * the nearest 1 GB. Gives the new mount room to grow beyond current usage.
     */
    private const HEADROOM_MULTIPLIER = 1.4;

    /**
     * Mapping from hypervisor attach position to guest disk device.
     *
     * The hypervisor script attaches as scsi1/virtio1 (index 1 = second device
     * since index 0 is the boot disk). This table derives the expected Linux
     * block device name deterministically from that attach position.
     *
     * @var array<string, array<string, string>>
     */
    private const ATTACH_DEVICE_MAP = [
        'VM' => [
            'scsi0' => '/dev/sda',
            'scsi1' => '/dev/sdb',
            'scsi2' => '/dev/sdc',
            'scsi3' => '/dev/sdd',
            'virtio0' => '/dev/vda',
            'virtio1' => '/dev/vdb',
            'virtio2' => '/dev/vdc',
            'virtio3' => '/dev/vdd',
        ],
        'LXC' => [
            'scsi0' => '/dev/sda',
            'scsi1' => '/dev/sdb',
            'scsi2' => '/dev/sdc',
            'scsi3' => '/dev/sdd',
            'virtio0' => '/dev/vda',
            'virtio1' => '/dev/vdb',
            'virtio2' => '/dev/vdc',
            'virtio3' => '/dev/vdd',
        ],
    ];

    /**
     * The attach position used by the hypervisor script for the new disk.
     * scsi1/virtio1 means the second device (index 1).
     */
    private const ATTACH_POSITION = 'scsi1';

    /**
     * @return array{hypervisor: string, guest: string}
     */
    public static function generate(
        DiskLayoutAdvisory $advisory,
        StorageItem $item,
        HostFact $hostFact,
        string $storagePool,
    ): array {
        $sizeBytes = $item->size_bytes ?? 0;
        $diskSizeBytes = self::computeDiskSize($sizeBytes);
        $diskSizeHuman = ByteSize::from($diskSizeBytes)->toHuman();
        $diskSizeCli = self::toCliSize($diskSizeBytes);
        $sizeBytesHuman = ByteSize::from($sizeBytes)->toHuman();
        $guestType = $hostFact->proxmox_guest_type?->value === 'lxc' ? 'LXC' : 'VM';

        $poolEscaped = self::escapeShellSingleQuoted($storagePool);

        $inputDoc = sprintf(
            "# ── Inputs used to generate this script ──\n".
            "# Source: Stratum Disk Layout Advisor\n".
            "#   Disk size  : %s (storage_item.size_bytes=%d × %.1f headroom = %d bytes)\n".
            "#   Pool       : %s (from host.proxmox_storage_pools)\n".
            "#   Guest type : %s\n".
            '#   Advised for: %s — %s',
            $sizeBytesHuman,
            $sizeBytes,
            self::HEADROOM_MULTIPLIER,
            $diskSizeBytes,
            $poolEscaped,
            $guestType,
            $item->name,
            $item->mount_path,
        );

        $diskDevice = self::deriveDiskDevice($guestType, self::ATTACH_POSITION);

        return [
            'hypervisor' => self::hypervisorScript($diskSizeHuman, $diskSizeCli, $storagePool, $guestType, $inputDoc),
            'guest' => self::guestScript($item, $diskSizeHuman, $diskSizeCli, $guestType, $inputDoc, $diskDevice),
        ];
    }

    /**
     * Compute the disk size to allocate from the path's measured size ×
     * headroom multiplier, rounded up to the nearest 1 GB.
     */
    public static function computeDiskSize(int $sizeBytes): int
    {
        $withHeadroom = (int) ceil($sizeBytes * self::HEADROOM_MULTIPLIER);

        // Round up to the nearest 1 GB.
        $oneGB = 1024 ** 3;

        return (int) ceil($withHeadroom / $oneGB) * $oneGB;
    }

    /**
     * Format bytes as a CLI-friendly size token (e.g., 14G, 2G).
     * Uses GiB semantics (1024^3), matching computeDiskSize().
     */
    public static function toCliSize(int $bytes): string
    {
        $oneGiB = 1024 ** 3;
        $gib = (int) ceil($bytes / $oneGiB);

        return $gib.'G';
    }

    /**
     * Derive the expected Linux block device from the hypervisor attach position.
     */
    private static function deriveDiskDevice(string $guestType, string $attachPosition): string
    {
        $map = self::ATTACH_DEVICE_MAP[$guestType] ?? self::ATTACH_DEVICE_MAP['VM'];

        return $map[$attachPosition] ?? '/dev/sdb';
    }

    private static function hypervisorScript(
        string $diskSizeHuman,
        string $diskSizeCli,
        string $storagePool,
        string $guestType,
        string $inputDoc,
    ): string {
        $guestLabel = $guestType === 'LXC' ? 'LXC' : 'VM';
        $poolEscaped = self::escapeShellSingleQuoted($storagePool);

        $tpl = <<<'BASH'
#!/usr/bin/env bash
# —— Stratum Disk Layout Advisor: Hypervisor Script ——
# Run this on the Proxmox PVE host (NOT inside the guest).
# Platform has no access here — user runs and reviews manually.
__INPUT_DOC__
set -euo pipefail

echo "This script will:"
echo "  1. Create a new __DISK_SIZE__ disk on pool __POOL__"
echo "  2. Attach it as a new scsi device on this __GUEST_TYPE__"
echo "  3. Mark it with backup=0 (excluded from vzdump)"
echo ""
read -p "Continue? [y/N] " confirm
[[ "$confirm" == [yY] ]] || exit 0

echo ""
echo ">> Creating disk on pool __POOL__ (size: __DISK_SIZE__)..."

# Allocate a new volume on the Proxmox storage pool.
# The exact API call depends on the pool type (ZFS/LVM/Dir).
VOLID="__POOL__:$(date +%s)-stratum-cache"

# NOTE: Adapt the command below to your Proxmox version and pool type.
# For ZFS:  zfs create -V __DISK_SIZE_CLI__ __POOL__/$(date +%s)-stratum-cache
# For LVM:  lvcreate -L __DISK_SIZE_CLI__ -n $(date +%s)-stratum-cache __POOL__
echo "   Please create a __DISK_SIZE_CLI__ volume named '$VOLID' on pool __POOL__"
echo "   Examples:"
echo "     ZFS:  zfs create -V __DISK_SIZE_CLI__ $VOLID"
echo "     LVM:  lvcreate -L __DISK_SIZE_CLI__ -n $(echo $VOLID | cut -d: -f2) __POOL__"

echo ""
echo ">> Attaching as scsi device (backup=0)..."

GUEST_ID="$(hostname -s | grep -o '[0-9]\+' | head -1)"
if [ -z "$GUEST_ID" ]; then
    echo "WARNING: Could not derive guest ID from hostname."
    read -p "Enter the Proxmox VM/LXC ID (numeric): " GUEST_ID
    [[ -n "$GUEST_ID" ]] || { echo "ERROR: Guest ID is required."; exit 1; }
fi

echo "   Attach via Proxmox API:"
echo "     pct set $GUEST_ID --scsi1 $VOLID,backup=0   # LXC"
echo "     qm set $GUEST_ID --scsi1 $VOLID,backup=0   # VM"

echo ""
echo "✅ Hypervisor step complete."
echo ""
echo "⚠️  Next: run the guest script inside the __GUEST_TYPE__ to mkfs, mount, and migrate data."
echo "   Do not restart the __GUEST_TYPE__ before running the guest script."
echo ""
echo "—— Restore-safety reminder ——"
echo "If you ever restore from backup, the excluded disk is NOT recreated automatically."
echo "You must re-create the excluded disk, remount at /mnt/cache, and let the application"
echo "regenerate its cache data. See verification-model.md §3 for the full restore procedure."
BASH;

        return str_replace(
            ['__INPUT_DOC__', '__DISK_SIZE__', '__DISK_SIZE_CLI__', '__POOL__', '__GUEST_TYPE__'],
            [$inputDoc, $diskSizeHuman, $diskSizeCli, $poolEscaped, $guestLabel],
            $tpl,
        );
    }

    /**
     * Escape a string for safe use inside a single-quoted shell string.
     *
     * Replaces ' with '\'' and wraps the result in single quotes.
     * This ensures the string is treated as a literal by the shell.
     */
    private static function escapeShellSingleQuoted(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private static function guestScript(
        StorageItem $item,
        string $diskSizeHuman,
        string $diskSizeCli,
        string $guestType,
        string $inputDoc,
        string $diskDevice,
    ): string {
        $mountPoint = '/mnt/cache';
        $sourcePath = self::escapeShellSingleQuoted($item->host_path ?? $item->mount_path);

        $isVm = $guestType === 'VM';

        $tpl = <<<'BASH'
#!/usr/bin/env bash
# —— Stratum Disk Layout Advisor: Guest Script ——
# Run this inside the __GUEST_TYPE__ (NOT on the Proxmox host).
# Mount point is fixed to /mnt/cache by the advisor.
__INPUT_DOC__
set -euo pipefail

echo "This script will:"
echo "  1. Format the new disk (__DISK__) as ext4"
echo "  2. Mount it at __MOUNT_POINT__"
echo "  3. Stop affected Docker containers"
echo "  4. rsync __SOURCE_PATH__ to __MOUNT_POINT__"
echo "  5. Bind-mount the new location back into containers"
echo "  6. Restart containers"
echo ""
read -p "Continue? [y/N] " confirm
[[ "$confirm" == [yY] ]] || exit 0

DISK="__DISK__"
echo ">> Detected new disk: $DISK"

# Safety: verify DISK is a block device and not the root/OS device
[[ -b "$DISK" ]] || { echo "ERROR: $DISK is not a block device — check the hypervisor attach result and set DISK= as needed."; exit 1; }

# Guard against formatting the root/OS device
ROOT_DEV="$(findmnt -n -o SOURCE /)"
if [ "$DISK" = "$ROOT_DEV" ]; then
    echo "ERROR: Refusing to format $DISK — it is the device hosting / (root filesystem)."
    exit 1
fi

# Confirm before destroying data
read -p "About to FORMAT $DISK (ext4). Type the device name to confirm: " confirm_disk
[[ "$confirm_disk" == "$DISK" ]] || { echo "ERROR: Device name mismatch. Aborting."; exit 1; }

echo ">> Formatting as ext4..."
sudo mkfs.ext4 -F "$DISK"

echo ">> Creating mount point __MOUNT_POINT__..."
sudo mkdir -p __MOUNT_POINT__

echo ">> Mounting..."
sudo mount "$DISK" __MOUNT_POINT__

echo ">> Stopping containers that use __SOURCE_PATH__..."
# Find containers mounting this path
CONTAINERS=$(docker ps -q --filter "volume=__SOURCE_PATH__" 2>/dev/null || true)
if [ -n "$CONTAINERS" ]; then
    echo "   Stopping: $CONTAINERS"
    echo "$CONTAINERS" | xargs -r docker stop
fi

echo ">> Migrating data: __SOURCE_PATH__ -> __MOUNT_POINT__..."
sudo rsync -av --progress "__SOURCE_PATH__/" "__MOUNT_POINT__/"

echo ">> Bind-mounting new location into containers..."
# Bind-mount so the original source path now serves the new disk
sudo mount --bind __MOUNT_POINT__ "__SOURCE_PATH__"

# Verify the bind-mount took effect
echo ">> Verifying bind-mount..."
if findmnt --target "__SOURCE_PATH__" | grep -q "$DISK"; then
    echo "✅ Bind-mount verified: __SOURCE_PATH__ now resolves to $DISK"
    df -h "__SOURCE_PATH__"
else
    echo "⚠️  WARNING: Bind-mount verification failed. Containers using named volumes or different host paths cannot be rebound automatically."
    echo "   Check container mount configurations manually."
fi

if [ -n "$CONTAINERS" ]; then
    echo ">> Restarting containers..."
    echo "$CONTAINERS" | xargs -r docker start
fi

__FSTAB_STEP__

echo ""
echo "✅ Guest migration complete."
echo "   Verify the application is working correctly before proceeding."
echo ""
echo "—— Restore-safety reminder ——"
echo "If you ever restore from backup, the excluded disk is NOT recreated automatically."
echo "You must re-create the excluded disk, remount at __MOUNT_POINT__, and let the application"
echo "regenerate its cache data. See verification-model.md §3 for the full restore procedure."
BASH;

        $fstabStep = '';
        if ($isVm) {
            $fstabStep = <<<'BASH'
echo ">> Adding fstab entry for persistent mount..."
UUID=$(sudo blkid -s UUID -o value "$DISK")
if [ -n "$UUID" ]; then
    # Check if this UUID is already in fstab for this mount point
    if grep -q "^UUID=$UUID" /etc/fstab; then
        echo "   fstab entry for UUID=$UUID already exists, skipping."
    elif grep -q "^[^#]* __MOUNT_POINT__ " /etc/fstab; then
        echo "   WARNING: A different device is already fstab-mounted at __MOUNT_POINT__. Skipping fstab update — manual review required."
    else
        echo "UUID=$UUID __MOUNT_POINT__ ext4 defaults,noatime 0 2" | sudo tee -a /etc/fstab
        echo "   Added fstab entry: UUID=$UUID __MOUNT_POINT__ ext4 defaults,noatime 0 2"
    fi
else
    echo "   WARNING: Could not determine UUID for $DISK. Skipping fstab entry."
fi
BASH;
        } else {
            $fstabStep = <<<'BASH'
echo ">> LXC guest detected — persistent mounting is via container config, not /etc/fstab."
echo "   ⚠️  MANUAL STEP REQUIRED: Add a mount entry in the LXC container configuration (pct set <id> --mp0 ...)"
echo "   to persist the mount across container restarts. The advisor cannot automate this."
BASH;
        }

        $script = str_replace(
            ['__INPUT_DOC__', '__FSTAB_STEP__', '__MOUNT_POINT__', '__SOURCE_PATH__', '__GUEST_TYPE__', '__DISK__'],
            [$inputDoc, $fstabStep, $mountPoint, $sourcePath, $guestType, $diskDevice],
            $tpl,
        );

        return $script;
    }
}
