<?php

use App\Services\StorageDiscovery\DockerVolumeSizeParser;

it('maps only the Local Volumes rows of a full docker system df -v document', function (): void {
    $raw = <<<'TXT'
Images space usage:

REPOSITORY          TAG                 IMAGE ID            CREATED             SIZE                SHARED SIZE         UNIQUE SIZE         CONTAINERS
my-curl             latest              b2789dd875bf        6 minutes ago       11 MB               11 MB               5 B                 0
postgres            16-alpine           a1b2c3d4e5f6        2 hours ago         11 MB               11 MB               5 B                 0

Containers space usage:

CONTAINER ID        IMAGE               COMMAND             LOCAL VOLUMES       SIZE                CREATED             STATUS              NAMES
f6c1d2e3f4a5        my-curl:latest      "curl -sL ..."      2                   11 MB               6 minutes ago       Up 6 minutes        my-curl

Local Volumes space usage:

VOLUME NAME                                                            LINKS               SIZE
07c7bdf3e34ab76d921894c2b834f073721fccfbbcba792aa7648e3a7a664c2e   2                   36 B
my-named-vol                                                       0                   0 B
jellyfin-config                                                    2                   11 MB
immich-library                                                     1                   632.1 kB
pgdata                                                             1                   77.68MB
backup-store                                                       0                   200MB

Build Cache usage:

CACHE ID              CACHE TYPE          SIZE                CREATED             LAST USED           USAGE               SHARED
q9h6f4k2m3j7                                             Source              11 MB               11 MB               5 B                 0
TXT;

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe([
        '07c7bdf3e34ab76d921894c2b834f073721fccfbbcba792aa7648e3a7a664c2e' => 36,
        'my-named-vol' => 0,
        'jellyfin-config' => 11534336,
        'immich-library' => 647270,
        'pgdata' => 81453384,
        'backup-store' => 209715200,
    ]);
});

it('converts each human SIZE to base-1024 bytes', function (string $size, int $bytes): void {
    $raw = "Local Volumes space usage:\n\nVOLUME NAME    LINKS    SIZE\nv   1   {$size}\n";

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe(['v' => $bytes]);
})->with([
    ['36 B', 36],
    ['0 B', 0],
    ['11 MB', 11534336],
    ['632.1 kB', 647270],
    ['77.68MB', 81453384],
    ['200MB', 209715200],
    ['1.5 GB', 1610612736],
]);

it('does not read the Images or Containers tables even when names collide with a volume', function (): void {
    $raw = <<<'TXT'
Images space usage:

REPOSITORY          TAG                 IMAGE ID            CREATED             SIZE                SHARED SIZE         UNIQUE SIZE         CONTAINERS
jellyfin-config     latest              b2789dd875bf        6 minutes ago       11 MB               11 MB               5 B                 0

Containers space usage:

CONTAINER ID        IMAGE               COMMAND             LOCAL VOLUMES       SIZE                CREATED             STATUS              NAMES
f6c1d2e3f4a5        jellyfin-config     "..."               3                   11 MB               6 minutes ago       Up 6 minutes        jellyfin

Local Volumes space usage:

VOLUME NAME                                                            LINKS               SIZE
jellyfin-config                                                    2                   36 B

Build Cache usage:

CACHE ID              CACHE TYPE          SIZE                CREATED             LAST USED           USAGE               SHARED
q9h6f4k2m3j7                                             Source              11 MB               11 MB               5 B                 0
TXT;

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe(['jellyfin-config' => 36]);
});

it('returns an empty map when there is no Local Volumes section or no data rows', function (): void {
    $imagesOnly = <<<'TXT'
Images space usage:

REPOSITORY          TAG                 IMAGE ID            CREATED             SIZE                SHARED SIZE         UNIQUE SIZE         CONTAINERS
my-curl             latest              b2789dd875bf        6 minutes ago       11 MB               11 MB               5 B                 0
TXT;

    expect(DockerVolumeSizeParser::parseAll($imagesOnly))->toBe([])
        ->and(DockerVolumeSizeParser::parseAll("Local Volumes space usage:\n\nVOLUME NAME    LINKS    SIZE\n"))->toBe([])
        ->and(DockerVolumeSizeParser::parseAll("Local Volumes space usage:\n"))->toBe([])
        ->and(DockerVolumeSizeParser::parseAll(''))->toBe([])
        ->and(DockerVolumeSizeParser::parseAll("   \n\n \t "))->toBe([]);
});

it('skips a row with an unparseable SIZE but keeps well-formed siblings', function (): void {
    $raw = <<<'TXT'
Local Volumes space usage:

VOLUME NAME                                                            LINKS               SIZE
first                                                               1                   36 B
broken                                                              2                   ???
last                                                                1                   11 MB
TXT;

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe([
        'first' => 36,
        'last' => 11534336,
    ]);
});

it('tolerates CRLF line endings and mixed whitespace padding', function (): void {
    $raw = "Images space usage:\n\nREPOSITORY TAG IMAGE ID CREATED SIZE\nimg latest abc 6m 11 MB\n\r\nLocal Volumes space usage:\n\r\nVOLUME NAME LINKS SIZE\r\nvol1\t1\t36 B\r\nvol2\t0\t0 B\r\n";

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe([
        'vol1' => 36,
        'vol2' => 0,
    ]);
});

it('maps anonymous hex-id NAMEs like any other volume', function (): void {
    $raw = <<<'TXT'
Local Volumes space usage:

VOLUME NAME                                                            LINKS               SIZE
07c7bdf3e34ab76d921894c2b834f073721fccfbbcba792aa7648e3a7a664c2e   2                   36 B
a1b2c3d4e5f6                                                        0                   0 B
TXT;

    expect(DockerVolumeSizeParser::parseAll($raw))->toBe([
        '07c7bdf3e34ab76d921894c2b834f073721fccfbbcba792aa7648e3a7a664c2e' => 36,
        'a1b2c3d4e5f6' => 0,
    ]);
});

it('looks up a single volume by name and returns null when absent', function (): void {
    $raw = "Local Volumes space usage:\n\nVOLUME NAME    LINKS    SIZE\none   1   36 B\ntwo   0   0 B\n";

    expect(DockerVolumeSizeParser::parse($raw, 'one'))->toBe(36)
        ->and(DockerVolumeSizeParser::parse($raw, 'two'))->toBe(0)
        ->and(DockerVolumeSizeParser::parse($raw, 'three'))->toBeNull()
        ->and(DockerVolumeSizeParser::parse('no section at all', 'one'))->toBeNull();
});
