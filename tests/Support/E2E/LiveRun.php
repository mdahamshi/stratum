<?php

namespace Tests\Support\E2E;

use Symfony\Component\Process\Process;

/**
 * Process-wide state for the `e2e-live` group.
 *
 * WHY THIS EXISTS: Pest's `beforeAll`/`afterAll` closures run outside a test
 * case, so `$this` is not bound to anything inside them — the str-179 version of
 * the live test assigned `$this->stack` there and died with "Using $this when
 * not in object context" before a single assertion ran. Cross-test state in a
 * Pest file therefore has to live somewhere static; this is that somewhere, and
 * it also owns the teardown that the group previously had no answer for.
 *
 * The lifecycle is deliberately asymmetric:
 *
 * - `boot()` brings the throwaway containers up once per process and registers a
 *   shutdown backstop, because `afterAll` does not run when the suite dies of a
 *   fatal error and a shared daemon must not accumulate `stratum-e2e-*` debris.
 * - `shutdown()` is idempotent and removes both the containers and the scratch
 *   tree, so the happy path, a failing assertion and a fatal error all converge
 *   on the same empty daemon.
 */
final class LiveRun
{
    public static ?LiveStack $stack = null;

    /** Host directory holding both the payload that gets backed up and the staging dir. */
    public static string $scratch = '';

    /** @var list<string> the labels seeded into the live database, in id order */
    public static array $seededLabels = [];

    /** Set by T-B1: the COMPLETED backup row the later tests read. */
    public static ?int $backupId = null;

    /** Set by T-B1: the real restic snapshot id. */
    public static ?string $snapshotId = null;

    /** Set by T-B2: the fresh tree the restore landed in (architecture rule 9). */
    public static ?string $restoredRoot = null;

    /** Set by T-B2: the dump file inside the RESTORED tree, on this host. */
    public static ?string $restoredDumpPath = null;

    private static bool $booted = false;

    private static bool $torndown = false;

    /** Why `boot()` failed, when it did. Null after a successful bring-up. */
    public static ?string $failure = null;

    /**
     * Bring the throwaway stack up once per process.
     *
     * A failure here is RECORDED, not thrown: the group is excluded from the
     * default suite precisely so that a host without a usable docker daemon can
     * skip it and say why, rather than turning an environmental gap into a red
     * suite. `LiveRun::$stack === null` is the signal every test skips on.
     */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        // Registered BEFORE anything is created, so even a failure inside the
        // stack bring-up has a teardown.
        register_shutdown_function(self::class.'::shutdown');

        try {
            self::$stack = LiveStack::up();
            self::$seededLabels = self::$stack->seedRows();
        } catch (\Throwable $e) {
            // Recorded, not thrown: see the docblock. The skip reason each test
            // reports is exactly this string, so it names the real blocker.
            self::$failure = $e->getMessage();

            return;
        }

        self::$scratch = self::scratchDir('payload');

        file_put_contents(self::$scratch.'/notes.txt', 'persistent-layer-'.bin2hex(random_bytes(6))."\n");
        mkdir(self::$scratch.'/nested/deeper', recursive: true);
        file_put_contents(self::$scratch.'/nested/deeper/blob.bin', random_bytes(4096));
    }

    /** Idempotent teardown: containers and scratch tree, in that order. */
    public static function shutdown(): void
    {
        if (self::$torndown) {
            return;
        }

        self::$torndown = true;

        self::$stack?->down();
        LiveStack::removeCreated();

        if (self::$scratch !== '') {
            (new Process(['rm', '-rf', dirname(self::$scratch)]))->setTimeout(120)->run();
        }
    }

    /**
     * A scratch directory on the local host, created empty.
     *
     * Used both for the payload Stratum backs up and (via its sibling) for the
     * staging directory dumps land in — so a dump file really is on the same
     * filesystem restic mounts, and the restore really can read it back.
     */
    public static function scratchDir(string $name): string
    {
        $path = sys_get_temp_dir()."/stratum-e2e/{$name}";

        (new Process(['rm', '-rf', $path]))->run();
        (new Process(['mkdir', '-p', $path]))->run();

        return $path;
    }

    /**
     * Walk a restored tree and return every file's path, keyed by its path
     * relative to the restore root.
     *
     * @return array<string, string> relative path => absolute path
     */
    public static function restoredFiles(string $root): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen(rtrim($root, '/')) + 1);
            $files[$relative] = $file->getPathname();
        }

        ksort($files);

        return $files;
    }
}
