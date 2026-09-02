---
paths:
  - app/Services/SshConnection.php
  - app/Services/SshServerExecutor.php
  - app/Services/ConnectionProbe.php
---

# Services

## SshConnection seam (phpseclib)
SSH execution lives behind SshServerExecutor only, which depends on the SshConnection wrapper (app/Services/SshConnection.php) so the SSH library can be mocked in tests. Do not bypass either. SshConnection wraps phpseclib (phpseclib4\Net\SSH2) — pure PHP, no ext-ssh2 C extension install required. It authenticates directly from in-memory private key content (Server.ssh_key is a text col holding PEM content, NOT a file path) via PublicKeyLoader::loadPrivateKey(). phpseclib connects lazily on login, so TCP connection errors surface as ConnectionException from authPublicKey(), not connect(). Exceptions are translated: ServiceUnavailableException/ConnectionClosedException → ConnectionException, phpseclib TimeoutException → our TimeoutException, login()===false or NoKeyLoadedException → AuthenticationException.

## SSH timeout (phpseclib)
Timeout is configurable via config/ssh.php key `ssh.timeout` (default 30s, overridable through the SSH_TIMEOUT env var). It is injected into SshConnection's constructor (app/Services/SshConnection.php) from that config and passed to phpseclib's SSH2 constructor as the `$timeout` param. A single value covers BOTH connection establishment and per-command execution: phpseclib's `connect()` and `initExec()` each reseed the read `curTimeout` from the constructor-set `timeout`, so the same knob bounds the handshake and long-running exec() calls. On timeout phpseclib throws (phpseclib4\Exception)TimeoutException, which SshConnection translates to our App\Exceptions\TimeoutException — thrown from either authPublicKey() (connection establishment) or exec() (command execution).

## SshServerExecutor exception contract
All host interaction goes through ServerExecutor (SshServerExecutor is the only v1 impl). execute() maps SSH lifecycle to three distinct, catchable exceptions: App\Exceptions\ConnectionException (connect/exec failure), AuthenticationException (key auth failure), TimeoutException (connection establishment or command execution timeout). Non-zero remote exit codes are NOT exceptions — they flow through CommandResult::exitCode. Never catch these into a generic RuntimeException.

## Connection cache key: Server id + credential hash; cleanup explicit only
SshServerExecutor caches one authenticated SSH session per server so commands within a request/job reuse a session. Cache key = Server->id + md5(ssh_user|ssh_key) (fallback hostname:port when unsaved) — never key by hostname:port alone, since two Servers sharing host:port (different ssh_user/ssh_key) must not reuse each other's session; the cred hash also auto-invalidates on credential rotation. Callers/jobs must call disconnectAll() (or disconnect($server)) when a batch is done. Do NOT depend on a request-terminating listener as cleanup: Horizon/queue workers don't fire Laravel's `terminating` between jobs (verified in Worker::process), so that listener would leak connections across jobs. The AppServiceProvider terminating listener is only a safety net for HTTP requests/console. SshServerExecutor is a container singleton so all callers share the cache. ServerExecutor interface contracts: execute(Server,string):CommandResult for remote commands, and disconnect(Server):void (added 2026-09-02) for releasing a single server's cached connection through the abstraction.

## ConnectionProbe consumes ServerExecutor (interface), not the concrete class
ConnectionProbe type-hints the ServerExecutor interface (added 2026-09-02) and relies on disconnect(Server) living on the interface so hosts manage connection lifecycle without binding to SshServerExecutor. The one-session-per-server cache still comes from SshServerExecutor's implementation. disk_layout JSON folds lsblk (blockdevices verbatim) + findmnt (filesystems verbatim) + df rows. docker info (--format json) is run as a reachability check only and deliberately NOT persisted — no column maps to it; a future field (e.g. storage driver for Disk Layout Advisor) needs a deliberate migration. Proxmox fields (is_proxmox_guest/proxmox_guest_type) are left untouched by 1.2; 1.3 fills them via the additionalFacts() extension point.
