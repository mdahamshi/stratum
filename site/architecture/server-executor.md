# The ServerExecutor seam

Every host interaction in Stratum — discovery, classification signal gathering, backup,
restore, verification, cleanup — goes through one interface. Callers inject
`App\Contracts\ServerExecutor` and never know whether the backend is SSH or an agent
(`docs/architecture.md:7-27`; `app/Contracts/ServerExecutor.php:7-14`). This is what lets
the SSH transport be swapped later without touching call sites, and it is enforced as a
non-negotiable architectural rule (`AGENTS.md:39-42`).

## The contract

`ServerExecutor` has exactly two methods (`app/Contracts/ServerExecutor.php:30`, `:44`):

```php
public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult;
public function disconnect(Server $server): void;
```

- `execute()` returns a readonly `CommandResult` carrying an exit code, stdout and stderr
  with `successful()` / `failed()` helpers (`app/Contracts/CommandResult.php:11-31`).
  A non-zero exit code is a normal result, not an exception; the interface reserves
  exceptions for a failed connection or execution (`app/Contracts/ServerExecutor.php:28`).
  The SSH implementation can throw `ConnectionException`, `AuthenticationException`,
  `HostKeyMismatchException` or `TimeoutException` (`app/Services/SshServerExecutor.php:46-49`).
- `disconnect()` closes and evicts **one** server's cached session, leaving other
  servers' connections alone. It lives on the interface — not just the SSH class — so
  connection lifecycle can be managed without type-hinting the concrete executor
  (`app/Contracts/ServerExecutor.php:32-44`; decision recorded in `docs/architecture.md:18-23`).

The optional `$timeoutSeconds` is a per-call override for genuinely long reads. Every
`execute()` resets the window, so one long batched `du` never widens the deadline for the
commands that follow it in the session (`app/Contracts/ServerExecutor.php:16-25`,
`app/Services/SshServerExecutor.php:36-39`).

## v1 implementation: SshServerExecutor

`SshServerExecutor` is the only transport implementation
(`app/Services/SshServerExecutor.php:20`). It is registered as a singleton and aliased to
the interface (`app/Providers/AppServiceProvider.php:89-91`), so repeated `execute()` calls
within one request or job share a single authenticated session.

What the implementation owns:

- **Session cache.** Keyed by the server id plus a hash of
  `hostname:port|ssh_user|ssh_key_id`, so repointing a persisted server or rotating its
  key forces a fresh session instead of reusing the old one
  (`app/Services/SshServerExecutor.php:179-189`).
- **Trust-on-first-use host keys.** The first successful connection captures and persists
  the host-key fingerprint; every later connection compares against it and throws
  `HostKeyMismatchException` on a mismatch (`app/Services/SshServerExecutor.php:41-44`,
  `:107-125`). Discovery turns that exception into the explicit
  `HOST_KEY_MISMATCH` state (`app/Jobs/ServerDiscoveryJob.php:156`).
- **Timeout.** The default per-command window is `config('ssh.timeout', 30)`
  (`app/Providers/AppServiceProvider.php:109-111`), applied before every command and
  overridable per call (`app/Services/SshServerExecutor.php:75`).
- **Tainted channels.** A lost connection or timeout evicts the cached session, so the
  next call reconnects instead of reusing an unusable exec channel
  (`app/Services/SshServerExecutor.php:81-89`).
- **Batch cleanup.** `disconnectAll()` is implementation-only (not on the interface).
  The HTTP/console terminating listener calls it, but queue workers do not fire
  `terminating` between jobs, so long-running jobs must call it explicitly
  (`app/Providers/AppServiceProvider.php:151-160`; `app/Services/SshServerExecutor.php:151-158`).

The only other `implements ServerExecutor` in `app/` is an anonymous proxy inside
`BackupRunner`: during a fresh-mode migration it wraps the real executor so an in-flight
command can abort when the restore row is canceled (`app/Services/Backup/BackupRunner.php:124-133`).
It decorates the executor; it is not a second transport.

## Who depends on the seam

Consumers inject the interface, not the class — for example
`ServerDiscoveryJob` (`app/Jobs/ServerDiscoveryJob.php:101`),
`StorageDiscoveryService` (`app/Services/StorageDiscoveryService.php:183`) and
`BackupRunner` (`app/Services/Backup/BackupRunner.php:67`), with the restore, deploy,
measurement and verification services following the same pattern. Because of this,
remote commands stay raw POSIX/coreutils output (or Docker's JSON output format) and
parsing happens in PHP on the Laravel side (`AGENTS.md:44-47`).

Root-written trees also cross the seam: `RootTree` prepares boundaries, moves and removes
trees through the executor (`app/Services/Shared/RootTree.php:36`, `:251`, `:327`) and is
bound with the shared executor instance (`app/Providers/AppServiceProvider.php:94-96`).
The protocol — `mkdir -p` plus a non-recursive `chown` through a root container, never
recursive `chown`, never restic as the SSH user — is owned by that service
(`AGENTS.md:86`).

## The documented exception

The restore file browser is the one control-plane path that does not open a shell on the
target host. The `SnapshotBrowser` binding selects `TargetHostResticBrowser` (which wraps
`ServerExecutor`) only when `browse_runtime` is `target`; any other value — including
unknown values — resolves to `ControlPlaneResticBrowser`, which runs the local restic
binary through `ResticProcessRunner` (`app/Providers/AppServiceProvider.php:129-135`).
The rationale is recorded in
[`docs/build-order/phase-19-restore-file-browser.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/build-order/phase-19-restore-file-browser.md)
lines 69–89. Treat it as the exception it is: it is a local control-plane process, not a
host command path.

## Deliberately deferred: no agent

`AgentServerExecutor` is **not built**. A Go agent only gets built once continuous
monitoring or SSH latency is a proven bottleneck (`docs/architecture.md:24-25`;
`docs/roadmap.md:28-30`, `:307`), and the deferral is repeated in the non-negotiable rules
(`AGENTS.md:39-42`). Do not scaffold one speculatively.

Also non-negotiable at this seam (`AGENTS.md:49-52`): never SSH as root by default.
Connections use a dedicated non-root user with `docker` group membership; commands that
need elevation (`lsblk`, `dmidecode` variants) go through narrowly scoped sudoers rules,
never a blanket root session.

## See also

- [`docs/architecture.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/architecture.md) §Execution abstraction — the frozen decision and its amendment history.
- [`docs/roadmap.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/roadmap.md) — the SSH-only-v1 decision and "Deliberately deferred" list.
- [Models & relations](./models-and-relations.md) — the `Server` row, `host_key_fingerprint` and the connection-status state machine.
- [Job / queue topology](./job-queue-topology.md) — where discovery/backup/restore/verification execute, and why their timeouts are long.
