<?php

namespace App\Support;

/**
 * Strips credentials out of a remote command string before it is embedded in an
 * exception message, a log line, or a persisted error tail.
 *
 * ADR 0001 decision 4: redaction belongs at the SOURCE seam (the throw sites in
 * SshConnection::exec()), not in a scrubber at manifest-write time — a secondary
 * scrubber cannot know which messages embed secrets, so it only manufactures
 * false confidence. ResticJsonParser::tailErrorOutput() runs the same pass so a
 * tail that was already stored before this seam existed is safe on re-display.
 *
 * Every `-e KEY=value` assignment is masked. There is deliberately NO key
 * allowlist: in this codebase's command shapes (docker run for restic and for
 * the DB dump sidecars) every `-e` carries a credential, and an allowlist drifts
 * the moment a backend adds a key (B2, R2, the next object store) — and an
 * allowlist that falls behind fails silently, which is the one failure mode a
 * redaction pass may not have. The KEY stays visible: the key name is the
 * debugging signal, only the value is a secret.
 *
 * Additionally, bare shell assignments for known database credential environment
 * variables (MYSQL_PWD, PGPASSWORD, MYSQL_ROOT_PASSWORD, POSTGRES_PASSWORD) are
 * masked wherever they appear, including inside a `sh -c '...'` command. This
 * covers the deploy path where DatabaseImporter embeds the password directly in
 * the shell command rather than via docker `-e`.
 */
class CommandRedactor
{
    public const MASK = '***';

    /**
     * One shell word: single-quoted (honouring the `'\''` escape the command
     * builders emit), double-quoted (honouring backslash escapes), or an
     * unquoted run of non-whitespace — empty allowed, so a bare `-e FOO=` is
     * masked too. Quoting matters: stopping at the first space inside a quoted
     * value would leak the tail of a password.
     */
    private const VALUE = "(?:'(?:[^']|'\\\\'')*'|\"(?:[^\"\\\\]|\\\\.)*\"|[^\s]*)";

    /**
     * Value pattern for bare credential assignments.
     *
     * Extends VALUE to also handle the double-escaped form `'\''...'\''` that
     * appears when a shell-quoted value is embedded inside a `sh -c '...'`
     * command (the inner quotes are escaped as `'\''` for the outer shell).
     *
     * The double-escaped alternative MUST come first, because the standard
     * single-quoted alternative would match just the opening quote of the
     * `'\''` sequence and prevent the longer match.
     *
     * The double-escaped alternative uses a positive lookahead `(?=\s|$)` to
     * stop at the closing `'\''` that is followed by whitespace or end of string,
     * preventing it from matching across multiple credential assignments.
     */
    private const BARE_VALUE = "(?:'\\\\''(?:[^']|'\\\\'')*'\\\\''(?=\\s|$)|'(?:[^']|'\\\\'')*'|\"(?:[^\"\\\\]|\\\\.)*\"|[^\s]+)";

    /** `-e KEY=value` (also tolerates docker's `--env KEY=value`). */
    private const ENV_ASSIGNMENT = '/(?<![\w-])(-e|--env)\s+([A-Za-z_][A-Za-z0-9_]*)=('.self::VALUE.')/';

    /** `--password value` and `--password=value`. */
    private const PASSWORD_FLAG = '/(?<![\w-])--password(?:=|\s+)('.self::VALUE.')/';

    /**
     * Bare shell assignments for known database credential keys.
     *
     * Matches MYSQL_PWD=value, PGPASSWORD=value, MYSQL_ROOT_PASSWORD=value,
     * POSTGRES_PASSWORD=value where value follows BARE_VALUE quoting rules.
     * The key is kept visible, only the value is masked.
     */
    private const BARE_CREDENTIAL_ASSIGNMENT = '/(?<![\w-])(MYSQL_PWD|PGPASSWORD|MYSQL_ROOT_PASSWORD|POSTGRES_PASSWORD)=('.self::BARE_VALUE.')/';

    /**
     * Replace every credential assignment in `$command` with its key and the mask.
     *
     * The surrounding command is left byte-for-byte intact — it is the whole
     * debugging signal, and only the values are secrets.
     */
    public static function redact(string $command): string
    {
        if (trim($command) === '') {
            return $command;
        }

        $redacted = preg_replace(
            self::ENV_ASSIGNMENT,
            '$1 $2='.self::MASK,
            $command,
        );

        $redacted = preg_replace(
            self::PASSWORD_FLAG,
            '--password='.self::MASK,
            $redacted ?? $command,
        );

        $redacted = preg_replace(
            self::BARE_CREDENTIAL_ASSIGNMENT,
            '$1='.self::MASK,
            $redacted ?? $command,
        );

        return $redacted ?? $command;
    }
}
