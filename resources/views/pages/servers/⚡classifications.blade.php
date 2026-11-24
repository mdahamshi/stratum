<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Tier;
use App\Jobs\ServerDiscoveryJob;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\BackupPlanBuilder;
use App\Services\Classification\ClassificationResolution;
use App\Services\Classification\WithinTierConfidenceAdjuster;
use App\Services\ClassificationRunner;
use App\Services\PathSignatureBuilder;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Classification results')] class extends Component {
    public Server $server;

    public array $dataNatureFilters = [];

    public array $tierFilters = [];

    public ?string $editingSignature = null;

    public bool $showBulkResolveModal = false;

    public ?int $bulkResolveServerId = null;

    public string $bulkResolveDataNature = DataNature::PERSISTENT->value;

    public array $bulkResolveClassificationIds = [];

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;
    }

    public function clearFilters(): void
    {
        $this->dataNatureFilters = [];
        $this->tierFilters = [];
    }

    /**
     * This server's storage items with the relations the table needs.
     *
     * Eager-loads application so PathSignatureBuilder sees the same signature
     * it writes corrections under, and classifications so latestFor() does not
     * lazy-load per row.
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function storageItems(): Collection
    {
        return $this->server
            ->storageItems()
            ->with(['classifications', 'application'])
            ->get();
    }

    /**
     * Count of UNRESOLVED (Tier::UNKNOWN + DataNature::UNRESOLVED) classifications
     * on this server that do NOT already have a user correction.
     */
    #[Computed]
    public function unresolvedCount(): int
    {
        $resolution = $this->classificationResolution;

        return $this->storageItems
            ->filter(function (StorageItem $item) use ($resolution): bool {
                $classification = $resolution->latestFor($item);

                return $classification !== null && $classification->tier === Tier::UNKNOWN && $classification->data_nature === DataNature::UNRESOLVED && !$this->correctedNatures->has(PathSignatureBuilder::forItem($item));
            })
            ->count();
    }

    /**
     * The authenticated user's existing corrections, keyed by path_signature.
     *
     * A single DB query backs both the "already resolved" row state and the
     * action's update-in-place collision check. Values are the cast DataNature
     * so the resolved badge can name the user's chosen nature.
     *
     * @return Collection<string, DataNature>
     */
    #[Computed]
    public function correctedNatures(): Collection
    {
        return UserClassificationCorrection::query()
            ->where('user_id', Auth::id())
            ->get(['path_signature', 'data_nature'])
            ->mapWithKeys(
                fn(UserClassificationCorrection $correction): array => [
                    $correction->path_signature => $correction->data_nature,
                ],
            );
    }

    /**
     * ClassificationResolution service instance using the current user's corrections.
     */
    #[Computed]
    public function classificationResolution(): ClassificationResolution
    {
        return new ClassificationResolution($this->correctedNatures);
    }

    /**
     * The server for the bulk resolve modal, scoped to this page's server.
     *
     * Returns null unless the modal is opening for this server, so a
     * client-set id can never point the modal at another server.
     */
    #[Computed]
    public function bulkResolveServer(): ?Server
    {
        if ($this->bulkResolveServerId === null) {
            return null;
        }

        return $this->bulkResolveServerId === $this->server->id ? $this->server : null;
    }

    /**
     * UNRESOLVED classifications for this server, used by the bulk resolve modal.
     *
     * @return Collection<int, Classification>
     */
    #[Computed]
    public function bulkResolveUnresolvedClassifications(): Collection
    {
        if ($this->bulkResolveServer === null) {
            return collect();
        }

        return $this->storageItems->flatMap(fn(StorageItem $item) => $item->classifications)->filter(fn(Classification $classification): bool => $classification->tier === Tier::UNKNOWN && $classification->data_nature === DataNature::UNRESOLVED)->values();
    }

    /**
     * Total size of unresolved classifications for the bulk resolve modal.
     */
    #[Computed]
    public function bulkResolveTotalSize(): int
    {
        return $this->bulkResolveUnresolvedClassifications->flatMap(fn(Classification $classification) => $classification->storageItem)->sum('size_bytes');
    }

    /**
     * Resolve an UNKNOWN classification via one of the three data-nature
     * buttons (classification-model.md §2.4 / §5).
     *
     * Writes a UserClassificationCorrection for the item's path_signature and
     * immediately re-classifies the server + rebuilds the backup plan so the
     * UI reflects the change without a manual re-classify click. If a scan is
     * in flight, the correction is still written but the re-classify is
     * deferred until the scan completes (the job pipeline will pick it up).
     */
    public function resolveUnknown(int $classificationId, string $dataNature): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        $nature = DataNature::tryFrom($dataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED || $classification->tier !== Tier::UNKNOWN) {
            throw ValidationException::withMessages([
                'data_nature' => __('Only an unresolved (Unknown) classification can be marked as persistent, regeneratable, or derived.'),
            ]);
        }

        $server = $classification->storageItem->server;
        $wasAlreadyCorrected = $this->correctedNatures->has(PathSignatureBuilder::forItem($classification->storageItem));

        $this->writeCorrection($classification, $nature);

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: $wasAlreadyCorrected ? __('Updated your correction: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]) : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]));
        } else {
            Flux::toast(variant: 'info', text: $wasAlreadyCorrected ? __('Updated your correction: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]) : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]));
        }
    }

    /**
     * Confirm a LIKELY classification as its heuristic-assigned data_nature
     * (classification-model.md §1: LIKELY "ask for confirmation… remember the
     * answer per exact path afterward").
     *
     * "Remember" is the UserClassificationCorrection the engine's step-2
     * matcher reads at EXPLICIT: writing one here settles this path_signature
     * at EXPLICIT <nature> on the next classification run, permanently taking
     * it out of LIKELY — the only "per exact path" persistence that re-matches
     * future runs. A lighter-weight flag on Classification was considered and
     * rejected: it would have no read path (the engine is frozen) and would
     * re-ask the same path every run — a spec violation. Confirming
     * DERIVED×LIKELY→ASK flips the plan policy to EXPLICIT DERIVED→EXCLUDE —
     * the intended meaning of "the user said this is fine": the path is
     * declared disposable, so the plan stops asking and excludes.
     *
     * A confirmation is a first-class declaration of the path's data_nature,
     * identical in weight to an UNKNOWN resolution, so it writes the same
     * correction table. A pre-existing correction for the signature (e.g. from
     * a prior UNKNOWN resolution on another host) is updated in place — the
     * most recent user answer wins, matching resolveUnknown()'s editing-surface
     * semantics. Immediately re-classifies the server + rebuilds the backup plan
     * so the UI reflects the change without a manual re-classify click. If a
     * scan is in flight, the correction is still written but the re-classify is
     * deferred until the scan completes (the job pipeline will pick it up).
     */
    public function confirmLikely(int $classificationId): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        if ($classification->tier !== Tier::LIKELY || $classification->data_nature === DataNature::UNRESOLVED) {
            throw ValidationException::withMessages([
                'tier' => __('Only a Likely classification with a resolved data nature can be confirmed.'),
            ]);
        }

        $server = $classification->storageItem->server;
        $wasAlreadyCorrected = $this->correctedNatures->has(PathSignatureBuilder::forItem($classification->storageItem));
        $nature = $classification->data_nature;

        $this->writeCorrection($classification, $nature);

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: $wasAlreadyCorrected ? __('Updated your correction: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]) : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]));
        } else {
            Flux::toast(variant: 'info', text: $wasAlreadyCorrected ? __('Updated your correction: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]) : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]));
        }
    }

    /**
     * Override a CONFIDENT (curated-rule) classification
     * (build-order §2, CONFIDENT/EXPLICIT display-only review — decided
     * 2026-09-07: CONFIDENT is overridable, EXPLICIT app-declared is not).
     *
     * The user is the escape hatch for a mis-detected app: writing a
     * UserClassificationCorrection for this path_signature lets the frozen
     * engine's step-2 matcher (corrections outrank the curated rule table —
     * classification-model.md §3.1 order: step 2 before step 3) settle the
     * path at EXPLICIT with the user's chosen nature on the next run, with
     * zero engine changes. This is the resolveUnknown() write path
     * byte-for-byte, with original_tier = Tier::CONFIDENT.
     *
     * EXPLICIT app-declared paths (docker label / .backup-policy file) are
     * deliberately NOT overridable here: step 1 runs before step 2, so app-
     * declared metadata would still win over any correction. Allowing that
     * would require reordering the frozen engine — flagged, not built.
     *
     * Immediately re-classifies the server + rebuilds the backup plan so the
     * UI reflects the change without a manual re-classify click. If a scan is
     * in flight, the correction is still written but the re-classify is
     * deferred until the scan completes (the job pipeline will pick it up).
     */
    public function overrideConfident(int $classificationId, string $dataNature): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        $nature = DataNature::tryFrom($dataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED || $classification->tier !== Tier::CONFIDENT) {
            throw ValidationException::withMessages([
                'tier' => __('Only a Confident (curated-rule) classification can be overridden with a persistent, regeneratable, or derived nature.'),
            ]);
        }

        $server = $classification->storageItem->server;
        $wasAlreadyCorrected = $this->correctedNatures->has(PathSignatureBuilder::forItem($classification->storageItem));

        $this->writeCorrection($classification, $nature);

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: $wasAlreadyCorrected ? __('Updated your override: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]) : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]));
        } else {
            Flux::toast(variant: 'info', text: $wasAlreadyCorrected ? __('Updated your override: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]) : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]));
        }
    }

    /**
     * Override a LIKELY (heuristic) classification or edit an already-confirmed
     * LIKELY row (classification-model.md §2.3, §1).
     *
     * Mirrors overrideConfident() byte-for-byte except: validates tier ===
     * Tier::LIKELY, original_tier = Tier::LIKELY. This is the Disagree write for
     * LIKELY rows AND the Edit write for confirmed LIKELY rows — same surface.
     * Writing a UserClassificationCorrection lets the frozen engine's step-2
     * matcher settle the path at EXPLICIT on the next run.
     *
     * Immediately re-classifies the server + rebuilds the backup plan so the
     * UI reflects the change without a manual re-classify click. If a scan is
     * in flight, the correction is still written but the re-classify is
     * deferred until the scan completes (the job pipeline will pick it up).
     */
    public function overrideLikely(int $classificationId, string $dataNature): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        $nature = DataNature::tryFrom($dataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED || $classification->tier !== Tier::LIKELY) {
            throw ValidationException::withMessages([
                'tier' => __('Only a Likely (heuristic) classification can be overridden with a persistent, regeneratable, or derived nature.'),
            ]);
        }

        $server = $classification->storageItem->server;
        $wasAlreadyCorrected = $this->correctedNatures->has(PathSignatureBuilder::forItem($classification->storageItem));

        $this->writeCorrection($classification, $nature);

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: $wasAlreadyCorrected ? __('Updated your override: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]) : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]));
        } else {
            Flux::toast(variant: 'info', text: $wasAlreadyCorrected ? __('Updated your override: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]) : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]));
        }
    }

    /**
     * Open the bulk resolve modal for this server's UNRESOLVED classifications.
     */
    public function openBulkResolveModal(): void
    {
        $this->authorize('update', $this->server);

        $unresolvedClassifications = $this->storageItems->flatMap(fn(StorageItem $item) => $item->classifications)->filter(fn(Classification $classification): bool => $classification->tier === Tier::UNKNOWN && $classification->data_nature === DataNature::UNRESOLVED)->values();

        if ($unresolvedClassifications->isEmpty()) {
            return;
        }

        $this->bulkResolveServerId = $this->server->id;
        $this->bulkResolveClassificationIds = $unresolvedClassifications->pluck('id')->toArray();
        $this->bulkResolveDataNature = DataNature::PERSISTENT->value;
        $this->showBulkResolveModal = true;
    }

    /**
     * Bulk resolve multiple UNKNOWN classifications for this server.
     *
     * Delegates to the shared write helper so the correction logic stays DRY
     * with resolveUnknown(), confirmLikely(), overrideConfident(), overrideLikely().
     *
     * Immediately re-classifies the server + rebuilds the backup plan so the
     * UI reflects the change without a manual re-classify click. If a scan is
     * in flight, the corrections are still written but the re-classify is
     * deferred until the scan completes (the job pipeline will pick it up).
     */
    public function bulkResolveUnresolved(): void
    {
        if ($this->bulkResolveServerId === null || empty($this->bulkResolveClassificationIds)) {
            return;
        }

        $server = $this->server;
        $this->authorize('update', $server);

        $nature = DataNature::tryFrom($this->bulkResolveDataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED) {
            throw ValidationException::withMessages([
                'data_nature' => __('Invalid data nature for bulk resolution.'),
            ]);
        }

        // Scope classifications to this server's storage items — never trust
        // the client-settable bulkResolveClassificationIds alone (AUD-09-01).
        $classifications = Classification::with(['storageItem.application', 'storageItem.server'])
            ->whereIn('id', $this->bulkResolveClassificationIds)
            ->where('tier', Tier::UNKNOWN)
            ->where('data_nature', DataNature::UNRESOLVED)
            ->whereHas('storageItem', function ($query) use ($server): void {
                $query->where('server_id', $server->id);
            })
            ->get();

        if ($classifications->isEmpty()) {
            $this->closeBulkResolveModal();

            return;
        }

        $count = 0;
        foreach ($classifications as $classification) {
            // Per-row authorization parity with single-resolve paths (resolveUnknown, etc.)
            $this->authorize('view', $classification);
            $this->writeCorrection($classification, $nature);
            $count++;
        }

        $this->closeBulkResolveModal();

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(
                variant: 'success',
                text: __('Resolved :count path(s) as :nature — backup plan regenerated.', [
                    'count' => $count,
                    'nature' => $nature->label(),
                ]),
            );
        } else {
            Flux::toast(
                variant: 'info',
                text: __('Resolved :count path(s) as :nature. It will apply when the current scan completes.', [
                    'count' => $count,
                    'nature' => $nature->label(),
                ]),
            );
        }
    }

    public function closeBulkResolveModal(): void
    {
        $this->showBulkResolveModal = false;
        $this->bulkResolveServerId = null;
        $this->bulkResolveDataNature = DataNature::PERSISTENT->value;
        $this->bulkResolveClassificationIds = [];
    }

    /**
     * Shared write path for all correction actions.
     *
     * Creates or updates a UserClassificationCorrection keyed on
     * (user_id, path_signature) with the chosen data_nature, the row's
     * original tier, the classification id as source, and audit context.
     *
     * Mirrors the updateOrCreate logic in resolveUnknown(), confirmLikely(),
     * overrideConfident(), and overrideLikely() — do not duplicate the
     * column list inline. If this signature changes, all five callers change.
     */
    private function writeCorrection(Classification $classification, DataNature $nature): void
    {
        $item = $classification->storageItem;
        $signature = PathSignatureBuilder::forItem($item);

        $wasAlreadyCorrected = $this->correctedNatures->has($signature);

        UserClassificationCorrection::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'path_signature' => $signature,
            ],
            array_merge(
                [
                    'data_nature' => $nature,
                    'original_tier' => $classification->tier,
                    'source_classification_resolution_id' => $classification->id,
                ],
                $this->correctionAuditContext($item),
            ),
        );

        // Drop the cached corrections so the row flips to its resolved state
        // without a full page reload.
        unset($this->correctedNatures);

        // Close edit mode if we were editing this row
        if ($this->editingSignature === $signature) {
            $this->editingSignature = null;
        }
    }

    /**
     * Apply corrections and rebuild the backup plan for this server.
     *
     * Runs the scan-in-flight guard, then ClassificationRunner + BackupPlanBuilder,
     * and drops the computed caches. Returns the count of classified items,
     * null if scan is active, 0 if nothing was classified.
     *
     * The six correction actions (resolveUnknown, confirmLikely, overrideConfident,
     * overrideLikely, bulkResolveUnresolved, reclassify) all delegate here to avoid
     * duplicating the ~15-line sequence.
     *
     * @return int|null count of classified items, null if scan active, 0 if no items
     */
    private function applyCorrectionsAndRebuild(Server $server): ?int
    {
        // Scan-in-flight guard: same logic as reclassify()
        $scanActive = $server->connection_status?->isActive() && $server->updated_at !== null && $server->updated_at->gte(now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS));

        if ($scanActive) {
            return null;
        }

        $count = app(ClassificationRunner::class)->run($server);

        unset($this->storageItems, $this->classificationResolution, $this->unresolvedCount);
        unset($this->bulkResolveUnresolvedClassifications, $this->bulkResolveTotalSize);
        unset($this->correctedNatures);

        if ($count === 0) {
            return 0;
        }

        app(BackupPlanBuilder::class)->build($server);

        return $count;
    }

    /**
     * Edit an already-resolved EXPLICIT (correction-derived) row by switching
     * its corrected nature (classification-model.md §2.4 / §5).
     *
     * The row must be the engine's correction-derived EXPLICIT classification:
     * Tier::EXPLICIT with a reason beginning "EXPLICIT via personal correction:".
     * An app-declared EXPLICIT row (docker label / .backup-policy) is rejected.
     * A UserClassificationCorrection for the signature must exist; its
     * data_nature is updated in place while preserving original_tier and
     * source_classification_resolution_id. Then re-classifies + rebuilds plan.
     */
    public function editCorrection(int $classificationId, string $dataNature): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        $nature = DataNature::tryFrom($dataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED || $classification->tier !== Tier::EXPLICIT || !str_starts_with((string) $classification->reason, 'EXPLICIT via personal correction:')) {
            throw ValidationException::withMessages([
                'data_nature' => __('Only a correction-derived Explicit classification can be edited.'),
            ]);
        }

        $item = $classification->storageItem;
        $signature = PathSignatureBuilder::forItem($item);
        $server = $item->server;

        $correction = UserClassificationCorrection::query()->where('user_id', Auth::id())->where('path_signature', $signature)->first();

        if ($correction === null) {
            throw ValidationException::withMessages([
                'data_nature' => __('No personal correction exists for this path.'),
            ]);
        }

        $wasAlreadyCorrected = true;

        $correction->update(['data_nature' => $nature]);

        unset($this->correctedNatures);

        if ($this->editingSignature === $signature) {
            $this->editingSignature = null;
        }

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: __('Updated your correction: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]));
        } else {
            Flux::toast(variant: 'info', text: __('Updated your correction: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]));
        }
    }

    /**
     * Toggle inline edit mode for a resolved row.
     *
     * Clicking the Edit button on a resolved row opens the three-nature picker.
     * Clicking the same row's Edit again (or Cancel) exits without writing.
     * Writing happens when a nature button is clicked (calls the tier-specific
     * action which already updates the correction in place).
     */
    public function toggleEdit(string $signature): void
    {
        $this->editingSignature = $this->editingSignature === $signature ? null : $signature;
    }

    /**
     * Undo a personal correction for this path.
     *
     * Deletes the authenticated user's UserClassificationCorrection for the
     * item's path_signature (if any), then re-classifies + rebuilds the plan
     * so the row reverts to the engine's fresh classification. Throws when no
     * correction exists.
     */
    public function removeCorrection(int $classificationId): void
    {
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])->findOrFail($classificationId);

        $this->authorize('update', $classification);

        $item = $classification->storageItem;
        $signature = PathSignatureBuilder::forItem($item);
        $server = $item->server;

        $correction = UserClassificationCorrection::query()->where('user_id', Auth::id())->where('path_signature', $signature)->first();

        if ($correction === null) {
            throw ValidationException::withMessages([
                'data_nature' => __('No personal correction exists for this path.'),
            ]);
        }

        $correction->delete();

        unset($this->correctedNatures);
        unset($this->storageItems);
        unset($this->classificationResolution);

        if ($this->editingSignature === $signature) {
            $this->editingSignature = null;
        }

        $result = $this->applyCorrectionsAndRebuild($server);

        if ($result !== null && $result > 0) {
            Flux::toast(variant: 'success', text: __('Removed your correction — backup plan regenerated.'));
        } else {
            Flux::toast(variant: 'info', text: __('Removed your correction. It will apply when the current scan completes.'));
        }
    }

    /**
     * Re-run the engine over this server's current storage items on demand,
     * appending a fresh Classification row per item (build-order §2, manual
     * re-classification trigger).
     *
     * Running the engine over another user's server is worse than re-scanning
     * it, so this authorizes `update` — the same gate reScan uses. The appended
     * rows re-match the owner's existing corrections at EXPLICIT, so a path the
     * user already resolved is settled, never re-asked.
     */
    public function reclassify(): void
    {
        $this->authorize('update', $this->server);

        $count = $this->applyCorrectionsAndRebuild($this->server);

        if ($count === null) {
            Flux::toast(variant: 'info', text: __('A scan is in progress — try again when it completes.'));

            return;
        }

        if ($count === 0) {
            Flux::toast(variant: 'info', text: __('No storage items to classify.'));

            return;
        }

        Flux::toast(variant: 'success', text: __('Re-classified :count volume(s) and generated a new backup plan.', ['count' => $count]));
    }

    /**
     * Get the display confidence for a classification, applying the within-tier
     * corroboration nudge for LIKELY items with disposable-path corroboration.
     *
     * This is a display-only adjustment — the underlying Classification.confidence
     * column is never modified.
     */
    private function displayConfidence(StorageItem $item, Classification $classification): int
    {
        $adjuster = new WithinTierConfidenceAdjuster();

        return $adjuster->adjust($item, $classification->tier, $classification->confidence ?? 0);
    }

    /**
     * Build the audit context for a UserClassificationCorrection.
     *
     * Captures size, mount type, host OS, and application name at the moment
     * a resolution is written (classification-model.md §5).
     *
     * @return array{size_bytes: int|null, mount_type: MountType|null, host_os: string|null, host_application: string|null}
     */
    private function correctionAuditContext(StorageItem $item): array
    {
        $hostOs = $item->server?->hostFacts()->latest('id')->value('os');

        return [
            'size_bytes' => $item->size_bytes,
            'mount_type' => $item->mount_type,
            'host_os' => $hostOs,
            'host_application' => $item->application?->displayName(),
        ];
    }
};
?>

@php
    // Badge color map — maps enum badgeColor() returns to brand token classes
    // recovery-teal (verified/settled), access-blue (interactive) — Storvanta brand tokens
    $badgeColorMap = [
        'teal' => 'text-recovery-teal',
        'blue' => 'text-access-blue',
        'red' => 'text-red-600 dark:text-red-400',
        'amber' => 'text-amber-600 dark:text-amber-400',
        'zinc' => 'text-zinc-600 dark:text-zinc-400',
        'slate' => 'text-slate-600 dark:text-slate-400',
        'gray' => 'text-gray-600 dark:text-gray-400',
    ];
@endphp

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Classification Results') }}</flux:heading>
            <flux:subheading>{{ __('Per-volume classification: data nature, tier, confidence, and reason') }}
            </flux:subheading>
        </div>
    </div>

    <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <flux:checkbox.group :label="__('Data nature')" field:data-test="data-nature-filters">
            @foreach (DataNature::cases() as $nature)
                <flux:checkbox wire:model.live="dataNatureFilters" value="{{ $nature->value }}" :label="$nature->label()" />
            @endforeach
        </flux:checkbox.group>

        <flux:checkbox.group :label="__('Tier')" field:data-test="tier-filters">
            @foreach (Tier::cases() as $tier)
                <flux:checkbox wire:model.live="tierFilters" value="{{ $tier->value }}" :label="$tier->label()" />
            @endforeach
        </flux:checkbox.group>
    </div>

    @if (count($this->dataNatureFilters) > 0 || count($this->tierFilters) > 0)
        <flux:button type="button" data-test="clear-filters" wire:click="clearFilters">
            {{ __('Clear filters') }}
        </flux:button>
    @endif

    <div class="mt-8">
        <div class="flex items-center gap-3 mb-3">
            <flux:heading level="2" class="flex-1">
                {{ $this->server->name }}
            </flux:heading>
            <flux:text class="text-zinc-400">{{ $this->server->hostname }}</flux:text>
            <flux:link :href="route('servers.show', $this->server)" wire:navigate aria-label="Open server" class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-300">
                <flux:icon name="arrow-up-right" class="size-4" />
            </flux:link>
            <flux:button size="xs" variant="outline" icon="arrow-path" wire:click="reclassify" loading="reclassify" data-test="reclassify">
                {{ __('Re-classify') }}
            </flux:button>

            @if ($this->unresolvedCount > 0)
                <flux:button size="xs" variant="primary" icon="check-circle" wire:click="openBulkResolveModal" loading="bulkResolveUnresolved" data-test="bulk-resolve-{{ $this->server->id }}">
                    {{ __('Resolve :count unresolved…', ['count' => $this->unresolvedCount]) }}
                </flux:button>
            @endif
        </div>

        <div data-test="server-section-{{ $this->server->id }}">
            @php
                $resolution = $this->classificationResolution;
                $filteredItems = $this->storageItems->filter(function ($item) use ($resolution) {
                    $classification = $resolution->latestFor($item);
                    if ($classification === null) {
                        return false;
                    }

                    $effectiveNature = $resolution->effectiveNatureFor($item);
                    $effectiveTier = $resolution->effectiveTierFor($item);

                    if (!empty($this->dataNatureFilters) && !in_array($effectiveNature->value, $this->dataNatureFilters, true)) {
                        return false;
                    }
                    if (!empty($this->tierFilters) && !in_array($effectiveTier->value, $this->tierFilters, true)) {
                        return false;
                    }

                    return true;
                });
            @endphp

            @if ($filteredItems->isEmpty())
                @if (count($this->dataNatureFilters) > 0 || count($this->tierFilters) > 0)
                    <flux:callout variant="info" icon="information-circle">
                        {{ __('No classifications match the current filters for this server.') }}
                    </flux:callout>
                @elseif ($this->storageItems->isEmpty())
                    <flux:callout variant="info" icon="information-circle">
                        {{ __('This server has no storage items to classify. Storvanta classifies Docker container and compose data — a host with no containers has nothing to classify. Host folders and shared mounts are backed up at the host that owns them.') }}
                        <a href="https://docs.storvanta.app/using/what-gets-backed-up" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('What gets backed up') }}</a>
                    </flux:callout>
                @else
                    <flux:callout variant="info" icon="information-circle">
                        {{ __('This server has no classification results yet — run a classification scan to generate them.') }}
                    </flux:callout>
                @endif
            @else
                <x-table-scroll :label="__('Classifications')">
                    <flux:table class="min-w-[56rem] lg:min-w-full">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Application') }}</flux:table.column>
                            <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                            <flux:table.column>{{ __('Data nature') }}</flux:table.column>
                            <flux:table.column>{{ __('Tier') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Confidence') }}</flux:table.column>
                            <flux:table.column>{{ __('Reason') }}</flux:table.column>
                            <flux:table.column>{{ __('Resolution') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($filteredItems as $item)
                                @php
                                    $resolution = $this->classificationResolution;
                                    $classification = $resolution->latestFor($item);
                                    $signature = \App\Services\PathSignatureBuilder::forItem($item);
                                    $isResolved = $this->correctedNatures->has($signature);
                                    $isEditing = $this->editingSignature === $signature;
                                    $effectiveNature = $resolution->effectiveNatureFor($item);
                                    $effectiveTier = $resolution->effectiveTierFor($item);
                                    $displayConfidence = $this->displayConfidence($item, $classification);
                                @endphp
                                <flux:table.row :key="$classification->id">
                                    <flux:table.cell>{{ $item->application?->displayName() ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$effectiveNature->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                            {{ $effectiveNature->label() }}
                                        </flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$effectiveTier->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                            {{ $effectiveTier->label() }}
                                        </flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        @if ($isResolved)
                                            100%
                                        @elseif ($classification->confidence !== null)
                                            {{ $displayConfidence }}%
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                            {{ $classification->reason }}
                                        </span>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($classification->tier === Tier::LIKELY && !$isResolved)
                                            <div class="flex items-center gap-2">
                                                <flux:button size="xs" variant="outline" wire:click="confirmLikely({{ $classification->id }})" loading="confirmLikely" data-test="confirm-likely">
                                                    {{ __('Confirm as :nature', ['nature' => $classification->data_nature->label()]) }}
                                                </flux:button>
                                                <flux:dropdown data-test="likely-disagree">
                                                    <flux:button size="xs" variant="outline" data-test="likely-disagree-trigger">
                                                        {{ __('Disagree') }}
                                                    </flux:button>

                                                    <flux:menu>
                                                        <flux:menu.item wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" data-test="likely-override-persistent">
                                                            {{ __('Mark as persistent') }}
                                                        </flux:menu.item>
                                                        <flux:menu.item wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" data-test="likely-override-regeneratable">
                                                            {{ __('Mark as regeneratable') }}
                                                        </flux:menu.item>
                                                        <flux:menu.item wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" data-test="likely-override-derived">
                                                            {{ __('Mark as derived') }}
                                                        </flux:menu.item>
                                                    </flux:menu>
                                                </flux:dropdown>
                                            </div>
                                        @elseif ($classification->tier === Tier::LIKELY && $isResolved)
                                            @php
                                                $userNature = $this->correctedNatures[$signature] ?? null;
                                                $heuristicNature = $classification->data_nature;
                                                $showsConfirmed = $userNature !== null && $userNature === $heuristicNature;
                                            @endphp
                                            @if (!$isEditing)
                                                <div class="flex items-center gap-2">
                                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent" data-test="{{ $showsConfirmed ? 'confirmed-likely' : 'resolved-likely' }}">
                                                        {{ $showsConfirmed ? __('Confirmed') : __('Resolved') }}:
                                                        {{ $userNature?->label() }}
                                                    </flux:badge>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-correction">
                                                        {{ __('Edit') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="removeCorrection({{ $classification->id }})" wire:confirm="Remove this correction? The engine will re-classify this path." data-test="remove-correction">
                                                        {{ __('Remove') }}
                                                    </flux:button>
                                                </div>
                                            @else
                                                <div class="flex flex-wrap items-center gap-1" data-test="edit-likely-actions">
                                                    <flux:button size="xs" variant="outline" wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" loading="overrideLikely" data-test="likely-override-persistent">
                                                        {{ __('Mark as persistent') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" loading="overrideLikely" data-test="likely-override-regeneratable">
                                                        {{ __('Mark as regeneratable') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" loading="overrideLikely" data-test="likely-override-derived">
                                                        {{ __('Mark as derived') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-cancel">
                                                        {{ __('Cancel') }}
                                                    </flux:button>
                                                </div>
                                            @endif
                                        @elseif ($classification->tier === Tier::UNKNOWN && !$isResolved)
                                            <div class="flex flex-wrap items-center gap-1" data-test="unknown-resolution-actions">
                                                <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" loading="resolveUnknown" data-test="mark-persistent">
                                                    {{ __('Mark as persistent') }}
                                                </flux:button>
                                                <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" loading="resolveUnknown" data-test="mark-regeneratable">
                                                    {{ __('Mark as regeneratable') }}
                                                </flux:button>
                                                <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" loading="resolveUnknown" data-test="mark-derived">
                                                    {{ __('Mark as derived') }}
                                                </flux:button>
                                            </div>
                                        @elseif ($classification->tier === Tier::UNKNOWN && $isResolved)
                                            @if (!$isEditing)
                                                <div class="flex items-center gap-2">
                                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent" data-test="resolved-correction">
                                                        {{ __('Resolved') }}:
                                                        {{ $this->correctedNatures[$signature]?->label() }}
                                                    </flux:badge>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-correction">
                                                        {{ __('Edit') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="removeCorrection({{ $classification->id }})" wire:confirm="Remove this correction? The engine will re-classify this path." data-test="remove-correction">
                                                        {{ __('Remove') }}
                                                    </flux:button>
                                                </div>
                                            @else
                                                <div class="flex flex-wrap items-center gap-1" data-test="edit-unknown-actions">
                                                    <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" loading="resolveUnknown" data-test="mark-persistent">
                                                        {{ __('Mark as persistent') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" loading="resolveUnknown" data-test="mark-regeneratable">
                                                        {{ __('Mark as regeneratable') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" loading="resolveUnknown" data-test="mark-derived">
                                                        {{ __('Mark as derived') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-cancel">
                                                        {{ __('Cancel') }}
                                                    </flux:button>
                                                </div>
                                            @endif
                                        @elseif ($classification->tier === Tier::CONFIDENT && !$isResolved)
                                            <flux:dropdown data-test="confident-disagree">
                                                <flux:button size="xs" variant="outline" data-test="confident-disagree-trigger">
                                                    {{ __('Disagree') }}
                                                </flux:button>

                                                <flux:menu>
                                                    <flux:menu.item wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" data-test="confident-override-persistent">
                                                        {{ __('Mark as persistent') }}
                                                    </flux:menu.item>
                                                    <flux:menu.item wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" data-test="confident-override-regeneratable">
                                                        {{ __('Mark as regeneratable') }}
                                                    </flux:menu.item>
                                                    <flux:menu.item wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" data-test="confident-override-derived">
                                                        {{ __('Mark as derived') }}
                                                    </flux:menu.item>
                                                </flux:menu>
                                            </flux:dropdown>
                                        @elseif ($classification->tier === Tier::CONFIDENT && $isResolved)
                                            @if (!$isEditing)
                                                <div class="flex items-center gap-2">
                                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent" data-test="confident-resolved">
                                                        {{ __('Resolved') }}:
                                                        {{ $this->correctedNatures[$signature]?->label() }}
                                                    </flux:badge>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-correction">
                                                        {{ __('Edit') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="removeCorrection({{ $classification->id }})" wire:confirm="Remove this correction? The engine will re-classify this path." data-test="remove-correction">
                                                        {{ __('Remove') }}
                                                    </flux:button>
                                                </div>
                                            @else
                                                <div class="flex flex-wrap items-center gap-1" data-test="edit-confident-actions">
                                                    <flux:button size="xs" variant="outline" wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" loading="overrideConfident" data-test="confident-override-persistent">
                                                        {{ __('Mark as persistent') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" loading="overrideConfident" data-test="confident-override-regeneratable">
                                                        {{ __('Mark as regeneratable') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" loading="overrideConfident" data-test="confident-override-derived">
                                                        {{ __('Mark as derived') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-cancel">
                                                        {{ __('Cancel') }}
                                                    </flux:button>
                                                </div>
                                            @endif
                                        @elseif ($classification->tier === Tier::EXPLICIT && $isResolved && str_starts_with((string) $classification->reason, 'EXPLICIT via personal correction:'))
                                            @if (!$isEditing)
                                                <div class="flex items-center gap-2">
                                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap['teal'] }} bg-transparent" data-test="resolved-explicit">
                                                        {{ __('Resolved') }}:
                                                        {{ $this->correctedNatures[$signature]?->label() }}
                                                    </flux:badge>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-correction">
                                                        {{ __('Edit') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="removeCorrection({{ $classification->id }})" wire:confirm="Remove this correction? The engine will re-classify this path." data-test="remove-correction">
                                                        {{ __('Remove') }}
                                                    </flux:button>
                                                </div>
                                            @else
                                                <div class="flex flex-wrap items-center gap-1" data-test="edit-explicit-actions">
                                                    <flux:button size="xs" variant="outline" wire:click="editCorrection({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')" loading="editCorrection" data-test="mark-persistent">
                                                        {{ __('Mark as persistent') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="editCorrection({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')" loading="editCorrection" data-test="mark-regeneratable">
                                                        {{ __('Mark as regeneratable') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="editCorrection({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')" loading="editCorrection" data-test="mark-derived">
                                                        {{ __('Mark as derived') }}
                                                    </flux:button>
                                                    <flux:button size="xs" variant="outline" wire:click="toggleEdit('{{ $signature }}')" data-test="edit-cancel">
                                                        {{ __('Cancel') }}
                                                    </flux:button>
                                                </div>
                                            @endif
                                        @else
                                            <flux:text class="text-zinc-400">—</flux:text>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </x-table-scroll>
            @endif
        </div>
    </div>

    {{-- Bulk Resolve Modal --}}
    <flux:modal name="bulk-resolve" wire:model="showBulkResolveModal" @close="closeBulkResolveModal" class="max-w-2xl max-h-[85svh] w-[calc(100vw-2rem)]">
        @if ($this->bulkResolveServer !== null)
            @php
                $unresolvedClassifications = $this->bulkResolveUnresolvedClassifications;
                $totalSize = $this->bulkResolveTotalSize;
            @endphp
            <form wire:submit="bulkResolveUnresolved" class="space-y-6">
                <div>
                    <flux:heading size="lg">
                        {{ __('Resolve :count unresolved path(s)?', ['count' => $unresolvedClassifications->count()]) }}
                    </flux:heading>
                    <flux:subheading class="mt-2">
                        {{ __('This will mark all unresolved paths on') }}
                        <strong>{{ $this->bulkResolveServer->name }}</strong>
                        {{ __('as the chosen data nature. The correction applies on the next classification run — no engine re-run happens now.') }}
                    </flux:subheading>
                </div>

                <div class="space-y-3 max-h-[40svh] sm:max-h-96 overflow-y-auto border border-zinc-200 dark:border-zinc-700 rounded-lg p-4" tabindex="0" role="region" aria-label="{{ __('Unresolved paths') }}">
                    <div class="text-sm text-zinc-500 dark:text-zinc-400 mb-2">
                        {{ __('Total size: :size', ['size' => $totalSize > 0 ? \App\Support\ByteSize::from($totalSize)->toHuman() : '—']) }}
                    </div>
                    @foreach ($unresolvedClassifications as $classification)
                        @php
                            $item = $classification->storageItem;
                            $appName = $item->application?->displayName() ?? '—';
                        @endphp
                        <div class="flex items-center justify-between py-2 border-b border-zinc-100 dark:border-zinc-800 last:border-0">
                            <div class="flex-1 min-w-0">
                                <div class="font-mono text-sm truncate">{{ $appName }}:
                                    {{ $item->mount_path }}</div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $item->size_bytes > 0 ? \App\Support\ByteSize::from($item->size_bytes)->toHuman() : '—' }}
                                    · {{ $item->mount_type?->label() ?? '—' }}
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div>
                    <flux:label>{{ __('Data nature for all selected paths') }}</flux:label>
                    <flux:select wire:model.live="bulkResolveDataNature" class="mt-1 w-full">
                        <flux:select.option value="{{ \App\Enums\DataNature::PERSISTENT->value }}">
                            {{ \App\Enums\DataNature::PERSISTENT->label() }}</flux:select.option>
                        <flux:select.option value="{{ \App\Enums\DataNature::REGENERATABLE->value }}">
                            {{ \App\Enums\DataNature::REGENERATABLE->label() }}</flux:select.option>
                        <flux:select.option value="{{ \App\Enums\DataNature::DERIVED->value }}">
                            {{ \App\Enums\DataNature::DERIVED->label() }}</flux:select.option>
                    </flux:select>
                    <flux:text size="sm" class="mt-1 text-zinc-500 dark:text-zinc-400">
                        {{ __('PERSISTENT = backed up. REGENERATABLE = excluded, can be rebuilt. DERIVED = excluded, derived from other data.') }}
                    </flux:text>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" loading="bulkResolveUnresolved" data-test="confirm-bulk-resolve">
                        {{ __('Resolve all') }}
                    </flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
