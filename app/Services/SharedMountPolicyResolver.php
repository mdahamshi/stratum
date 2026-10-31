<?php

namespace App\Services;

use App\Enums\Policy;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\MountSourceResolver;

/**
 * The shared-mount early step of the backup planner (backup-model.md §1).
 *
 * A `shared_remote` StorageItem is a mount whose bytes live somewhere else —
 * an NFS/CIFS/sshfs export — so the server whose plan we are building is a
 * *consumer* of that data, not its owner. Discovery records that as the
 * `mount_scope` host fact (classification-model.md §2.1); this resolver turns
 * it into the one thing the planner needs to know before it looks at anything
 * else: shared mounts are host-managed and surfaced for review (ASK) by
 * default, regardless of their source host — the consumer must not silently
 * back them up or silently drop them; a decision is required.
 *
 *   shared_remote item, no personal-correction override  → ASK
 *        reason `shared mount from <source> — host-managed; review pending —
 *        prefer backing up at the host, or mark this path Persistent to include
 *        it here` when a source host resolves, else `shared mount —
 *        host-managed; review pending — prefer backing up at the host, or mark
 *        this path Persistent to include it here`
 *   shared_remote item, personal-correction override      → null
 *        (the gate stands down; the normal (data_nature, tier) matrix decides)
 *   non-shared item                                      → null
 *
 * Why this is an early step and not a (data_nature, tier) matrix row: the gate
 * is keyed on where the data lives, which is orthogonal to what the data IS
 * (architecture rule 4). It therefore runs BEFORE BackupPolicyResolver::resolve()
 * and overrides its result, mirroring the NOT_BACKABLE host-fact early step.
 * A personal UserClassificationCorrection that marks the path Persistent is the
 * explicit per-mount opt-in that stands the gate down; every other
 * classification, including an app-declared EXPLICIT one, stays ASK (review
 * pending, blocks finalization). Confidence never influences any of this
 * (rule 5), and the gate never mutates the Classification.
 *
 * The resolver is a pure function: the caller passes the findmnt table and the
 * override flag. No shell, no SSH, no writes (AGENTS rules 1, 2).
 */
class SharedMountPolicyResolver
{
    /**
     * Resolve the shared-mount policy for a StorageItem, or null when the item
     * is not a shared mount, or when the personal-correction override flag
     * stands the shared gate down.
     *
     * @param  array<int, mixed>  $findmnt  the planned server's HostFact.disk_layout['findmnt']
     * @param  bool  $personalCorrectionOverride  true when the item's latest
     *                                            Classification is a personal correction (PERSISTENT × EXPLICIT with
     *                                            the `EXPLICIT via personal correction:` reason prefix)
     */
    public function resolve(StorageItem $item, array $findmnt, bool $personalCorrectionOverride = false): ?SharedMountPolicy
    {
        if ($item->mount_scope !== 'shared_remote') {
            return null;
        }

        if ($personalCorrectionOverride) {
            return null;
        }

        $source = MountSourceResolver::sharedRemoteSourceFor($findmnt, $item);
        $sourceHost = $source === null ? null : MountSourceResolver::hostFrom($source);

        if ($sourceHost === null) {
            return new SharedMountPolicy(
                Policy::ASK,
                'shared mount — host-managed; review pending — prefer backing up at the host, or mark this path Persistent to include it here'
            );
        }

        return new SharedMountPolicy(
            Policy::ASK,
            'shared mount from '.$sourceHost.' — host-managed; review pending — prefer backing up at the host, or mark this path Persistent to include it here'
        );
    }
}
