<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Models\HostFact;
use App\Models\Server;
use App\Services\ConnectionProbe\DiskLayoutParser;
use App\Services\ConnectionProbe\DockerVersionParser;
use App\Services\ConnectionProbe\OsParser;

/**
 * Gathers a host's connection-level facts in a single SSH session.
 *
 * Runs uname, docker version, docker info, df, lsblk and findmnt against the
 * server. All six are dispatched through ServerExecutor (never raw SSH); the
 * executor's existing per-server connection cache keeps them on one underlying
 * SSH connection rather than six. Each command's raw POSIX/JSON output is parsed
 * in PHP and folded into a single HostFact row, upserted keyed on server_id.
 *
 * When the batch finishes the server's cached connection is disconnected via
 * $executor->disconnect($server) — not disconnectAll(), so other servers' cached
 * sessions are left untouched.
 */
class ConnectionProbe
{
    public function __construct(protected ServerExecutor $executor) {}

    public function probe(Server $server): HostFact
    {
        $uname = $this->executor->execute($server, 'uname -a');
        $dockerVersion = $this->executor->execute($server, "docker version --format '{{json .}}'");
        $dockerInfo = $this->executor->execute($server, "docker info --format '{{json .}}'");
        $df = $this->executor->execute($server, 'df -h');
        $lsblk = $this->executor->execute($server, 'lsblk -J');
        $findmnt = $this->executor->execute($server, 'findmnt -J');

        $os = OsParser::parse($uname->stdout);
        $diskLayout = DiskLayoutParser::parse($lsblk->stdout, $findmnt->stdout, $df->stdout);

        try {
            return HostFact::updateOrCreate(
                ['server_id' => $server->getKey()],
                [
                    'os' => $os['os'],
                    'kernel' => $os['kernel'],
                    'docker_version' => DockerVersionParser::parse($dockerVersion->stdout),
                    'disk_layout' => $diskLayout,
                    'probed_at' => now(),
                ] + $this->additionalFacts($server),
            );
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * Extension point for Phase 1.3 (Proxmox guest detection).
     *
     * docker info is run above as a reachability/capability check — a stopped or
     * absent daemon surfaces as a non-zero exit without aborting the probe — but
     * its output is deliberately not persisted to any HostFact column. docker
     * info describes the daemon's configuration (storage driver, etc.), not the
     * disk layout, so folding it into disk_layout would mislead readers of that
     * column. If a docker info field is genuinely needed later (e.g. storage
     * driver for the Disk Layout Advisor, Phase 4.5), add it via a deliberate
     * migration rather than forcing it into disk_layout.
     *
     * Phase 1.3 appends dmidecode/guest-signal commands to the batch above and
     * returns the is_proxmox_guest / proxmox_guest_type / proxmox_storage_pools
     * column values here to merge into the same upsert. Empty until then.
     *
     * @return array<string, mixed>
     */
    protected function additionalFacts(Server $server): array
    {
        return [];
    }
}
