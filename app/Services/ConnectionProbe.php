<?php

namespace App\Services;

use App\Contracts\ServerExecutor;
use App\Enums\ProxmoxGuestType;
use App\Exceptions\ConnectionProbeFailedException;
use App\Models\HostFact;
use App\Models\Server;
use App\Services\ConnectionProbe\DiskLayoutParser;
use App\Services\ConnectionProbe\DockerVersionParser;
use App\Services\ConnectionProbe\OsParser;
use App\Services\ConnectionProbe\ProxmoxGuestDetector;

/**
 * Gathers a host's connection-level facts in a single SSH session.
 *
 * Runs uname, docker version, docker info, df, lsblk, findmnt and the two
 * Proxmox guest-detection signals (see CONTAINER_SIGNAL_COMMAND /
 * DMI_VENDOR_COMMAND) against the server. All of them are dispatched through
 * ServerExecutor (never raw SSH); the executor's existing per-server connection
 * cache keeps them on one underlying SSH connection rather than one per
 * command. Each command's raw POSIX/JSON output is parsed in PHP and folded
 * into a single HostFact row, upserted keyed on server_id.
 *
 * When the batch finishes the server's cached connection is disconnected via
 * $executor->disconnect($server) — not disconnectAll(), so other servers' cached
 * sessions are left untouched.
 */
class ConnectionProbe
{
    /**
     * systemd's world-readable copy of the $container env var it received as
     * PID 1 (e.g. "lxc"). Readable without sudo, unlike /proc/1/environ.
     */
    public const CONTAINER_SIGNAL_COMMAND = 'cat /run/systemd/container';

    /**
     * DMI system vendor, world-readable via sysfs. QEMU/KVM guests report
     * "QEMU" or "KVM"; dmidecode would need root, sysfs does not.
     */
    public const DMI_VENDOR_COMMAND = 'cat /sys/class/dmi/id/sys_vendor';

    public function __construct(protected ServerExecutor $executor) {}

    public function probe(Server $server): HostFact
    {
        $uname = $this->executor->execute($server, 'uname -a');
        $dockerVersion = $this->executor->execute($server, "docker version --format '{{json .}}'");
        $dockerInfo = $this->executor->execute($server, "docker info --format '{{json .}}'");
        $df = $this->executor->execute($server, 'df -h');
        $lsblk = $this->executor->execute($server, 'lsblk -J');
        $findmnt = $this->executor->execute($server, 'findmnt -J');
        $containerSignal = $this->executor->execute($server, self::CONTAINER_SIGNAL_COMMAND);
        $dmiVendor = $this->executor->execute($server, self::DMI_VENDOR_COMMAND);

        $os = OsParser::parse($uname->stdout);
        $diskLayout = DiskLayoutParser::parse($lsblk->stdout, $findmnt->stdout, $df->stdout);

        try {
            if ($findmnt->failed() || $diskLayout['findmnt'] === []) {
                throw new ConnectionProbeFailedException('Could not read the host mount table (findmnt -J). Shared mounts cannot be detected until this works; install util-linux and retry (Debian/Ubuntu: apt install util-linux).');
            }

            return HostFact::updateOrCreate(
                ['server_id' => $server->getKey()],
                [
                    'os' => $os['os'],
                    'kernel' => $os['kernel'],
                    'docker_version' => DockerVersionParser::parse($dockerVersion->stdout),
                    'disk_layout' => $diskLayout,
                    'probed_at' => now(),
                ] + $this->additionalFacts($server, $containerSignal->stdout, $dmiVendor->stdout, $lsblk->stdout),
            );
        } finally {
            $this->executor->disconnect($server);
        }
    }

    /**
     * Phase 1.3 Proxmox guest-detection facts.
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
     * The two guest-signal commands run in the same batch above; this folds
     * their parsed is_proxmox_guest / proxmox_guest_type / proxmox_storage_pools
     * values into the same HostFact upsert. Container and DMI signals were
     * chosen over sudo-requiring dmidecode so no sudoers rule is needed (see
     * ProxmoxGuestDetector).
     *
     * @return array{is_proxmox_guest: bool, proxmox_guest_type: ProxmoxGuestType|null, proxmox_storage_pools: list<string>|null}
     */
    protected function additionalFacts(Server $server, string $containerSignal, string $dmiVendor, string $lsblk): array
    {
        return ProxmoxGuestDetector::detect($containerSignal, $dmiVendor, $lsblk);
    }
}
