<?php

namespace App\Jobs;

use App\Contracts\ServerExecutor;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Models\Server;
use App\Services\ConnectionProbe;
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

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Server $server) {}

    public function handle(
        ConnectionProbe $probe,
        StorageDiscoveryService $discovery,
        ServerExecutor $executor,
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

            $this->server->update([
                'connection_status' => ServerConnectionStatus::CONNECTED,
                'last_scan_error' => null,
            ]);
        } catch (ConnectionException) {
            $this->failScan('Could not connect to the host. Check the hostname and SSH port.');
        } catch (AuthenticationException) {
            $this->failScan('SSH authentication failed. Check the SSH user and private key.');
        } catch (TimeoutException) {
            $this->failScan('A command on the host timed out. The host may be slow or unreachable; try again.');
        } finally {
            $executor->disconnect($this->server);
        }
    }

    private function failScan(string $message): void
    {
        $this->server->update([
            'connection_status' => ServerConnectionStatus::FAILED,
            'last_scan_error' => $message,
        ]);

        Log::error('ServerDiscoveryJob: scan failed', [
            'server_id' => $this->server->getKey(),
            'error' => $message,
        ]);
    }
}
