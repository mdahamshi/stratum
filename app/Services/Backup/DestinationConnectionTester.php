<?php

namespace App\Services\Backup;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\HostKeyMismatchException;
use App\Exceptions\TimeoutException;
use App\Models\BackupDestination;
use App\Models\Server;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pre-backup probe: does a restic repository already exist at this destination?
 *
 * Runs one `restic cat config` in a throwaway container on the target host and
 * reports a three-way answer, mirroring HostConnectionTester's shape: a result
 * value object instead of a thrown exception, so a form can render "already
 * there" / "new destination" / "could not check (reason)" as three distinct
 * messages instead of re-translating exception types.
 *
 * The probe is read-only and ephemeral. It never initialises a repository —
 * that stays ResticWrapper::initIfNeeded()'s job at backup time (D3) — and it
 * persists nothing: the destination is transient, there is no row, no job and
 * no queue entry. All host interaction goes through ServerExecutor.
 */
class DestinationConnectionTester
{
    /**
     * A single fast restic call, but a cold S3/B2 handshake plus image pull can
     * outrun the executor's 30s default window, so the probe gets its own.
     */
    private const PROBE_TIMEOUT_SECONDS = 60;

    /**
     * Cleanup is best-effort, so it must never be the slow thing.
     *
     * On the one path that matters — the executor's window tripping — the
     * session has already been dropped, so this reconnects from scratch. Left
     * on the 30s default it would block a pre-backup form for half a minute to
     * remove a container that `--rm` has usually already reaped.
     */
    private const CLEANUP_TIMEOUT_SECONDS = 10;

    /**
     * restic's fatal for "there is no config file at that repository" — the
     * UNINITIALIZED signature.
     *
     * Matched on the message, never on the exit code: restic exits non-zero for
     * a wrong passphrase, an inaccessible bucket and an uninitialised
     * repository alike, and only the last one means "new destination".
     */
    private const CONFIG_NOT_FOUND_SIGNATURE = 'unable to open config file';

    /**
     * The backend's own "there is nothing here" wording, which is what turns
     * the config-not-found fatal into "brand-new destination".
     *
     * An ALLOWLIST, deliberately, and not the blocklist of error indicators it
     * replaced. A blocklist can only recognise the failures someone already
     * thought of, so the first backend error nobody listed — a TLS failure, a
     * bucket that does not exist, a region mismatch — would read as a clean
     * new repository, and a scheduled backup would then `restic init` against a
     * destination it cannot write to. An unrecognised payload therefore fails
     * closed: FAILED, carrying the stderr tail that names the real reason.
     *
     * The cost is symmetric and lands on the safe side: a backend that phrases
     * its not-found differently than these arms reports FAILED for a genuinely
     * new destination, which the user sees as "could not check (reason)" rather
     * than as a silent misfire.
     *
     * @var list<string>
     */
    private const CLEAN_NOT_FOUND_REASONS = [
        'the specified key does not exist', // S3-compatible: minio-go's NoSuchKey text
        'nosuchkey',                        // the same, in error-code form
        'no such file or directory',        // a repository directory on a filesystem
        'not_found',                        // B2's file-not-present error code
    ];

    public function __construct(
        protected ServerExecutor $executor,
        protected ResticRepository $resticRepository,
    ) {}

    /**
     * Probe a destination for an existing restic repository.
     *
     * Returns rather than throws, so a caller can render "already there" /
     * "new destination" / "could not check (reason)" as three distinct answers.
     * An unreachable host, an unknown driver or a restic failure all come back
     * as a FAILED result carrying the reason. The only throw that can still
     * escape is one raised by disconnect() in the finally — the SSH teardown
     * it delegates to does not throw today, but this method does not promise
     * that.
     */
    public function test(Server $server, BackupDestination $destination): DestinationCheckResult
    {
        $container = 'stratum-restic-probe-'.uniqid();

        try {
            return $this->probe($server, $destination, $container);
        } finally {
            $this->discardProbeContainer($server, $container);
            $this->executor->disconnect($server);
        }
    }

    /**
     * Build and run the probe; the caller owns cleanup.
     *
     * The two failure domains are caught apart on purpose:
     *
     * - `ResticRepository::build()` is a pure value builder. Its failures name
     *   the destination (an unknown driver, an unsupported backend) and can
     *   never carry command material, so its message is forwarded as-is.
     * - Every `ServerExecutor` failure is replaced with a message of our own.
     *   SshConnection embeds the command it was running in its timeout /
     *   closed / unavailable messages (SshConnection.php:163-176), and this
     *   command carries the destination's passphrase and cloud secret in its
     *   `-e` arguments — a message destined for a form. Forwarding it would
     *   hand those credentials to whoever reads the screen, a session
     *   transcript, or an issue-report paste. SshConnection is a shared seam
     *   whose message shape deserves its own change; the sanitisation lives
     *   here, at the boundary that decides what a FAILED result may say.
     */
    private function probe(Server $server, BackupDestination $destination, string $container): DestinationCheckResult
    {
        try {
            $repository = $this->resticRepository->build($destination);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return DestinationCheckResult::failed($e->getMessage());
        }

        try {
            $probe = $this->executor->execute(
                $server,
                $this->probeCommand($container, $repository['env']),
                self::PROBE_TIMEOUT_SECONDS,
            );
        } catch (TimeoutException) {
            return DestinationCheckResult::failed(
                __('Checking the backup destination timed out after :seconds seconds. The host may be slow, unreachable, or the repository backend may be down.', [
                    'seconds' => self::PROBE_TIMEOUT_SECONDS,
                ])
            );
        } catch (ConnectionException) {
            return DestinationCheckResult::failed(
                __('Could not reach the host to check the backup destination. Check the hostname and SSH port.')
            );
        } catch (AuthenticationException) {
            return DestinationCheckResult::failed(
                __('SSH authentication failed while checking the backup destination. Check the SSH user and private key.')
            );
        } catch (HostKeyMismatchException) {
            return DestinationCheckResult::failed(
                __('The host key has changed since the last connection, so the backup destination was not checked. This may indicate a MITM attack or a legitimate server reinstall.')
            );
        } catch (Throwable) {
            return DestinationCheckResult::failed(
                __('Could not check the backup destination.')
            );
        }

        return $this->interpret($probe, $repository['repository']);
    }

    /**
     * Map the probe's exit code + stderr onto the three-way result.
     */
    private function interpret(CommandResult $probe, string $repository): DestinationCheckResult
    {
        if ($probe->successful()) {
            return DestinationCheckResult::initialized();
        }

        if ($this->reportsNoRepository($probe->stderr, $repository)) {
            return DestinationCheckResult::uninitialized();
        }

        $reason = ResticJsonParser::tailErrorOutput(trim($probe->stderr)) ?: trim($probe->stdout);

        return DestinationCheckResult::failed($reason);
    }

    /**
     * Does this stderr mean "there is no repository here yet" — and nothing else?
     *
     * The config-not-found signature is necessary but not sufficient: restic
     * reports a rejected S3 key, a refused passphrase and an unresolvable
     * endpoint through the very same "unable to open config file" message,
     * because the config file is exactly what it could not obtain. So the
     * signature has to be paired with a positive signal — see
     * CLEAN_NOT_FOUND_REASONS for why that pairing is an allowlist — and
     * anything unrecognised falls through to the caller's FAILED arm, which
     * surfaces the stderr tail and so names the real reason.
     */
    private function reportsNoRepository(string $stderr, string $repository): bool
    {
        if (stripos($stderr, self::CONFIG_NOT_FOUND_SIGNATURE) === false) {
            return false;
        }

        $reason = $this->withoutRepositoryLocation($stderr, $repository);

        foreach (self::CLEAN_NOT_FOUND_REASONS as $signature) {
            if (stripos($reason, $signature) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip the repository location restic names in the fatal before matching.
     *
     * restic prints the location it was asked about ahead of the backend's
     * reason:
     *
     *     Fatal: unable to open config file: s3:acct/bucket/hosts/web/config: The specified key does not exist.
     *
     * That location is the user's own naming — bucket, path, endpoint — and a
     * destination called "…/forbidden-logs" is a brand-new destination that
     * happens to carry an auth error's vocabulary. Matching over the whole
     * stderr reads it as a rejected key and demotes it to FAILED, so the
     * location is removed on both of the forms it can arrive in:
     *
     * 1. the URL we handed restic, wherever else it may be repeated in the
     *    message (a nested backend error names it again);
     * 2. the location token itself, which covers restic printing a normalised
     *    URL — `s3:https://acct/bucket` for the `s3:acct/bucket` we passed —
     *    that step 1 cannot match.
     *
     * Only the first location after the signature is dropped, and only when it
     * is a whitespace-free token followed by `:` — a restic fatal with no
     * location at all ("…: no such file or directory") is left untouched.
     */
    private function withoutRepositoryLocation(string $stderr, string $repository): string
    {
        $withoutUrl = str_ireplace($repository, '', $stderr);

        $withoutLocation = preg_replace(
            '/('.preg_quote(self::CONFIG_NOT_FOUND_SIGNATURE, '/').':)\s*\S+:\s*/i',
            '$1 ',
            $withoutUrl,
            1,
        );

        return $withoutLocation ?? $withoutUrl;
    }

    /**
     * Build the throwaway `restic cat config` container invocation.
     *
     * --rm so a normal exit leaves nothing behind, plus the explicit
     * `docker rm -f` in the finally for the case where the executor's window
     * trips mid-run and the container outlives its client.
     *
     * @param  array<string, string>  $env  Environment variables from ResticRepository
     */
    private function probeCommand(string $container, array $env): string
    {
        $image = Config::get('backup.restic_image', 'restic/restic:latest');

        $envString = implode(' ', array_map(
            fn (string $key, string $value): string => "-e {$key}=".self::shellQuote($value),
            array_keys($env),
            array_values($env),
        ));

        return "docker run --rm --name {$container} {$envString} {$image} cat config";
    }

    /**
     * Best-effort removal of the probe container, on every path.
     *
     * Issued unconditionally: a host we never reached has nothing to reclaim and
     * the call simply fails, but a trip of the executor's window can leave the
     * container outliving its client. A cleanup failure must never mask the
     * probe's own result, so every throwable here is swallowed.
     *
     * Runs BEFORE disconnect() — the cleanup still needs the session.
     */
    private function discardProbeContainer(Server $server, string $container): void
    {
        try {
            $this->executor->execute(
                $server,
                "docker rm -f {$container} 2>/dev/null || true",
                self::CLEANUP_TIMEOUT_SECONDS,
            );
        } catch (Throwable) {
            // Best effort only — see above.
        }
    }

    /**
     * Single-quote a value for embedding in a remote shell command.
     */
    private static function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
