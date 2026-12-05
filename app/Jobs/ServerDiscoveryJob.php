<?php

namespace App\Jobs;

use App\Contracts\ServerExecutor;
use App\Enums\AlertType;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\ConnectionProbeFailedException;
use App\Exceptions\DiscoveryFailedException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\Alert;
use App\Models\AlertDismissal;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\UserClassificationCorrection;
use App\Services\BackupPlanBuilder;
use App\Services\ClassificationRunner;
use App\Services\ConnectionProbe;
use App\Services\DiskLayout\EscalationResolver;
use App\Services\StorageDiscoveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Scans a server's storage off the request cycle.
 *
 * Set up by the Add-Server form (and the show page's re-scan) by flipping the
 * server to CONNECTING and dispatching this job; it runs ConnectionProbe then
 * StorageDiscoveryService on a Horizon worker (both long-running, so never in
 * an HTTP request — see build-order.md §1.7, resolved to a queued job + loading
 * state). Each step updates the server's connection_status so the UI can poll
 * and show progress.
 *
 * After discovery succeeds, the job chains ClassificationRunner and
 * BackupPlanBuilder while status is still DISCOVERING — a three-step pipeline:
 * probe → discover → classify → build. Zero classified items skips the build
 * entirely (no BackupPlan row) and still flips CONNECTED — an empty host is
 * not an error.
 *
 * Failures invert to FAILED with a human-readable last_scan_error and are
 * swallowed (never rethrown) — an SSH scan failure is data about the host, not
 * a queue-level bug to retry forever; the user retries deliberately from the UI.
 * Sessions are always disconnected afterwards: Horizon workers don't fire
 * Laravel's terminating callback, so the caller — not the framework — owns the
 * teardown (see .ai/rules/services.md).
 */
class ServerDiscoveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * A scan whose Server was deleted before the worker dequeued it is discarded
     * rather than failed. Without this guard, SerializesModels' restoreModel()
     * firstOrFail() throws ModelNotFoundException (seen in failed_jobs for a
     * server the user had already removed) and strands a permanent corpse for a
     * host that no longer exists.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * Upper bound on how long a scan may legitimately run before the UI may
     * assume the worker died (OOM, Horizon down) and reclaim a stuck
     * CONNECTING/DISCOVERING row via reScan. No status touch for this long
     * means no live worker; a real scan updates the row at every step.
     */
    public const MAX_SCAN_WINDOW_SECONDS = 7200;

    /** Wall-clock ceiling; matches the `discovery` Horizon supervisor. */
    public int $timeout = 7200;

    /** One attempt: a scan whose server was deleted is discarded via deleteWhenMissingModels. */
    public int $tries = 1;

    public function __construct(public Server $server)
    {
        // Dedicated long-timeout Horizon queue (GF-12): the discovery supervisor
        // in config/horizon.php allows up to MAX_SCAN_WINDOW_SECONDS (7200s), so
        // a scan is never killed mid-`du` by supervisor-1's 60s default timeout.
        //
        // Set via onQueue() rather than redeclaring $queue: Illuminate\Bus\Queueable
        // already declares `public $queue;` (untyped, no default). PHP 8.5 fatals
        // on a using-class property redeclaration whose type/default is
        // incompatible with the trait's — `public string $queue = 'discovery';`
        // was exactly that.
        //
        // Route onto the redis-long connection (GF-14b): retry_after 8100s matches
        // the supervisor's 7200s max scan window, so a long discovery run is never
        // re-reserved/duplicated by the default 90s retry_after on the redis connection.
        $this->onConnection('redis-long');
        $this->onQueue('discovery');
    }

    public function handle(
        ConnectionProbe $probe,
        StorageDiscoveryService $discovery,
        ServerExecutor $executor,
        ClassificationRunner $classificationRunner,
        BackupPlanBuilder $builder,
    ): void {
        $status = $this->server->connection_status;

        if ($status !== ServerConnectionStatus::CONNECTING && $status !== ServerConnectionStatus::PENDING) {
            // Already CONNECTED (a prior run finished), FAILED, or another
            // worker is mid-scan (DISCOVERING) — do not double-scan.
            return;
        }

        try {
            $this->server->update([
                'connection_status' => ServerConnectionStatus::CONNECTING,
                'last_scan_error' => null,
            ]);

            $probe->probe($this->server);

            $this->server->update(['connection_status' => ServerConnectionStatus::DISCOVERING]);

            $discovery->discover($this->server);

            try {
                $classified = $classificationRunner->run($this->server);
            } catch (\Throwable $e) {
                $this->failScan('Scan failed during classification: '.$e->getMessage(), $e);

                return;
            }

            if ($classified > 0) {
                try {
                    $builder->build($this->server);
                } catch (\Throwable $e) {
                    $this->failScan('Scan failed during plan build: '.$e->getMessage(), $e);

                    return;
                }
            }

            $this->sweepAdvisories();

            $this->resolveDriftAlerts();

            $this->server->update([
                'connection_status' => ServerConnectionStatus::CONNECTED,
                'last_scan_error' => null,
            ]);
        } catch (ConnectionException $e) {
            $this->failScan('Could not connect to the host. Check the hostname and SSH port.', $e);
        } catch (AuthenticationException $e) {
            $this->failScan('SSH authentication failed. Check the SSH user and private key.', $e);
        } catch (TimeoutException $e) {
            $this->failScan('A command on the host timed out. The host may be slow or unreachable; try again.', $e);
        } catch (HostKeyMismatchException $e) {
            $this->failScan('The host key has changed since the last connection. This may indicate a MITM attack or a legitimate server reinstall. Explicit acceptance is required.', $e, ServerConnectionStatus::HOST_KEY_MISMATCH);
        } catch (DiscoveryFailedException $e) {
            // A discovery command came back non-zero (e.g. the Docker daemon is
            // unreachable) — a failed probe, not an empty host. Same FAILED +
            // last_scan_error state as the SSH failures above, with its own
            // message; discovery already left stored items untouched.
            $this->failScan('Could not list containers on the host. The Docker daemon may be down or unreachable — check it and retry the scan.', $e);
        } catch (ConnectionProbeFailedException $e) {
            $this->failScan($e->getMessage(), $e);
        } catch (\Throwable $e) {
            // A PHP-level failure (phpseclib internals, unexpected parse output,
            // TypeError, ...) is still data about the host's scan, not a queue
            // bug to retry forever — persist FAILED so the UI isn't stuck in
            // DISCOVERING, and surface the real message for diagnosis.
            $this->failScan('Scan failed unexpectedly: '.$e->getMessage(), $e);
        } finally {
            try {
                $executor->disconnect($this->server);
            } catch (\Throwable $e) {
                Log::error('ServerDiscoveryJob: disconnect failed', [
                    'server_id' => $this->server->getKey(),
                    'exception' => $e,
                ]);
            }
        }
    }

    private function sweepAdvisories(): void
    {
        $hostFact = $this->server->hostFacts()->latest('probed_at')->first();

        $storageItems = $this->server->storageItems()->with('classifications')->get();

        $flagged = [];

        if ($hostFact !== null) {
            $correctedNatures = UserClassificationCorrection::query()
                ->where('user_id', $this->server->user_id)
                ->get(['path_signature', 'data_nature'])
                ->mapWithKeys(fn (UserClassificationCorrection $c): array => [
                    $c->path_signature => $c->data_nature,
                ]);

            $flagged = EscalationResolver::evaluate($hostFact, $storageItems, $correctedNatures);
        }

        $flaggedIds = collect($flagged)->pluck('id')->all();

        $serverStorageItemIds = $this->server->storageItems()->pluck('id');

        $existingAdvisories = DiskLayoutAdvisory::query()->whereIn('storage_item_id', $serverStorageItemIds)->get();

        foreach ($existingAdvisories as $advisory) {
            if ($advisory->status === DiskLayoutAdvisoryStatus::STALE) {
                if (in_array($advisory->storage_item_id, $flaggedIds, true)) {
                    $advisory->update(['status' => DiskLayoutAdvisoryStatus::DETECTED]);
                }

                continue;
            }

            if (! in_array($advisory->storage_item_id, $flaggedIds, true)) {
                $advisory->update(['status' => DiskLayoutAdvisoryStatus::STALE]);
            }
        }

        if ($flagged === []) {
            return;
        }

        $existingItemIds = DiskLayoutAdvisory::query()
            ->whereIn('storage_item_id', collect($flagged)->pluck('id'))
            ->pluck('storage_item_id')
            ->flip();

        foreach ($flagged as $item) {
            if ($existingItemIds->has($item->id)) {
                continue;
            }

            DiskLayoutAdvisory::create([
                'storage_item_id' => $item->id,
                'proxmox_guest_type' => $hostFact->proxmox_guest_type,
                'status' => DiskLayoutAdvisoryStatus::DETECTED,
            ]);
        }
    }

    private function resolveDriftAlerts(): void
    {
        // A successful scan re-establishes the known-mount/app baseline, so the
        // current NEW_MOUNTS/NEW_APPS coverage gaps are resolved. Purge the
        // dismissals too: dismissal acknowledges the current episode only — a
        // future gap must be able to re-nag (this is what makes dismissal safe).
        Alert::query()
            ->where('server_id', $this->server->getKey())
            ->whereIn('alert_type', [AlertType::NEW_MOUNTS, AlertType::NEW_APPS])
            ->delete();

        AlertDismissal::query()
            ->where('server_id', $this->server->getKey())
            ->whereIn('dedup_key', [
                sprintf('new_mounts:%d', $this->server->getKey()),
                sprintf('new_apps:%d', $this->server->getKey()),
            ])
            ->delete();
    }

    private function failScan(string $message, ?\Throwable $exception = null, ServerConnectionStatus $status = ServerConnectionStatus::FAILED): void
    {
        $this->server->update([
            'connection_status' => $status,
            'last_scan_error' => $message,
        ]);

        Log::error('ServerDiscoveryJob: scan failed', [
            'server_id' => $this->server->getKey(),
            'error' => $message,
            'exception' => $exception,
        ]);
    }
}
