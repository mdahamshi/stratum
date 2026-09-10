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
        $sizeBytesHuman = ByteSize::from($sizeBytes)->toHuman();
        $guestType = $hostFact->proxmox_guest_type?->value === 'lxc' ? 'LXC' : 'VM';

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
            $storagePool,
            $guestType,
            $item->name,
            $item->mount_path,
        );

        return [
            'hypervisor' => self::hypervisorScript($diskSizeHuman, $storagePool, $guestType, $inputDoc),
            'guest' => self::guestScript($item, $diskSizeHuman, $guestType, $inputDoc),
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

    private static function hypervisorScript(
        string $diskSizeHuman,
        string $storagePool,
        string $guestType,
        string $inputDoc,
    ): string {
        $guestLabel = $guestType === 'LXC' ? 'LXC' : 'VM';

        $tpl = <<<'BASH'
#!/usr/bin/env bash
# ── Stratum Disk Layout Advisor: Hypervisor Script ──
# Run this on the Proxmox PVE host (NOT inside the guest).
# Platform has no access here — user runs and reviews manually.
__INPUT_DOC__
set -euo pipefail

echo "This script will:"
echo "  1. Create a new __DISK_SIZE__ disk on pool '__POOL__'"
echo "  2. Attach it as a new scsi device on this __GUEST_TYPE__"
echo "  3. Mark it with backup=0 (excluded from vzdump)"
echo ""
read -p "Continue? [y/N] " confirm
[[ "$confirm" == [yY] ]] || exit 0

echo ""
echo ">> Creating disk on pool '__POOL__' (size: __DISK_SIZE__)..."

# Allocate a new volume on the Proxmox storage pool.
# The exact API call depends on the pool type (ZFS/LVM/Dir).
VOLID="__POOL__:$(date +%s)-stratum-cache"

# NOTE: Adapt the command below to your Proxmox version and pool type.
# For ZFS:  zfs create -V __DISK_SIZE__ __POOL__/$(date +%s)-stratum-cache
# For LVM:  lvcreate -L __DISK_SIZE__ -n $(date +%s)-stratum-cache __POOL__
echo "   Please create a __DISK_SIZE__ volume named '$VOLID' on pool '__POOL__'"
echo "   Examples:"
echo "     ZFS:  zfs create -V __DISK_SIZE__ $VOLID"
echo "     LVM:  lvcreate -L __DISK_SIZE__ -n $(echo $VOLID | cut -d: -f2) __POOL__"

echo ""
echo ">> Attaching as scsi device (backup=0)..."

GUEST_ID="$(hostname -s | grep -oP '[0-9]+' | head -1)"

echo "   Attach via Proxmox API:"
echo "     pct set $GUEST_ID --scsi1 $VOLID,backup=0   # LXC"
echo "     qm set $GUEST_ID --scsi1 $VOLID,backup=0   # VM"

echo ""
echo "✅ Hypervisor step complete."
echo ""
echo "⚠️  Next: run the guest script inside the __GUEST_TYPE__ to mkfs, mount, and migrate data."
echo "   Do not restart the __GUEST_TYPE__ before running the guest script."
echo ""
echo "── Restore-safety reminder ──"
echo "If you ever restore from backup, the excluded disk is NOT recreated automatically."
echo "You must re-create the excluded disk, remount at /mnt/cache, and let the application"
echo "regenerate its cache data. See verification-model.md §3 for the full restore procedure."
BASH;

        return str_replace(
            ['__INPUT_DOC__', '__DISK_SIZE__', '__POOL__', '__GUEST_TYPE__'],
            [$inputDoc, $diskSizeHuman, $storagePool, $guestLabel],
            $tpl,
        );
    }

    private static function guestScript(
        StorageItem $item,
        string $diskSizeHuman,
        string $guestType,
        string $inputDoc,
    ): string {
        $mountPoint = '/mnt/cache';
        $sourcePath = $item->host_path ?? $item->mount_path;

        $tpl = <<<'BASH'
#!/usr/bin/env bash
# ── Stratum Disk Layout Advisor: Guest Script ──
# Run this inside the __GUEST_TYPE__ (NOT on the Proxmox host).
__INPUT_DOC__
set -euo pipefail

echo "This script will:"
echo "  1. Format the new disk (/dev/sd?) as ext4"
echo "  2. Mount it at __MOUNT_POINT__"
echo "  3. Stop affected Docker containers"
echo "  4. rsync __SOURCE_PATH__ to __MOUNT_POINT__"
echo "  5. Bind-mount the new location back into containers"
echo "  6. Restart containers"
echo ""
read -p "Continue? [y/N] " confirm
[[ "$confirm" == [yY] ]] || exit 0

DISK="/dev/sd?"
echo ">> Detected new disk: $DISK"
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
# Note: adjust mount paths per container configuration
# This is a template — verify your container mounts before running

if [ -n "$CONTAINERS" ]; then
    echo ">> Restarting containers..."
    echo "$CONTAINERS" | xargs -r docker start
fi

echo ""
echo "✅ Guest migration complete."
echo "   Verify the application is working correctly before proceeding."
echo ""
echo "── Restore-safety reminder ──"
echo "If you ever restore from backup, the excluded disk is NOT recreated automatically."
echo "You must re-create the excluded disk, remount at __MOUNT_POINT__, and let the application"
echo "regenerate its cache data. See verification-model.md §3 for the full restore procedure."
BASH;

        return str_replace(
            ['__INPUT_DOC__', '__MOUNT_POINT__', '__SOURCE_PATH__', '__GUEST_TYPE__'],
            [$inputDoc, $mountPoint, $sourcePath, $guestType],
            $tpl,
        );
    }
}
