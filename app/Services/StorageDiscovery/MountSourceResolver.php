<?php

namespace App\Services\StorageDiscovery;

use App\Models\StorageItem;

/**
 * Reads the RESOLVED SOURCE of a discovered mount out of the persisted
 * `findmnt -J` table (HostFact.disk_layout['findmnt'], stored verbatim by
 * DiskLayoutParser).
 *
 * Two facts come out of the same lookup, and both are facts — no
 * data_nature/tier/policy judgment happens here (that is classification and
 * planning territory):
 *
 *   1. `backing()` — the fstype + source string of the deepest findmnt entry
 *      covering a StorageItem's host_path. This is the same deepest-target
 *      (longest prefix) rule StorageDiscoveryService::mountScopeFor() uses to
 *      derive `mount_scope`, so both agree on which filesystem backs a given
 *      bind path.
 *   2. `hostFrom()` — the host part of a mount source string, in the shapes
 *      findmnt reports for the shared-remote fstypes:
 *
 *        nfs / nfs4      192.168.1.100:/tank/data      -> 192.168.1.100
 *        cifs / smb2/3   //nas01/tank                  -> nas01
 *        fuse.sshfs      backup@nas01:/tank/data        -> nas01
 *        fuse.sshfs      //backup@nas01/tank/data       -> nas01
 *
 * `host_path` is deliberately NOT the input: a shared_remote item's host_path
 * is the LOCAL bind path the container mounts through (e.g. /mnt/tank/data),
 * not the remote source. Only the findmnt entry's `source` carries the export
 * the bytes actually live on.
 *
 * Per AGENTS rule 2 nothing here shells out or SSHes — it parses the host
 * output already persisted at probe time.
 */
class MountSourceResolver
{
    /**
     * The fstypes that make a mount `shared_remote` (classification-model.md
     * §2.1). The exporting host's own filesystem — zfs, ext4, xfs, btrfs,
     * tmpfs — stays `local`.
     *
     * @var list<string>
     */
    public const SHARED_REMOTE_FSTYPES = [
        'nfs', 'nfs4', 'cifs', 'smb2', 'smb3', '9p', 'virtiofs', 'fuse.sshfs',
    ];

    /**
     * True when an fstype means the mount's bytes live on another host.
     */
    public static function isSharedRemote(string $fstype): bool
    {
        return in_array(strtolower($fstype), self::SHARED_REMOTE_FSTYPES, true);
    }

    /**
     * The fstype and source string of the findmnt entry backing a host path.
     *
     * Picks the deepest matching mount target (longest prefix) so nested
     * mounts like /mnt (ext4) → /mnt/tank (nfs) resolve to the nfs entry for a
     * host path of /mnt/tank/data. Entries with an empty fstype are ignored
     * (same rule as mountScopeFor — an unknown fstype is not a backing
     * filesystem we can reason about). Entries whose fstype is `autofs`
     * (case-insensitive) are also ignored: an automounter trigger is not the
     * backing filesystem, and findmnt lists the trigger and the real mount
     * (e.g. nfs4) at the same target, so the real fstype decides.
     *
     * @param  array<int, mixed>  $findmnt  HostFact.disk_layout['findmnt']
     * @param  string|null  $hostPath  StorageItem.host_path
     * @return array{fstype: string, source: string}|null null when nothing covers the path
     */
    public static function backing(array $findmnt, ?string $hostPath): ?array
    {
        if ($hostPath === null) {
            return null;
        }

        $best = null;
        $bestTargetLength = -1;

        foreach (MountTypeDetector::flatten($findmnt) as $entry) {
            $fstype = $entry['fstype'] ?? '';
            $target = $entry['target'] ?? '';

            if ($fstype === '' || strtolower((string) $fstype) === 'autofs' || ! self::isWithin((string) $target, $hostPath)) {
                continue;
            }

            $targetLength = strlen((string) $target);
            if ($targetLength > $bestTargetLength) {
                $bestTargetLength = $targetLength;
                $best = [
                    'fstype' => strtolower((string) $fstype),
                    'source' => (string) ($entry['source'] ?? ''),
                ];
            }
        }

        return $best;
    }

    /**
     * The findmnt source string backing a StorageItem's host_path, or null.
     *
     * @param  array<int, mixed>  $findmnt  HostFact.disk_layout['findmnt']
     */
    public static function sourceFor(array $findmnt, StorageItem $item): ?string
    {
        $backing = self::backing($findmnt, $item->host_path);

        return $backing === null || $backing['source'] === '' ? null : $backing['source'];
    }

    /**
     * The findmnt source of the SHARED REMOTE filesystem backing a host path,
     * or null when the deepest match is a local filesystem (or there is none).
     *
     * Narrower than sourceFor() on purpose: for a shared_remote item the
     * deepest entry is a remote fstype, but a reader must not turn a local
     * parent's device path (/dev/sda1 for the root mount) into a "source host"
     * — a device is not a host, and an unresolvable source is an ASK, not a
     * fabricated claim about who owns the data.
     *
     * @param  array<int, mixed>  $findmnt  HostFact.disk_layout['findmnt']
     */
    public static function sharedRemoteSourceFor(array $findmnt, StorageItem $item): ?string
    {
        $backing = self::backing($findmnt, $item->host_path);

        if ($backing === null || $backing['source'] === '' || ! self::isSharedRemote($backing['fstype'])) {
            return null;
        }

        return $backing['source'];
    }

    /**
     * Extract the host from a mount source string, or null when the string
     * carries no host.
     *
     * Only the two remote shapes findmnt reports are recognized:
     *   `//host/share`  (cifs, smb*, and sshfs in its UNC form)
     *   `host:/path`    (nfs, nfs4, and sshfs' `user@host:/path` form)
     * Anything else — a bare `/dev/sda1`, a `zpool/data` dataset, an fstype
     * name recorded as the 9p source — is a local path, not a source host, and
     * yields null so the caller asks instead of guessing.
     */
    public static function hostFrom(string $source): ?string
    {
        $source = trim($source);

        if ($source === '') {
            return null;
        }

        if (str_starts_with($source, '//')) {
            // UNC form: //host/share, //user@host/share
            $authority = explode('/', ltrim($source, '/'), 2)[0];
        } elseif (str_contains($source, ':')) {
            // Colon form: host:/path, user@host:/path
            $authority = explode(':', $source, 2)[0];
        } else {
            return null;
        }

        // Drop any login prefix: backup@nas01 -> nas01
        if (str_contains($authority, '@')) {
            $authority = explode('@', $authority, 2)[1];
        }

        $authority = trim($authority);

        return $authority === '' ? null : $authority;
    }

    /**
     * True when a path belongs to a mount target's subtree (or is the target itself).
     */
    private static function isWithin(string $mountTarget, string $path): bool
    {
        if ($mountTarget === '') {
            return false;
        }

        $target = rtrim($mountTarget, '/');

        if ($target === '') {
            return str_starts_with($path, '/');
        }

        return $path === $target || str_starts_with($path, $target.'/');
    }
}
