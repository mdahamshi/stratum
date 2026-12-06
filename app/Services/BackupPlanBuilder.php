<?php

namespace App\Services;

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Backup\BackupExclusionResolver;
use App\Services\Backup\BackupExclusionSet;
use App\Services\Classification\ClassificationResolution;
use App\Services\StorageDiscovery\MountSourceResolver;
use App\Support\LocalTime;
use Illuminate\Support\Facades\DB;

/**
 * The ONE place a backup plan and its items are produced from a server's
 * classifications. Mirrors ClassificationRunner: real data, never mocked,
 * single builder, no fat models.
 *
 * See backup-model.md §1 and §1.1 for the full specification.
 */
class BackupPlanBuilder
{
    public function __construct(
        protected BackupPolicyResolver $resolver,
        protected SharedMountPolicyResolver $sharedMounts,
        protected BackupExclusionResolver $exclusionResolver,
    ) {}

    /**
     * Build a backup plan for the given server.
     *
     * @return BackupPlan The saved plan with items loaded.
     */
    public function build(Server $server): BackupPlan
    {
        return DB::transaction(function () use ($server) {
            $previousPlan = BackupPlan::where('server_id', $server->id)
                ->latest('id')
                ->first();

            $plan = BackupPlan::create([
                'server_id' => $server->id,
                'previous_plan_id' => $previousPlan?->id,
                'name' => 'Backup plan for '.$server->name.' — '.LocalTime::format(now(), 'Y-m-d H:i', $server->user),
                'generated_at' => now(),
                'total_size_bytes' => 0,
                'required_size_bytes' => 0,
                'excluded_size_bytes' => 0,
                'review_size_bytes' => 0,
                'unknown_size_bytes' => 0,
            ]);

            // The new plan supersedes the previous one's schedule (P1-8): a
            // rebuild must never leave the older plan schedulable, or the
            // nightly scheduler fires restic runs against a plan set the user
            // already replaced. The NEW plan keeps the column default.
            if ($previousPlan !== null) {
                $previousPlan->update(['schedule_enabled' => false]);
            }

            $items = $server->storageItems()
                ->with(['application'])
                ->where('is_stale', false)
                ->orderBy('id')
                ->get();

            // Shared-mount early step inputs (backup-model.md §1). Loaded once
            // per build, and only when the plan actually holds a shared_remote
            // item — the common all-local case pays no extra queries. The same
            // findmnt table is the identity source for the dedupe below.
            $hasSharedMount = $items->contains(
                fn (StorageItem $item): bool => $item->mount_scope === 'shared_remote'
            );
            $findmnt = $hasSharedMount ? $this->findmntFor($server) : [];

            // Resolve backup exclusions once per build (backup-model.md §1.1).
            // An application is excluded when:
            //   - It belongs to a compose project with a BackupExclusion row, OR
            //   - It has no compose_project and its backup_excluded_at is set.
            // Excluded items become Policy::SKIP, included=false, with a reason
            // suffix. NOT_BACKABLE items remain EXCLUDE. Excluded UNKNOWN items
            // do not block plan finalization.
            /** @var BackupExclusionSet $exclusionSet */
            $exclusionSet = $this->exclusionResolver->forServer($server);

            // Pass 1: resolve policy + resolved-source identity for every
            // non-stale, classified item. No inclusion decision mutates here —
            // the dedupe (passes 2-4) only reads this snapshot, so the outcome
            // is a pure function of the facts and is order-independent.
            /** @var array<int, array{item: StorageItem, classification: Classification, policy: Policy, included: bool, originallyIncluded: bool, size: int, sharedReason: string|null, sharedGateStoodDown: bool, manualSkip: bool, exclusionReason: string|null, identity: string|null, coveredBy: string|null, coveredByItem: int|null, representative: bool, orphaned: bool}> $resolved */
            $resolved = [];
            $unclassified = [];
            $resolution = new ClassificationResolution(collect());
            foreach ($items as $item) {
                $classification = $resolution->latestFor($item);

                if ($classification === null) {
                    $unclassified[] = $item->mount_path;

                    continue;
                }

                // Backup exclusion check: does this application have an exclusion?
                // NOT_BACKABLE wins — it stays EXCLUDE and is never skipped.
                $exclusionReason = null;
                $isExcluded = false;

                if ($item->application !== null
                    && $classification->data_nature !== DataNature::NOT_BACKABLE
                    && $exclusionSet->excludes($item->application)) {
                    $isExcluded = true;

                    // Build the reason suffix for the plan item
                    $stackExclusion = $exclusionSet->matchingStackExclusion($item->application);
                    if ($stackExclusion !== null) {
                        $exclusionReason = ' — excluded from backups (stack '.$stackExclusion->compose_project.') — not backed up; re-enable backups to restore';
                    } elseif ($exclusionSet->isApplicationExclusion($item->application)) {
                        $exclusionReason = ' — excluded from backups (application '.$item->application->displayName().') — not backed up; re-enable backups to restore';
                    }
                }

                // Personal-correction opt-in: a PERSISTENT × EXPLICIT classification
                // whose reason carries the personal-correction prefix stands the
                // shared gate down so the normal matrix decides.
                $personalCorrectionOverride = $classification->tier === Tier::EXPLICIT
                    && str_starts_with((string) $classification->reason, 'EXPLICIT via personal correction:');

                // Manual per-item skip override (plan_skip): a user-level, per-path
                // override. NOT_BACKABLE wins first; otherwise it overrides the
                // shared auto-skip and the (data_nature, tier) matrix with SKIP.
                $manualSkip = $item->plan_skip === true
                    && $classification->data_nature !== DataNature::NOT_BACKABLE;

                // The shared-mount gate runs BEFORE the (data_nature, tier)
                // matrix lookup and overrides it: a shared_remote item's policy
                // is decided by the skip default, never by its tier. It is skipped
                // entirely when the latest classification's data_nature is
                // NOT_BACKABLE so the matrix EXCLUDE wins. A manual skip stands
                // the shared gate down (manual skip wins over the shared auto-skip).
                $skipSharedGate = $classification->data_nature === DataNature::NOT_BACKABLE;

                $sharedMount = ($skipSharedGate || $manualSkip)
                    ? null
                    : $this->sharedMounts->resolve($item, $findmnt, $personalCorrectionOverride);

                // The personal-correction note does not apply to a manually
                // skipped item.
                $sharedGateStoodDown = ! $manualSkip
                    && $item->mount_scope === 'shared_remote'
                    && $sharedMount === null
                    && $personalCorrectionOverride;

                if ($isExcluded) {
                    $policy = Policy::SKIP;
                } elseif ($manualSkip) {
                    $policy = Policy::SKIP;
                } elseif ($sharedMount !== null) {
                    $policy = $sharedMount->policy;
                } else {
                    $policy = $this->resolver->resolve(
                        $classification->data_nature,
                        $classification->tier
                    );
                }

                $included = ($manualSkip || $isExcluded) ? false : $this->includedFromPolicy($policy);

                $resolved[] = [
                    'item' => $item,
                    'classification' => $classification,
                    'policy' => $policy,
                    'included' => $included,
                    'originallyIncluded' => $included,
                    'size' => $item->size_bytes ?? 0,
                    'sharedReason' => $sharedMount?->reason,
                    'sharedGateStoodDown' => $sharedGateStoodDown,
                    'manualSkip' => $manualSkip,
                    'exclusionReason' => $exclusionReason,
                    'identity' => $this->resolvedSourceIdentity($item, $findmnt),
                    'coveredBy' => null,
                    'coveredByItem' => null,
                    'representative' => true,
                    'orphaned' => false,
                ];
            }

            // Pass 2 — equal-identity grouping: one dataset bound into N
            // containers is ONE plan unit (the largest du view; tie → lowest
            // item id). Every other bind of the same dataset annotates the
            // unit and is never a separate included row.
            $byIdentity = [];
            foreach ($resolved as $i => $entry) {
                if ($entry['originallyIncluded'] && $entry['identity'] !== null) {
                    $byIdentity[$entry['identity']][] = $i;
                }
            }

            foreach ($byIdentity as $identity => $indexes) {
                if (count($indexes) < 2) {
                    continue;
                }

                // PHP sorts are stable: id ascending first, then size
                // descending — equal sizes keep the lowest item id.
                $unitIdx = collect($indexes)
                    ->sortBy(fn (int $i): int => (int) $resolved[$i]['item']->getKey())
                    ->sortByDesc(fn (int $i): int => $resolved[$i]['size'])
                    ->first();

                foreach ($indexes as $i) {
                    if ($i !== $unitIdx) {
                        $member = $resolved[$i];
                        $member['included'] = false;
                        $member['coveredBy'] = $identity;
                        $member['coveredByItem'] = $unitIdx;
                        $member['representative'] = false;
                        $resolved[$i] = $member;
                    }
                }
            }

            // Pass 3 — subtree nesting among representatives, shortest
            // identity first: an item whose resolved source is a strict
            // subtree of another FINALLY-INCLUDED representative's resolved
            // source is covered by the nearest (longest) such ancestor.
            // Processing shortest-first means every candidate's inclusion is
            // already final when it is consulted — no mid-iteration mutation
            // feedback, no order dependence.
            $repIndexes = array_keys(array_filter(
                $resolved,
                fn (array $entry): bool => $entry['representative']
                    && $entry['originallyIncluded']
                    && $entry['identity'] !== null
            ));
            usort($repIndexes, fn (int $a, int $b): int => strlen($resolved[$a]['identity']) <=> strlen($resolved[$b]['identity']));

            foreach ($repIndexes as $i) {
                $nearest = null;
                $nearestLen = 0;

                foreach ($repIndexes as $j) {
                    if ($j === $i || ! $resolved[$j]['included']) {
                        continue;
                    }

                    if (strlen($resolved[$j]['identity']) >= strlen($resolved[$i]['identity'])) {
                        continue; // a strict subtree ancestor is always shorter
                    }

                    if ($this->isSubtreeIdentity($resolved[$j]['identity'], $resolved[$i]['identity'])
                        && strlen($resolved[$j]['identity']) > $nearestLen) {
                        $nearestLen = strlen($resolved[$j]['identity']);
                        $nearest = $j;
                    }
                }

                if ($nearest !== null) {
                    $covered = $resolved[$i];
                    $covered['included'] = false;
                    $covered['coveredBy'] = $resolved[$nearest]['identity'];
                    $covered['coveredByItem'] = $nearest;
                    $resolved[$i] = $covered;
                }
            }

            // Pass 4 — re-point group members whose unit did not survive the
            // subtree pass: walk up to the nearest finally-included
            // same-source ancestor so the annotation always names an item
            // that really is in the backup.
            foreach (array_keys($resolved) as $i) {
                $entry = $resolved[$i];

                if ($entry['representative'] || ! $entry['originallyIncluded']) {
                    continue;
                }

                $unitIdx = $entry['coveredByItem'];

                if ($unitIdx === null || $resolved[$unitIdx]['included']) {
                    continue;
                }

                $repointed = null;
                $nearestLen = 0;

                foreach ($repIndexes as $j) {
                    $other = $resolved[$j];

                    if (! $other['included']) {
                        continue;
                    }

                    if ($this->isSubtreeIdentity($other['identity'], $entry['identity'])
                        && strlen($other['identity']) > $nearestLen) {
                        $nearestLen = strlen($other['identity']);
                        $repointed = $j;
                    }
                }

                if ($repointed !== null) {
                    $entry['coveredBy'] = $resolved[$repointed]['identity'];
                    $entry['coveredByItem'] = $repointed;
                } else {
                    // Defensive: structurally unreachable while the dedupe only
                    // excludes with a real included same-source ancestor. If it
                    // ever fires, the REQUIRED item must not vanish into the
                    // Excluded bucket (AGENTS rule 7 one level up).
                    $entry['orphaned'] = true;
                }

                $resolved[$i] = $entry;
            }

            $totals = [
                'total' => 0,
                'required' => 0,
                'excluded' => 0,
                'review' => 0,
                'unknown' => 0,
            ];

            $orphanedRequired = [];

            foreach ($resolved as $entry) {
                $item = $entry['item'];
                $classification = $entry['classification'];
                $policy = $entry['policy'];
                $included = $entry['included'];
                $size = $entry['size'];

                $displayName = $item->application?->displayName() ?? $item->mount_path;
                $reason = sprintf(
                    '%s %s — %s / %s — %s',
                    $displayName,
                    $item->mount_path,
                    strtoupper($classification->data_nature->label()),
                    strtoupper($classification->tier->label()),
                    $classification->reason
                );

                if ($entry['sharedReason'] !== null) {
                    $reason .= ' — '.$entry['sharedReason'];
                }

                if ($entry['sharedGateStoodDown']) {
                    $reason .= ' — shared mount — personally classified; prefer backing up at the host';
                }

                if ($entry['coveredBy'] !== null) {
                    $reason .= ' — covered by parent '.$this->identityValue($entry['coveredBy']);
                }

                if ($entry['manualSkip']) {
                    $reason .= ' — skipped by you — not backed up; unskip in the plan to restore';
                }

                if ($entry['exclusionReason'] !== null) {
                    $reason .= $entry['exclusionReason'];
                }

                $resolvedExcludes = [];
                $classificationExcludes = is_array($classification->getAttribute('excludes')) ? $classification->getAttribute('excludes') : [];
                foreach ($classificationExcludes as $exclude) {
                    if (! is_array($exclude)) {
                        continue;
                    }

                    $excludePath = $exclude['path'] ?? null;
                    if (! is_string($excludePath)) {
                        continue;
                    }

                    $hostPath = $item->host_path;
                    if (! is_string($hostPath)) {
                        continue;
                    }

                    $hostExclude = rtrim($hostPath, '/').'/'.ltrim($excludePath, '/');

                    if ($hostExclude !== $hostPath
                        && str_starts_with($hostExclude, rtrim($hostPath, '/').'/')) {
                        $resolvedExcludes[] = [
                            'path' => $hostExclude,
                            'reason' => $exclude['reason'] ?? null,
                        ];
                    }
                }

                BackupPlanItem::create([
                    'plan_id' => $plan->id,
                    'storage_item_id' => $item->id,
                    'classification_id' => $classification->id,
                    'policy' => $policy,
                    'included' => $included,
                    'size_bytes' => $size,
                    'reason' => $reason,
                    'excludes' => $resolvedExcludes,
                ]);

                $totals['total'] += $size;

                // A dedupe-covered item's bytes ride along with its included
                // unit, so it counts in the Excluded bucket — but a REQUIRED
                // item that ended up not-included with no real included
                // same-source ancestor is NEVER silently Excluded: it keeps
                // its REQUIRED bucket and blocks finalization via
                // blocked_reason (review pending).
                $orphaned = $entry['orphaned']
                    || ($policy === Policy::REQUIRED
                        && ! $included
                        && ($entry['coveredByItem'] === null
                            || ! $resolved[$entry['coveredByItem']]['included']));

                if ($orphaned) {
                    $orphanedRequired[] = $item->mount_path;
                }

                $bucketPolicy = match (true) {
                    $orphaned => Policy::REQUIRED,
                    $entry['coveredBy'] !== null => Policy::EXCLUDE,
                    default => $policy,
                };

                match ($bucketPolicy) {
                    Policy::REQUIRED => $totals['required'] += $size,
                    Policy::EXCLUDE, Policy::SKIP => $totals['excluded'] += $size,
                    Policy::REVIEW => $totals['review'] += $size,
                    Policy::ASK => $totals['unknown'] += $size,
                };
            }

            $blockedReason = null;
            $messages = [];

            if (! empty($orphanedRequired)) {
                $messages[] = 'Blocked by '.count($orphanedRequired).' REQUIRED path(s) excluded without an included same-source ancestor: '
                    .implode(', ', array_slice($orphanedRequired, 0, 5))
                    .(count($orphanedRequired) > 5 ? ' … +'.(count($orphanedRequired) - 5).' more' : '');
            }

            if (! empty($unclassified)) {
                $messages[] = 'Blocked by '.count($unclassified).' unclassified path(s): '
                    .implode(', ', array_slice($unclassified, 0, 5))
                    .(count($unclassified) > 5 ? ' … +'.(count($unclassified) - 5).' more' : '');
            }

            if (! empty($messages)) {
                $blockedReason = implode(' ', $messages);
            }

            $plan->update([
                'total_size_bytes' => $totals['total'],
                'required_size_bytes' => $totals['required'],
                'excluded_size_bytes' => $totals['excluded'],
                'review_size_bytes' => $totals['review'],
                'unknown_size_bytes' => $totals['unknown'],
                'blocked_reason' => $blockedReason,
            ]);

            return $plan->load('items');
        });
    }

    /**
     * The resolved-source identity of a storage item — where the bytes
     * actually live, NEVER a container-internal mount path (in-VM mount paths
     * are arbitrary; plan 17 proved equal mount paths across unrelated apps).
     *
     *   shared_remote  → the findmnt entry's remote source (the NFS export /
     *                    CIFS share the consumer mounts through)
     *   volume         → the docker volume name (one named volume = one
     *                    dataset regardless of which container binds it)
     *   bind           → the host-side bind source (the real host path the
     *                    container mounts; discovery records it as host_path)
     *
     * The prefixes namespace the three shapes so a volume name can never
     * collide with a path. Null = no reliable identity (tmpfs, undetermined
     * source) — the item takes no part in the dedupe.
     *
     * @param  array<int, mixed>  $findmnt  HostFact.disk_layout['findmnt']
     */
    protected function resolvedSourceIdentity(StorageItem $item, array $findmnt): ?string
    {
        if ($item->mount_scope === 'shared_remote') {
            $source = MountSourceResolver::sourceFor($findmnt, $item);

            return $source !== null && $source !== '' ? 'source:'.$source : null;
        }

        if ($item->mount_type === MountType::VOLUME) {
            return $item->docker_volume_name !== null && $item->docker_volume_name !== ''
                ? 'volume:'.$item->docker_volume_name
                : null;
        }

        if ($item->mount_type === MountType::BIND) {
            return $item->host_path !== null && $item->host_path !== ''
                ? 'bind:'.$item->host_path
                : null;
        }

        return null;
    }

    /**
     * True when $identity is a strict subtree of $ancestorIdentity — same
     * shape prefix, then a path boundary. Equal identities are NOT ancestry
     * (equal-identity duplicates are grouped in pass 2, not nested), and
     * sibling prefixes never match ('bind:/mnt/tank' does not contain
     * 'bind:/mnt/tankette').
     */
    private function isSubtreeIdentity(string $ancestorIdentity, string $identity): bool
    {
        if ($ancestorIdentity === $identity || ! str_starts_with($identity, $ancestorIdentity)) {
            return false;
        }

        return $identity[strlen($ancestorIdentity)] === '/';
    }

    /**
     * The human-readable value of an identity (prefix stripped) for the
     * plan-item reason: the host path for binds, the export for remote
     * sources, the volume name for volumes.
     */
    private function identityValue(string $identity): string
    {
        return str_contains($identity, ':') ? explode(':', $identity, 2)[1] : $identity;
    }

    /**
     * The server's persisted `findmnt -J` table, or an empty array when the
     * server has no HostFact row yet.
     *
     * Same read StorageDiscoveryService::findmntFor() does, from the planning
     * side — the shared-mount gate needs the mount sources discovery already
     * probed, and planning must never re-probe the host (architecture rule 1).
     *
     * @return array<int, mixed>
     */
    private function findmntFor(Server $server): array
    {
        $hostFact = HostFact::where('server_id', $server->getKey())->first();

        if ($hostFact === null || ! is_array($hostFact->disk_layout['findmnt'] ?? null)) {
            return [];
        }

        return $hostFact->disk_layout['findmnt'];
    }

    /**
     * Map a Policy to the included boolean.
     *
     * REQUIRED → true, REVIEW → true (REGENERATABLE defaults included per §1),
     * EXCLUDE → false, ASK → false (pending decision; blocks finalization later).
     */
    protected function includedFromPolicy(Policy $policy): bool
    {
        return match ($policy) {
            Policy::REQUIRED, Policy::REVIEW => true,
            Policy::EXCLUDE, Policy::ASK, Policy::SKIP => false,
        };
    }
}
