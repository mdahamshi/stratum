<?php

namespace App\Services\ConnectionProbe;

/**
 * Parses `docker version --format '{{json .}}'` output into the daemon version.
 *
 * The JSON holds a Client and a Server block; the version that matters for the
 * host is the daemon's Server.Version. Older/edge shapes expose a top-level
 * Version instead, so we fall back to that. Returns null when the output isn't
 * parseable (e.g. Docker isn't installed and the command errored out).
 */
class DockerVersionParser
{
    public static function parse(string $raw): ?string
    {
        $data = json_decode(trim($raw), true);

        if (! is_array($data)) {
            return null;
        }

        if (isset($data['Server']['Version']) && is_string($data['Server']['Version'])) {
            return $data['Server']['Version'];
        }

        if (isset($data['Version']) && is_string($data['Version'])) {
            return $data['Version'];
        }

        return null;
    }
}
