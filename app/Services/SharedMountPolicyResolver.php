<?php

namespace App\Services;

use App\Enums\Policy;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\MountSourceResolver;
use Illuminate\Support\Collection;

/**
 * The shared-mount early step of the backup planner (backup-model.md §1).
 *
 * A `shared_remote` StorageItem is a mount whose bytes live somewhere else —
 * an NFS/CIFS/sshfs export — so the server whose plan we are building is a
 * *consumer* of that data, not its owner. Discovery records that as the
 * `mount_scope` host fact (classification-model.md §2.1); this resolver turns
 * it into the one thing the planner needs to know before it looks at anything
 * else: whose data is this?
 *
 *   source host is a Stratum server  → EXCLUDE, "shared from <source>, backed up at owner"
 *                                      (the owning server's plan backs it up, once)
 *   source host is anything else    → ASK, blocks finalization, review pending
 *   source host cannot be resolved  → ASK (never a silent EXCLUDE — an
 *                                      unresolvable source might be a Stratum
 *                                      server we failed to match)
 *
 * Why this is an early step and not a (data_nature, tier) matrix row: the gate
 * is keyed on where the data lives, which is orthogonal to what the data IS
 * (architecture rule 4). It therefore runs BEFORE BackupPolicyResolver::resolve()
 * and overrides its result, mirroring the NOT_BACKABLE host-fact early step —
 * a user-corrected PERSISTENT×EXPLICIT classification on a shared mount is
 * still EXCLUDE here, because backing it up from every consumer is exactly the
 * N-times duplication the gate exists to prevent. Confidence never influences
 * any of this (rule 5), and the gate never mutates the Classification.
 *
 * Owner matching rule: the mount's source host is compared, case-insensitively
 * and in full, against the `name` and `hostname` of the servers belonging to
 * the SAME user as the server being planned. Scoping to one user is deliberate —
 * a mount source that happens to share a name with an unrelated tenant's
 * server must not silently drop the data, and "resolve to a Stratum server"
 * only has a safe meaning inside the account that owns the plan.
 *
 * The resolver is a pure function: the caller passes the findmnt table and the
 * candidate owner servers, both loaded once per plan build. No shell, no SSH,
 * no writes (AGENTS rules 1, 2).
 */
class SharedMountPolicyResolver
{
    /**
     * Resolve the shared-mount policy for a StorageItem, or null when the item
     * is not a shared mount and the normal matrix lookup applies.
     *
     * @param  array<int, mixed>  $findmnt  the planned server's HostFact.disk_layout['findmnt']
     * @param  Collection<int, Server>  $ownerServers  the same user's servers, pre-loaded once per build
     */
    public function resolve(StorageItem $item, array $findmnt, Collection $ownerServers): ?SharedMountPolicy
    {
        if ($item->mount_scope !== 'shared_remote') {
            return null;
        }

        $source = MountSourceResolver::sharedRemoteSourceFor($findmnt, $item);
        $sourceHost = $source === null ? null : MountSourceResolver::hostFrom($source);

        if ($sourceHost === null) {
            // No shared-remote findmnt entry, no source string, or a source with
            // no host in it. We cannot claim the owner backs it up, so ask — an
            // unresolvable source is never an EXCLUDE.
            return new SharedMountPolicy(
                Policy::ASK,
                'shared mount, source host unresolved — review pending'
            );
        }

        if ($this->isOwnedBy($sourceHost, $ownerServers)) {
            return new SharedMountPolicy(
                Policy::EXCLUDE,
                'shared from '.$sourceHost.', backed up at owner'
            );
        }

        return new SharedMountPolicy(
            Policy::ASK,
            'shared from '.$sourceHost.', source is not a Stratum server'
        );
    }

    /**
     * True when the mount's source host is one of the account's servers,
     * matched in full (case-insensitively) against name or hostname.
     *
     * Full-string equality, never a substring: 'nas' must not claim
     * 'nas01-backup', and vice versa.
     *
     * @param  Collection<int, Server>  $ownerServers
     */
    private function isOwnedBy(string $sourceHost, Collection $ownerServers): bool
    {
        return $ownerServers->contains(function (Server $server) use ($sourceHost): bool {
            foreach ([$server->name, $server->hostname] as $candidate) {
                if (strcasecmp($candidate, $sourceHost) === 0) {
                    return true;
                }
            }

            return false;
        });
    }
}
