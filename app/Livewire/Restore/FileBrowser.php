<?php

namespace App\Livewire\Restore;

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticRepositoryBusyException;
use App\Services\Restore\SnapshotBrowser;
use App\Support\ByteSize;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Nested Livewire file browser for a restic snapshot (phase 19e).
 *
 * The restore wizard passes ONLY owned server/backup ids. This component
 * re-resolves both through the same user-scoped queries the wizard uses —
 * never a bare client-sent id — and authorizes FIRST in every action and in
 * every computed that touches a model (16c lesson). A client-sent directory
 * path is re-validated server-side (absolute, no `..`, and reachable from one
 * of the snapshot's own path roots); a forged path fails closed with an error
 * and never reaches `ResticWrapper::listDirectory`.
 *
 * @property-read ?Server $server
 * @property-read ?Backup $backup
 * @property-read ?string $snapshotId
 * @property-read array<string, string> $env
 * @property-read array<int, string> $roots
 * @property-read array<int, array{name: string, path: string}> $breadcrumbs
 * @property-read int $selectionCount
 * @property-read int $maxSelection
 * @property-read bool $selectAll
 */
final class FileBrowser extends Component
{
    #[Locked]
    public int $serverId;

    #[Locked]
    public int $backupId;

    /** Current directory being listed, always absolute. */
    public string $currentDir = '/';

    /**
     * Selected snapshot paths across every directory browsed this session.
     *
     * @var list<string>
     */
    public array $selectedPaths = [];

    /** Whether at least one successful listing has been rendered (distinguishes "not browsed yet" from empty). */
    public bool $hasListed = false;

    /** Fails-closed validation error, shown distinct from the empty state. */
    public ?string $error = null;

    /** @var array{entries: list<array{path: string, name: string, type: string, size: int|null, mtime: string|null}>, truncated: bool} */
    public array $listing = ['entries' => [], 'truncated' => false];

    /**
     * In-request memo of the snapshot's path roots. Never a public property:
     * a tampered roots list would defeat the path validation below, so roots
     * are always re-derived server-side from the snapshot itself.
     *
     * @var list<string>
     */
    private array $cachedRoots = [];

    /**
     * @param  list<string>  $selectedPaths
     */
    public function mount(int $serverId, int $backupId, array $selectedPaths = []): void
    {
        $this->serverId = $serverId;
        $this->backupId = $backupId;
        $this->currentDir = '/';
        /** @var list<string> $selectedPaths */
        $this->selectedPaths = $selectedPaths;
        $this->hasListed = false;
        $this->listing = ['entries' => [], 'truncated' => false];
        $this->error = null;
    }

    /**
     * The server, re-resolved through the authenticated user's own collection.
     */
    #[Computed]
    public function server(): ?Server
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->where('id', $this->serverId)
            ->first();
    }

    /**
     * The backup, re-resolved through the server's own restorable backups (the
     * same shape the wizard's computed collection uses).
     */
    #[Computed]
    public function backup(): ?Backup
    {
        $server = $this->server;

        if ($server === null) {
            return null;
        }

        return Backup::query()
            ->where('server_id', $server->id)
            ->where('id', $this->backupId)
            ->where('status', BackupStatus::COMPLETED)
            ->whereNotNull('snapshot_id')
            ->whereHas('repository.destination', fn ($query) => $query->where('user_id', Auth::id()))
            ->with('repository.destination')
            ->first();
    }

    #[Computed]
    public function snapshotId(): ?string
    {
        return $this->backup?->snapshot_id;
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function env(): array
    {
        $backup = $this->backup;

        if ($backup === null) {
            return [];
        }

        $this->authorize('view', $backup->repository);

        return app(ResticRepository::class)->build($backup->repository->destination, $backup->repository)['env'];
    }

    /**
     * The snapshot's own path roots, fetched from the existing `restic
     * snapshots` call. Memoized per request; never trusted from component state.
     *
     * @return list<string>
     */
    #[Computed]
    public function roots(): array
    {
        if ($this->cachedRoots !== []) {
            return $this->cachedRoots;
        }

        $backup = $this->backup;
        $snapshotId = $this->snapshotId;
        $env = $this->env;

        if ($backup === null || $snapshotId === null || $env === []) {
            return [];
        }

        $this->authorize('view', $backup);

        try {
            $this->cachedRoots = app(SnapshotBrowser::class)
                ->snapshotRoots($backup->server, $snapshotId, $env);
        } catch (\Throwable $e) {
            // A listing can't run without proven roots — fail closed.
            $this->cachedRoots = [];

            Log::error('FileBrowser: roots failed', [
                'backup_id' => $backup->id,
                'snapshot_id' => $snapshotId,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->cachedRoots;
    }

    /**
     * Breadcrumb trail, one crumb per path segment.
     *
     * @return list<array{name: string, path: string}>
     */
    #[Computed]
    public function breadcrumbs(): array
    {
        $trimmed = trim($this->currentDir, '/');
        $parts = $trimmed === '' ? [] : explode('/', $trimmed);

        $breadcrumbs = [['name' => '/', 'path' => '/']];
        $path = '';

        foreach ($parts as $part) {
            $path .= '/'.$part;
            $breadcrumbs[] = ['name' => $part, 'path' => $path];
        }

        return $breadcrumbs;
    }

    #[Computed]
    public function selectionCount(): int
    {
        return count($this->selectedPaths);
    }

    #[Computed]
    public function maxSelection(): int
    {
        return (int) Config::get('restore.browse_max_selected', 50);
    }

    #[Computed]
    public function selectAll(): bool
    {
        $entries = $this->listing['entries'];

        if ($entries === []) {
            return false;
        }

        $entryPaths = array_column($entries, 'path');

        return array_diff($entryPaths, $this->selectedPaths) === [];
    }

    /**
     * List the given directory in the snapshot.
     *
     * Bounded-synchronous (GF-26 precedent): no queue, no persistent container.
     * The directory path is re-validated server-side before any host command.
     */
    public function browseDirectory(string $dir): void
    {
        $server = $this->server;
        $backup = $this->backup;

        $this->authorize('view', $server);
        $this->authorize('view', $backup);

        if ($server === null || $backup === null || $backup->snapshot_id === null) {
            $this->error = 'This backup cannot be browsed.';
            $this->listing = ['entries' => [], 'truncated' => false];
            $this->hasListed = false;

            return;
        }

        $validatedDir = $this->validateAndResolveDirectory($dir);

        if ($validatedDir === null) {
            $this->error = 'Invalid directory path.';
            $this->listing = ['entries' => [], 'truncated' => false];
            $this->hasListed = false;

            return;
        }

        $this->error = null;

        try {
            $result = app(SnapshotBrowser::class)
                ->listDirectory($server, $backup->snapshot_id, $validatedDir, $this->env);

            $this->listing = $result;
            $this->currentDir = $validatedDir;
            $this->hasListed = true;
        } catch (ResticRepositoryBusyException) {
            $this->error = null;
            $this->dispatch('toast', text: 'Repository busy — try again shortly', variant: 'error');
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'timed out')) {
                $this->error = null;
                $this->dispatch('toast', text: 'Listing timed out — please try again', variant: 'error');
            } else {
                $this->error = 'Failed to list directory.';
                $this->listing = ['entries' => [], 'truncated' => false];
                $this->hasListed = false;

                Log::error('FileBrowser: browseDirectory failed', [
                    'backup_id' => $backup->id,
                    'snapshot_id' => $backup->snapshot_id,
                    'directory' => $validatedDir,
                    'error' => $e->getMessage(),
                ]);
            }
        } catch (\Throwable $e) {
            $this->error = 'An unexpected error occurred.';
            $this->listing = ['entries' => [], 'truncated' => false];
            $this->hasListed = false;

            Log::error('FileBrowser: browseDirectory failed', [
                'backup_id' => $backup->id,
                'snapshot_id' => $backup->snapshot_id,
                'directory' => $validatedDir,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function navigateToBreadcrumb(string $path): void
    {
        $this->browseDirectory($path);
    }

    public function navigateToRoot(): void
    {
        $this->browseDirectory('/');
    }

    /**
     * Toggle a single path in the selection.
     *
     * The `browse_max_selected` cap is enforced server-side: an over-cap
     * selection is refused with a visible message, never silently trimmed.
     */
    public function toggleSelection(string $path): void
    {
        $this->authorize('view', $this->server);
        $this->authorize('view', $this->backup);

        $validatedPath = $this->validateAndResolveDirectory($path);

        if ($validatedPath === null) {
            $this->dispatch('toast', text: 'Invalid path.', variant: 'error');

            return;
        }

        $key = array_search($validatedPath, $this->selectedPaths, true);

        if ($key !== false) {
            $this->selectedPaths = array_values(array_diff($this->selectedPaths, [$validatedPath]));

            return;
        }

        if (count($this->selectedPaths) >= $this->maxSelection) {
            $this->dispatch('toast', text: "Selection limit of {$this->maxSelection} paths reached.", variant: 'error');

            return;
        }

        $this->selectedPaths[] = $validatedPath;
    }

    /**
     * Select or deselect every visible entry. A select-all that would breach
     * the cap is refused whole with a visible message — never partially applied.
     */
    public function toggleSelectAll(): void
    {
        $this->authorize('view', $this->server);
        $this->authorize('view', $this->backup);

        $entryPaths = array_column($this->listing['entries'], 'path');

        // Computed properties are memoized for the request, so evaluate
        // "all selected" from raw state here rather than $this->selectAll —
        // otherwise the render after this mutation would show a stale checkbox.
        $allSelected = $entryPaths !== [] && array_diff($entryPaths, $this->selectedPaths) === [];

        if ($allSelected) {
            $this->selectedPaths = array_values(array_diff($this->selectedPaths, $entryPaths));

            return;
        }

        $newPaths = array_values(array_diff($entryPaths, $this->selectedPaths));

        if (count($this->selectedPaths) + count($newPaths) > $this->maxSelection) {
            $this->dispatch('toast', text: "Selection limit of {$this->maxSelection} paths reached.", variant: 'error');

            return;
        }

        $this->selectedPaths = array_values(array_unique(array_merge($this->selectedPaths, $entryPaths)));
    }

    public function clearSelection(): void
    {
        $this->authorize('view', $this->server);
        $this->authorize('view', $this->backup);

        $this->selectedPaths = [];
    }

    /**
     * Emit the current selection to the parent component to apply and close the modal.
     */
    public function applySelection(): void
    {
        $this->authorize('view', $this->server);
        $this->authorize('view', $this->backup);

        // Re-assert the cap on the OUTGOING selection: toggleSelection and
        // toggleSelectAll refuse an over-cap mutation, but a hostile client can
        // set the public $selectedPaths array directly, so the apply boundary
        // must refuse it too rather than hand an over-cap list to the wizard.
        if (count($this->selectedPaths) > $this->maxSelection) {
            $this->dispatch('toast', text: "Selection limit of {$this->maxSelection} paths reached.", variant: 'error');

            return;
        }

        $this->dispatch('apply-selection', paths: $this->selectedPaths);
    }

    public function render(): View
    {
        return view('components.restore.file-browser');
    }

    /**
     * Resolve and validate a client-sent directory against the snapshot roots.
     *
     * Returns the normalized absolute path, or null to fail closed.
     */
    private function validateAndResolveDirectory(string $dir): ?string
    {
        if (! str_starts_with($dir, '/')) {
            return null;
        }

        if (str_contains($dir, '..')) {
            return null;
        }

        $dir = '/'.ltrim((string) preg_replace('#/+#', '/', $dir), '/');

        if ($dir === '/') {
            return '/';
        }

        $roots = $this->roots;

        foreach ($roots as $root) {
            $root = rtrim($root, '/');

            if ($root === '') {
                continue;
            }

            // Under a snapshot root (a descendant) …
            if ($dir === $root || str_starts_with($dir, $root.'/')) {
                return $dir;
            }

            // … or an ancestor of one, so the user can descend from `/` into a
            // root. restic still returns snapshot contents only, so this never
            // exposes data outside the snapshot.
            if (str_starts_with($root, $dir.'/')) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * Render a byte count for display. Directories have a null size and render
     * the null-sigma '—', never '0 B'.
     */
    public function formatSize(?int $size): string
    {
        return ByteSize::from($size)->toNullableHuman();
    }

    public function formatMtime(?string $mtime): string
    {
        if ($mtime === null) {
            return '—';
        }

        try {
            return Carbon::parse($mtime)->diffForHumans();
        } catch (\Throwable) {
            return $mtime;
        }
    }
}
