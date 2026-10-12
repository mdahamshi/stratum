<?php

namespace App\Support;

/**
 * Shell quoting utilities for safely embedding values in remote shell commands.
 */
final class ShellQuote
{
    /**
     * Single-quote a string for safe embedding in a remote shell command.
     *
     * The result wraps the input in single quotes and escapes any embedded
     * single quotes using the standard POSIX pattern: ' -> '\''.
     *
     * @param  string  $value  The value to quote.
     * @return string The single-quoted, escaped value.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * Join an array of paths into a space-separated string of individually
     * single-quoted values, safe for inlining into a remote shell command.
     *
     * @param  list<string>  $paths  The paths to quote and join.
     * @return string Space-separated quoted paths.
     */
    public static function paths(array $paths): string
    {
        return implode(' ', array_map(self::quote(...), $paths));
    }
}
