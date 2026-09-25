<?php

namespace App\Services;

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Server;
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
                'name' => 'Backup plan for '.$server->name.' — '.now()->format('Y-m-d H:i'),
                'generated_at' => now(),
                'total_size_bytes' => 0,
                'required_size_bytes' => 0,
                'excluded_size_bytes' => 0,
                'review_size_bytes' => 0,
                'unknown_size_bytes' => 0,
            ]);

            $items = $server->storageItems()
                ->with(['application'])
                ->where('is_stale', false)
                ->get();

            // First pass: resolve policy for every non-stale, classified item
            $resolved = [];
            foreach ($items as $item) {
                $classification = $item->classifications()->latest('id')->first();

                if ($classification === null) {
                    continue;
                }

                $policy = $this->resolver->resolve(
                    $classification->data_nature,
                    $classification->tier
                );

                $resolved[] = [
                    'item' => $item,
                    'classification' => $classification,
                    'policy' => $policy,
                    'included' => $this->includedFromPolicy($policy),
                    'size' => $item->size_bytes ?? 0,
                ];
            }

            // Nesting dedupe: a child whose mount_path is a path-boundary
            // descendant of another included item gets excluded.
            // Find the NEAREST included ancestor for each included item.
            foreach ($resolved as &$entry) {
                if (! $entry['included']) {
                    continue;
                }

                $nearestAncestor = null;
                $nearestLen = 0;
                foreach ($resolved as $other) {
                    if ($other === $entry || ! $other['included']) {
                        continue;
                    }
                    if ($entry['item']->mount_path === $other['item']->mount_path
                        || str_starts_with($entry['item']->mount_path, $other['item']->mount_path.'/')) {
                        if (strlen($other['item']->mount_path) > $nearestLen) {
                            $nearestLen = strlen($other['item']->mount_path);
                            $nearestAncestor = $other;
                        }
                    }
                }

                if ($nearestAncestor !== null) {
                    $entry['included'] = false;
                    $entry['coveredBy'] = $nearestAncestor['item']->mount_path;
                }
            }
            unset($entry);

            $totals = [
                'total' => 0,
                'required' => 0,
                'excluded' => 0,
                'review' => 0,
                'unknown' => 0,
            ];

            foreach ($resolved as $entry) {
                $item = $entry['item'];
                $classification = $entry['classification'];
                $policy = $entry['policy'];
                $included = $entry['included'];
                $size = $entry['size'];

                $displayName = $item->application->name ?? $item->mount_path;
                $reason = sprintf(
                    '%s %s — %s / %s — %s',
                    $displayName,
                    $item->mount_path,
                    strtoupper($classification->data_nature->label()),
                    strtoupper($classification->tier->label()),
                    $classification->reason
                );

                if (isset($entry['coveredBy'])) {
                    $reason .= ' — covered by parent '.$entry['coveredBy'];
                }

                BackupPlanItem::create([
                    'plan_id' => $plan->id,
                    'storage_item_id' => $item->id,
                    'classification_id' => $classification->id,
                    'policy' => $policy,
                    'included' => $included,
                    'size_bytes' => $size,
                    'reason' => $reason,
                ]);

                $totals['total'] += $size;

                $bucketPolicy = isset($entry['coveredBy']) ? Policy::EXCLUDE : $policy;
                match ($bucketPolicy) {
                    Policy::REQUIRED => $totals['required'] += $size,
                    Policy::EXCLUDE => $totals['excluded'] += $size,
                    Policy::REVIEW => $totals['review'] += $size,
                    Policy::ASK => $totals['unknown'] += $size,
                };
            }

            $plan->update([
                'total_size_bytes' => $totals['total'],
                'required_size_bytes' => $totals['required'],
                'excluded_size_bytes' => $totals['excluded'],
                'review_size_bytes' => $totals['review'],
                'unknown_size_bytes' => $totals['unknown'],
            ]);

            return $plan->load('items');
        });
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
            Policy::EXCLUDE, Policy::ASK => false,
        };
    }
}
