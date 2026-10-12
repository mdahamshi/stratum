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
use App\Services\Classification\CuratedRuleSnippetGenerator;
use App\Services\Classification\WithinTierConfidenceAdjuster;
use App\Services\ClassificationRunner;
use App\Services\PathSignatureBuilder;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Classification Results')] class extends Component
{
    public array $dataNatureFilters = [];

    public array $tierFilters = [];

    public array $expandedServerIds = [];

    public ?string $editingSignature = null;

    public array $promotingCorrectionIds = [];

    public bool $showBulkResolveModal = false;

    public ?int $bulkResolveServerId = null;

    public string $bulkResolveDataNature = DataNature::PERSISTENT->value;

    public array $bulkResolveClassificationIds = [];

    public function mount(): void
    {
        $this->promotingCorrectionIds = [];
    }

    public function clearFilters(): void
    {
        $this->dataNatureFilters = [];
        $this->tierFilters = [];
    }

    /**
     * The authenticated user's servers, each with its storage items and
     * classifications. Scoped to the owning user — never a global query.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'storageItems.classifications',
                'storageItems.application',
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Count of UNRESOLVED (Tier::UNKNOWN + DataNature::UNRESOLVED) classifications per server
     * that do NOT already have a user correction.
     *
     * Used to conditionally render the per-server "Resolve N unresolved…" control.
     * Keyed by server id for O(1) lookup in the blade view.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function unresolvedCountPerServer(): array
    {
        $counts = [];
        foreach ($this->servers as $server) {
            $count = $server->storageItems
                ->map(fn ($item) => $this->latestClassificationFor($item))
                ->filter(fn ($c) => $c !== null && $c->tier === Tier::UNKNOWN && $c->data_nature === DataNature::UNRESOLVED)
                ->filter(fn ($c) => ! $this->correctedNatures->has(PathSignatureBuilder::forItem($c->storageItem)))
                ->count();
            $counts[$server->id] = $count;
        }

        return $counts;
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
            ->mapWithKeys(fn (UserClassificationCorrection $correction): array => [
                $correction->path_signature => $correction->data_nature,
            ]);
    }

    /**
     * The authenticated user's resolution log — all their corrections with full
     * audit context, ordered newest first (classification-model.md §5).
     *
     * This is the read-side surfacing for GF-4a; the write/promote half
     * (curated-rule snippet generation) is implemented here via
     * promoteSnippet() / togglePromote().
     *
     * Eager-loads the full chain needed for promote-to-rule snippet generation:
     * sourceClassificationResolution -> storageItem -> application
     *
     * @return Collection<int, UserClassificationCorrection>
     */
    #[Computed]
    public function resolutionLog(): Collection
    {
        return UserClassificationCorrection::query()
            ->where('user_id', Auth::id())
            ->with('sourceClassificationResolution.storageItem.application')
            ->latest('id')
            ->get();
    }

    /**
     * Curated rule promotion snippets for the resolution log, keyed by correction id.
     *
     * Returns null when the correction's chain cannot resolve an application slug
     * (bare mount_path, missing source classification, etc.). This is memoized
     * per-request via the Computed attribute — display only, never writes config.
     *
     * @return array<int, string|null>
     */
    #[Computed]
    public function promoteSnippet(): array
    {
        $generator = new CuratedRuleSnippetGenerator;
        $snippets = [];

        foreach ($this->resolutionLog as $correction) {
            $snippets[$correction->id] = $generator->generate($correction);
        }

        return $snippets;
    }

    /**
     * The server for the bulk resolve modal, scoped to the authenticated user.
     *
     * Returns null if bulkResolveServerId is not set or the server doesn't belong
     * to the current user. This replaces the blade-inline Server::find which had
     * no ownership check (AUD-09-01).
     *
     * @return Server|null
     */
    #[Computed]
    public function bulkResolveServer(): ?Server
    {
        if ($this->bulkResolveServerId === null) {
            return null;
        }

        return Server::where('user_id', Auth::id())
            ->with('storageItems.classifications')
            ->find($this->bulkResolveServerId);
    }

    /**
     * UNRESOLVED classifications for the bulk resolve server, scoped to the server.
     *
     * Derived from the authorized bulkResolveServer — never trusts client state.
     *
     * @return Collection<int, Classification>
     */
    #[Computed]
    public function bulkResolveUnresolvedClassifications(): Collection
    {
        $server = $this->bulkResolveServer;

        if ($server === null) {
            return collect();
        }

        return $server->storageItems
            ->flatMap(fn ($item) => $item->classifications)
            ->filter(fn ($c) => $c->tier === Tier::UNKNOWN && $c->data_nature === DataNature::UNRESOLVED)
            ->values();
    }

    /**
     * Total size of unresolved classifications for the bulk resolve modal.
     *
     * @return int
     */
    #[Computed]
    public function bulkResolveTotalSize(): int
    {
        return $this->bulkResolveUnresolvedClassifications
            ->flatMap(fn ($c) => $c->storageItem)
            ->sum('size_bytes');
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
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])
            ->findOrFail($classificationId);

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
            Flux::toast(
                variant: 'success',
                text: $wasAlreadyCorrected
                    ? __('Updated your correction: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()])
                    : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]),
            );
        } else {
            Flux::toast(
                variant: 'info',
                text: $wasAlreadyCorrected
                    ? __('Updated your correction: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()])
                    : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]),
            );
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
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])
            ->findOrFail($classificationId);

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
            Flux::toast(
                variant: 'success',
                text: $wasAlreadyCorrected
                    ? __('Updated your correction: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()])
                    : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]),
            );
        } else {
            Flux::toast(
                variant: 'info',
                text: $wasAlreadyCorrected
                    ? __('Updated your correction: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()])
                    : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]),
            );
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
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])
            ->findOrFail($classificationId);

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
            Flux::toast(
                variant: 'success',
                text: $wasAlreadyCorrected
                    ? __('Updated your override: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()])
                    : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]),
            );
        } else {
            Flux::toast(
                variant: 'info',
                text: $wasAlreadyCorrected
                    ? __('Updated your override: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()])
                    : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]),
            );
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
        $classification = Classification::with(['storageItem.application', 'storageItem.server'])
            ->findOrFail($classificationId);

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
            Flux::toast(
                variant: 'success',
                text: $wasAlreadyCorrected
                    ? __('Updated your override: this path is now resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()])
                    : __('Resolved as :nature — backup plan regenerated.', ['nature' => $nature->label()]),
            );
        } else {
            Flux::toast(
                variant: 'info',
                text: $wasAlreadyCorrected
                    ? __('Updated your override: this path is now resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()])
                    : __('Resolved as :nature. It will apply when the current scan completes.', ['nature' => $nature->label()]),
            );
        }
    }

    /**
     * Open the bulk resolve modal for a server's UNRESOLVED classifications.
     */
    public function openBulkResolveModal(int $serverId): void
    {
        $server = Server::with('storageItems.classifications')->findOrFail($serverId);

        $this->authorize('update', $server);

        $unresolvedClassifications = $server->storageItems
            ->flatMap(fn ($item) => $item->classifications)
            ->filter(fn ($c) => $c->tier === Tier::UNKNOWN && $c->data_nature === DataNature::UNRESOLVED)
            ->values();

        if ($unresolvedClassifications->isEmpty()) {
            return;
        }

        $this->bulkResolveServerId = $serverId;
        $this->bulkResolveClassificationIds = $unresolvedClassifications->pluck('id')->toArray();
        $this->bulkResolveDataNature = DataNature::PERSISTENT->value;
        $this->showBulkResolveModal = true;
    }

    /**
     * Bulk resolve multiple UNKNOWN classifications for a server.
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

        $server = Server::findOrFail($this->bulkResolveServerId);
        $this->authorize('update', $server);

        $nature = DataNature::tryFrom($this->bulkResolveDataNature);

        if ($nature === null || $nature === DataNature::UNRESOLVED) {
            throw ValidationException::withMessages([
                'data_nature' => __('Invalid data nature for bulk resolution.'),
            ]);
        }

        // Scope classifications to the authorized server's storage items — never trust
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
     * Apply corrections and rebuild the backup plan for a server.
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
        $scanActive = $server->connection_status?->isActive()
            && $server->updated_at !== null
            && $server->updated_at->gte(now()->subSeconds(ServerDiscoveryJob::MAX_SCAN_WINDOW_SECONDS));

        if ($scanActive) {
            return null;
        }

        $count = app(ClassificationRunner::class)->run($server);

        unset($this->servers);
        unset($this->correctedNatures);

        if ($count === 0) {
            return 0;
        }

        app(BackupPlanBuilder::class)->build($server);

        return $count;
    }

    /**
     * Toggle a server accordion section open or closed.
     *
     * Independent per-server state: each header flips only its own section,
     * multiple sections can be open at once, and every server starts closed.
     */
    public function toggleServer(int $id): void
    {
        $this->expandedServerIds = in_array($id, $this->expandedServerIds, true)
            ? array_values(array_diff($this->expandedServerIds, [$id]))
            : [...$this->expandedServerIds, $id];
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
     * Toggle the curated rule snippet display for a resolution log entry.
     */
    public function togglePromote(int $correctionId): void
    {
        $this->promotingCorrectionIds = in_array($correctionId, $this->promotingCorrectionIds, true)
            ? array_values(array_diff($this->promotingCorrectionIds, [$correctionId]))
            : [...$this->promotingCorrectionIds, $correctionId];
    }

    /**
     * Check if a correction's snippet is currently being promoted (visible).
     */
    public function isPromoting(int $correctionId): bool
    {
        return in_array($correctionId, $this->promotingCorrectionIds, true);
    }

    /**
     * Re-run the engine over a server's current storage items on demand,
     * appending a fresh Classification row per item (build-order §2, manual
     * re-classification trigger).
     *
     * Running the engine over another user's server is worse than re-scanning
     * it, so this authorizes `update` — the same gate reScan uses. The appended
     * rows re-match the owner's existing corrections at EXPLICIT, so a path the
     * user already resolved is settled, never re-asked.
     */
    public function reclassify(int $serverId): void
    {
        $server = Server::findOrFail($serverId);

        $this->authorize('update', $server);

        $count = $this->applyCorrectionsAndRebuild($server);

        if ($count === null) {
            Flux::toast(
                variant: 'info',
                text: __('A scan is in progress — try again when it completes.'),
            );

            return;
        }

        if ($count === 0) {
            Flux::toast(variant: 'info', text: __('No storage items to classify.'));

            return;
        }

        Flux::toast(
            variant: 'success',
            text: __('Re-classified :count volume(s) and generated a new backup plan.', ['count' => $count]),
        );
    }

    /**
     * Get the effective data nature for a storage item, accounting for user corrections.
     *
     * If the user has a personal correction (UserClassificationCorrection) for this
     * item's path_signature, the engine's step-2 matcher settles the path at EXPLICIT
     * with the correction's data_nature and 100% confidence (classification-model.md §3.1).
     * This method mirrors that effective state for display — the Classification row itself
     * is NEVER mutated (append-only history per ClassificationRunner).
     *
     * @param  StorageItem  $item
     * @param  Classification  $classification
     */
    private function effectiveNatureFor($item, $classification): DataNature
    {
        $signature = PathSignatureBuilder::forItem($item);

        if ($this->correctedNatures->has($signature)) {
            return $this->correctedNatures[$signature];
        }

        return $classification->data_nature;
    }

    /**
     * Get the effective tier for a storage item, accounting for user corrections.
     *
     * When a user correction exists for the item's path_signature, the engine
     * promotes the tier to EXPLICIT (classification-model.md §3.1, step 2). This
     * method mirrors that effective state for display and filtering.
     *
     * @param  StorageItem  $item
     * @param  Classification  $classification
     */
    private function effectiveTierFor($item, $classification): Tier
    {
        $signature = PathSignatureBuilder::forItem($item);

        if ($this->correctedNatures->has($signature)) {
            return Tier::EXPLICIT;
        }

        return $classification->tier;
    }

    /**
     * Get the current (latest) classification for a storage item.
     *
     * Classification rows are append-only run history (build-order §2, manual
     * re-classification trigger): every re-classify appends a fresh row per
     * item. This page is a per-volume view, so it always shows the latest row —
     * never every historical run side by side (the duplicates bug). Mirrors
     * BackupPlanBuilder's `classifications()->latest('id')->first()`.
     *
     * Filters are NOT applied here — they are applied in PHP against the effective
     * values (effectiveNatureFor / effectiveTierFor) so that a resolved-derived
     * path appears under dataNatureFilter='derived' even though its raw row is
     * UNRESOLVED/UNKNOWN.
     */
    public function latestClassificationFor($storageItem): ?Classification
    {
        return $storageItem->classifications()->latest('id')->first();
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
            'host_application' => $item->application?->name,
        ];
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
        $adjuster = new WithinTierConfidenceAdjuster;

        return $adjuster->adjust($item, $classification->tier, $classification->confidence ?? 0);
    }
};
?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Classification Results') }}</flux:heading>
            <flux:subheading>{{ __('Per-volume classification: data nature, tier, confidence, and reason') }}</flux:subheading>
        </div>
    </div>

    <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <flux:checkbox.group :label="__('Data nature')" field:data-test="data-nature-filters">
            @foreach (DataNature::cases() as $nature)
                <flux:checkbox
                    wire:model.live="dataNatureFilters"
                    value="{{ $nature->value }}"
                    :label="$nature->label()"
                />
            @endforeach
        </flux:checkbox.group>

        <flux:checkbox.group :label="__('Tier')" field:data-test="tier-filters">
            @foreach (Tier::cases() as $tier)
                <flux:checkbox
                    wire:model.live="tierFilters"
                    value="{{ $tier->value }}"
                    :label="$tier->label()"
                />
            @endforeach
        </flux:checkbox.group>
    </div>

    @if (count($this->dataNatureFilters) > 0 || count($this->tierFilters) > 0)
        <flux:button
            type="button"
            data-test="clear-filters"
            wire:click="clearFilters"
        >
            {{ __('Clear filters') }}
        </flux:button>
    @endif

    @forelse ($this->servers as $server)
        @php
            $isExpanded = in_array($server->id, $this->expandedServerIds, true);
        @endphp
        <div class="mt-8">
            <div class="flex items-center gap-3 mb-3 cursor-pointer hover:bg-zinc-50 dark:hover:bg-zinc-800/50 rounded-lg transition p-2 -m-2" wire:click="toggleServer({{ $server->id }})" data-test="server-toggle-{{ $server->id }}">
                <flux:icon :name="$isExpanded ? 'chevron-up' : 'chevron-down'" class="size-5 text-zinc-500 dark:text-zinc-400 shrink-0" />
                <flux:heading level="2" class="flex-1">
                    {{ $server->name }}
                </flux:heading>
                <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
                <flux:link :href="route('servers.show', $server)" wire:navigate wire:click.stop data-test="open-server-{{ $server->id }}" aria-label="Open server" class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-300">
                    <flux:icon name="arrow-up-right" class="size-4" />
                </flux:link>
                <flux:button
                    size="xs"
                    variant="outline"
                    icon="arrow-path"
                    wire:click.stop="reclassify({{ $server->id }})"
                    loading="reclassify"
                    data-test="reclassify"
                >
                    {{ __('Re-classify') }}
                </flux:button>

                @if (($this->unresolvedCountPerServer[$server->id] ?? 0) > 0)
                    <flux:button
                        size="xs"
                        variant="primary"
                        icon="check-circle"
                        wire:click.stop="openBulkResolveModal({{ $server->id }})"
                        loading="bulkResolveUnresolved"
                        data-test="bulk-resolve-{{ $server->id }}"
                    >
                        {{ __('Resolve :count unresolved…', ['count' => $this->unresolvedCountPerServer[$server->id]]) }}
                    </flux:button>
                @endif
            </div>

            <div data-test="server-section-{{ $server->id }}">
                @if ($isExpanded)
@php
                        $filteredItems = $server->storageItems->filter(function ($item) {
                            $classification = $this->latestClassificationFor($item);
                            if ($classification === null) {
                                return false;
                            }

                            $effectiveNature = $this->effectiveNatureFor($item, $classification);
                            $effectiveTier = $this->effectiveTierFor($item, $classification);

                            if (! empty($this->dataNatureFilters) && ! in_array($effectiveNature->value, $this->dataNatureFilters, true)) {
                                return false;
                            }
                            if (! empty($this->tierFilters) && ! in_array($effectiveTier->value, $this->tierFilters, true)) {
                                return false;
                            }

                            return true;
                        });
                    @endphp

                @if ($filteredItems->isEmpty())
                    <flux:callout variant="info" icon="information-circle">
                        {{ count($this->dataNatureFilters) > 0 || count($this->tierFilters) > 0
                            ? __('No classifications match the current filters for this server.')
                            : __('This server has no classification results yet — run a classification scan to generate them.') }}
                    </flux:callout>
                @else
                    <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                        <flux:table>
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
                                        $classification = $this->latestClassificationFor($item);
                                        $signature = \App\Services\PathSignatureBuilder::forItem($item);
                                        $isResolved = $this->correctedNatures->has($signature);
                                        $isEditing = $this->editingSignature === $signature;
                                        $effectiveNature = $this->effectiveNatureFor($item, $classification);
                                        $effectiveTier = $this->effectiveTierFor($item, $classification);
                                        $displayConfidence = $this->displayConfidence($item, $classification);
                                    @endphp
                                    <flux:table.row :key="$classification->id">
                                            <flux:table.cell>{{ $item->application?->name ?? '—' }}</flux:table.cell>
                                            <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                            <flux:table.cell>
                                                <flux:badge :color="$effectiveNature->badgeColor()">
                                                    {{ $effectiveNature->label() }}
                                                </flux:badge>
                                            </flux:table.cell>
                                            <flux:table.cell>
                                                <flux:badge :color="$effectiveTier->badgeColor()">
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
                                                @if ($classification->tier === Tier::LIKELY && ! $isResolved)
                                                    <div class="flex items-center gap-2">
                                                        <flux:button
                                                            size="xs"
                                                            variant="outline"
                                                            wire:click="confirmLikely({{ $classification->id }})"
                                                            loading="confirmLikely"
                                                            data-test="confirm-likely"
                                                        >
                                                            {{ __('Confirm as :nature', ['nature' => $classification->data_nature->label()]) }}
                                                        </flux:button>
                                                        <flux:dropdown data-test="likely-disagree">
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                data-test="likely-disagree-trigger"
                                                            >
                                                                {{ __('Disagree') }}
                                                            </flux:button>

                                                            <flux:menu>
                                                                <flux:menu.item
                                                                    wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                                    data-test="likely-override-persistent"
                                                                >
                                                                    {{ __('Mark as persistent') }}
                                                                </flux:menu.item>
                                                                <flux:menu.item
                                                                    wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                                    data-test="likely-override-regeneratable"
                                                                >
                                                                    {{ __('Mark as regeneratable') }}
                                                                </flux:menu.item>
                                                                <flux:menu.item
                                                                    wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                                    data-test="likely-override-derived"
                                                                >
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
                                                    @if (! $isEditing)
                                                        <div class="flex items-center gap-2">
                                                            <flux:badge color="green" data-test="{{ $showsConfirmed ? 'confirmed-likely' : 'resolved-likely' }}">
                                                                {{ $showsConfirmed ? __('Confirmed') : __('Resolved') }}: {{ $userNature?->label() }}
                                                            </flux:badge>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-correction"
                                                            >
                                                                {{ __('Edit') }}
                                                            </flux:button>
                                                        </div>
                                                    @else
                                                        <div class="flex flex-wrap items-center gap-1" data-test="edit-likely-actions">
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                                loading="overrideLikely"
                                                                data-test="likely-override-persistent"
                                                            >
                                                                {{ __('Mark as persistent') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                                loading="overrideLikely"
                                                                data-test="likely-override-regeneratable"
                                                            >
                                                                {{ __('Mark as regeneratable') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideLikely({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                                loading="overrideLikely"
                                                                data-test="likely-override-derived"
                                                            >
                                                                {{ __('Mark as derived') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="ghost"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-cancel"
                                                            >
                                                                {{ __('Cancel') }}
                                                            </flux:button>
                                                        </div>
                                                    @endif
                                                @elseif ($classification->tier === Tier::UNKNOWN && ! $isResolved)
                                                    <div class="flex flex-wrap items-center gap-1" data-test="unknown-resolution-actions">
                                                        <flux:button
                                                            size="xs"
                                                            variant="outline"
                                                            wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                            loading="resolveUnknown"
                                                            data-test="mark-persistent"
                                                        >
                                                            {{ __('Mark as persistent') }}
                                                        </flux:button>
                                                        <flux:button
                                                            size="xs"
                                                            variant="outline"
                                                            wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                            loading="resolveUnknown"
                                                            data-test="mark-regeneratable"
                                                        >
                                                            {{ __('Mark as regeneratable') }}
                                                        </flux:button>
                                                        <flux:button
                                                            size="xs"
                                                            variant="outline"
                                                            wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                            loading="resolveUnknown"
                                                            data-test="mark-derived"
                                                        >
                                                            {{ __('Mark as derived') }}
                                                        </flux:button>
                                                    </div>
                                                @elseif ($classification->tier === Tier::UNKNOWN && $isResolved)
                                                    @if (! $isEditing)
                                                        <div class="flex items-center gap-2">
                                                            <flux:badge color="green" data-test="resolved-correction">
                                                                {{ __('Resolved') }}: {{ $this->correctedNatures[$signature]?->label() }}
                                                            </flux:badge>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-correction"
                                                            >
                                                                {{ __('Edit') }}
                                                            </flux:button>
                                                        </div>
                                                    @else
                                                        <div class="flex flex-wrap items-center gap-1" data-test="edit-unknown-actions">
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                                loading="resolveUnknown"
                                                                data-test="mark-persistent"
                                                            >
                                                                {{ __('Mark as persistent') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                                loading="resolveUnknown"
                                                                data-test="mark-regeneratable"
                                                            >
                                                                {{ __('Mark as regeneratable') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="resolveUnknown({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                                loading="resolveUnknown"
                                                                data-test="mark-derived"
                                                            >
                                                                {{ __('Mark as derived') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="ghost"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-cancel"
                                                            >
                                                                {{ __('Cancel') }}
                                                            </flux:button>
                                                        </div>
                                                    @endif
                                                @elseif ($classification->tier === Tier::CONFIDENT && ! $isResolved)
                                                    <flux:dropdown data-test="confident-disagree">
                                                        <flux:button
                                                            size="xs"
                                                            variant="outline"
                                                            data-test="confident-disagree-trigger"
                                                        >
                                                            {{ __('Disagree') }}
                                                        </flux:button>

                                                        <flux:menu>
                                                            <flux:menu.item
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                                data-test="confident-override-persistent"
                                                            >
                                                                {{ __('Mark as persistent') }}
                                                            </flux:menu.item>
                                                            <flux:menu.item
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                                data-test="confident-override-regeneratable"
                                                            >
                                                                {{ __('Mark as regeneratable') }}
                                                            </flux:menu.item>
                                                            <flux:menu.item
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                                data-test="confident-override-derived"
                                                            >
                                                                {{ __('Mark as derived') }}
                                                            </flux:menu.item>
                                                        </flux:menu>
                                                    </flux:dropdown>
                                                @elseif ($classification->tier === Tier::CONFIDENT && $isResolved)
                                                    @if (! $isEditing)
                                                        <div class="flex items-center gap-2">
                                                            <flux:badge color="green" data-test="confident-resolved">
                                                                {{ __('Resolved') }}: {{ $this->correctedNatures[$signature]?->label() }}
                                                            </flux:badge>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-correction"
                                                            >
                                                                {{ __('Edit') }}
                                                            </flux:button>
                                                        </div>
                                                    @else
                                                        <div class="flex flex-wrap items-center gap-1" data-test="edit-confident-actions">
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::PERSISTENT->value }}')"
                                                                loading="overrideConfident"
                                                                data-test="confident-override-persistent"
                                                            >
                                                                {{ __('Mark as persistent') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::REGENERATABLE->value }}')"
                                                                loading="overrideConfident"
                                                                data-test="confident-override-regeneratable"
                                                            >
                                                                {{ __('Mark as regeneratable') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="outline"
                                                                wire:click="overrideConfident({{ $classification->id }}, '{{ \App\Enums\DataNature::DERIVED->value }}')"
                                                                loading="overrideConfident"
                                                                data-test="confident-override-derived"
                                                            >
                                                                {{ __('Mark as derived') }}
                                                            </flux:button>
                                                            <flux:button
                                                                size="xs"
                                                                variant="ghost"
                                                                wire:click="toggleEdit('{{ $signature }}')"
                                                                data-test="edit-cancel"
                                                            >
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
                    </div>
                @endif
                    @endif
            </div>
        </div>
    @empty
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.magnifying-glass variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

            <flux:heading level="2" class="mt-4">{{ __('No classification results yet') }}</flux:heading>

            <flux:text class="mt-2 max-w-sm">
                {{ __('Add a server and run a discovery scan to generate classification results for its storage items.') }}
            </flux:text>

            <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                <flux:icon.plus variant="mini" />
                {{ __('Add a server') }}
            </flux:button>
        </div>
@endforelse

    <section class="w-full mt-16">
        <div class="flex items-center justify-between">
            <div>
                <flux:heading level="2" class="mb-2">{{ __('Resolution log') }}</flux:heading>
                <flux:subheading>{{ __('Your personal classification corrections. This log feeds curated-rule growth over time — review any entry as a curated rule via the Promote column.') }}</flux:subheading>
            </div>
        </div>

        @if ($this->resolutionLog->isEmpty())
            <div class="mt-6 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.clipboard class="size-10 text-zinc-400 dark:text-zinc-500" />
                <flux:heading level="3" class="mt-4">{{ __('No corrections yet') }}</flux:heading>
                <flux:text class="mt-2 max-w-sm">
                    {{ __('Resolve an UNKNOWN classification, confirm a LIKELY one, or override a CONFIDENT/LIKELY row to populate your resolution log.') }}
                </flux:text>
            </div>
        @else
            <div class="mt-6 overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Path signature') }}</flux:table.column>
                        <flux:table.column>{{ __('Data nature') }}</flux:table.column>
                        <flux:table.column>{{ __('Original tier') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column>{{ __('Mount type') }}</flux:table.column>
                        <flux:table.column>{{ __('Host OS') }}</flux:table.column>
                        <flux:table.column>{{ __('Application') }}</flux:table.column>
                        <flux:table.column>{{ __('Created') }}</flux:table.column>
                        <flux:table.column>{{ __('Promote') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->resolutionLog as $correction)
                            <flux:table.row :key="$correction->id">
                                <flux:table.cell>
                                    <span class="font-mono text-xs">{{ $correction->path_signature }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge :color="$correction->data_nature->badgeColor()">
                                        {{ $correction->data_nature->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge :color="$correction->original_tier->badgeColor()">
                                        {{ $correction->original_tier->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $correction->size_bytes !== null ? Number::fileSize($correction->size_bytes) : '—' }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    {{ $correction->mount_type?->label() ?? '—' }}
                                </flux:table.cell>
                                <flux:table.cell>{{ $correction->host_os ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $correction->host_application ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $correction->created_at->diffForHumans() }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    @php
                                        $snippet = $this->promoteSnippet[$correction->id] ?? null;
                                    @endphp
                                    @if ($snippet !== null)
                                        <flux:button
                                            size="xs"
                                            variant="outline"
                                            wire:click="togglePromote({{ $correction->id }})"
                                            data-test="promote-button"
                                        >
                                            {{ $this->isPromoting($correction->id) ? __('Hide snippet') : __('Review as curated rule') }}
                                        </flux:button>
                                    @else
                                        <flux:text class="text-zinc-400 text-xs">
                                            {{ __('Resolve a path from a live scan to enable promotion') }}
                                        </flux:text>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                            @if (($this->promoteSnippet[$correction->id] ?? null) !== null)
                                <flux:table.row :key="'promote-'.$correction->id" class="{{ $this->isPromoting($correction->id) ? '' : 'hidden' }}">
                                    <flux:table.cell :colspan="9">
                                        <pre class="bg-zinc-900 text-zinc-100 text-xs p-3 rounded overflow-x-auto font-mono whitespace-pre-wrap break-words">{{ $this->promoteSnippet[$correction->id] }}</pre>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endif
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endif
    </section>

    {{-- Bulk Resolve Modal --}}
    <flux:modal name="bulk-resolve" wire:model="showBulkResolveModal" @close="closeBulkResolveModal" class="max-w-2xl">
        @if ($this->bulkResolveServer !== null)
            @php
                $unresolvedClassifications = $this->bulkResolveUnresolvedClassifications;
                $totalSize = $this->bulkResolveTotalSize;
            @endphp
            <form wire:submit="bulkResolveUnresolved" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Resolve :count unresolved path(s)?', ['count' => $unresolvedClassifications->count()]) }}</flux:heading>
                    <flux:subheading class="mt-2">
                        {{ __('This will mark all unresolved paths on') }} <strong>{{ $this->bulkResolveServer->name }}</strong> {{ __('as the chosen data nature. The correction applies on the next classification run — no engine re-run happens now.') }}
                    </flux:subheading>
                </div>

                <div class="space-y-3 max-h-96 overflow-y-auto border border-zinc-200 dark:border-zinc-700 rounded-lg p-4">
                    <div class="text-sm text-zinc-500 dark:text-zinc-400 mb-2">
                        {{ __('Total size: :size', ['size' => $totalSize > 0 ? \Illuminate\Support\Number::fileSize($totalSize) : '—']) }}
                    </div>
                    @foreach ($unresolvedClassifications as $classification)
                        @php
                            $item = $classification->storageItem;
                            $appName = $item->application?->name ?? '—';
                        @endphp
                        <div class="flex items-center justify-between py-2 border-b border-zinc-100 dark:border-zinc-800 last:border-0">
                            <div class="flex-1 min-w-0">
                                <div class="font-mono text-sm truncate">{{ $appName }}: {{ $item->mount_path }}</div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $item->size_bytes > 0 ? \Illuminate\Support\Number::fileSize($item->size_bytes) : '—' }} · {{ $item->mount_type?->label() ?? '—' }}
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div>
                    <flux:label>{{ __('Data nature for all selected paths') }}</flux:label>
                    <flux:select wire:model.live="bulkResolveDataNature" class="mt-1 w-full">
                        <flux:select.option value="{{ \App\Enums\DataNature::PERSISTENT->value }}">{{ \App\Enums\DataNature::PERSISTENT->label() }}</flux:select.option>
                        <flux:select.option value="{{ \App\Enums\DataNature::REGENERATABLE->value }}">{{ \App\Enums\DataNature::REGENERATABLE->label() }}</flux:select.option>
                        <flux:select.option value="{{ \App\Enums\DataNature::DERIVED->value }}">{{ \App\Enums\DataNature::DERIVED->label() }}</flux:select.option>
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
