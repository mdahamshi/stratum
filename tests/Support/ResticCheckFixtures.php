<?php

namespace Tests\Support;

/**
 * Verbatim restic 0.19.1 `check --read-data` outputs.
 *
 * CLEAN and DAMAGED were captured from real `restic/restic:0.19.1` runs against
 * a throwaway local repository under the worktree. The exact docker commands
 * are recorded in .foreman-report.md; DO NOT hand-edit these two constants —
 * re-run those commands to regenerate.
 *
 * S3_INCIDENT reproduces the incident strings quoted in the task spec notes
 * (`Load(<data/...>) failed: Key not found` and `Fatal: There were 10 errors`).
 */
final class ResticCheckFixtures
{
    /**
     * Clean repository: `restic check --read-data` on a healthy repo.
     *
     * Capture (exit 0):
     *   docker run --rm -e RESTIC_PASSWORD=... -v <repo>:/repo \
     *     restic/restic:0.19.1 -r /repo check --read-data 2>&1
     */
    public const CLEAN = <<<'OUT'
using temporary cache in /tmp/restic-check-cache-2865241768
create exclusive lock for repository
load indexes
check all packs
check snapshots, trees and blobs
[0:00] 100.00%  1 / 1 snapshots
read all data
[0:00] 100.00%  2 / 2 packs
no errors were found

OUT;

    /**
     * Damaged repository: one pack file deleted, then `restic check --read-data`.
     *
     * Capture (exit 1):
     *   docker run --rm -v <repo>:/repo alpine sh -c \
     *     'rm -f /repo/data/1d/1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713'
     *   docker run --rm -e RESTIC_PASSWORD=... -v <repo>:/repo \
     *     restic/restic:0.19.1 -r /repo check --read-data 2>&1
     */
    public const DAMAGED = <<<'OUT'
using temporary cache in /tmp/restic-check-cache-514672572
create exclusive lock for repository
load indexes
check all packs
pack 1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713: does not exist
check snapshots, trees and blobs
[0:00] 100.00%  1 / 1 snapshots
read all data
Load(<data/1df04a127a>, 239, 0) failed: open /repo/data/1d/1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713: no such file or directory
Load(<data/1df04a127a>, 239, 0) failed: open /repo/data/1d/1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713: no such file or directory
download error: open /repo/data/1d/1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713: no such file or directory

The repository is damaged and must be repaired. Please follow the troubleshooting guide at https://restic.readthedocs.io/en/stable/077_troubleshooting.html .

[0:00] 100.00%  2 / 2 packs
Fatal: repository contains errors

OUT;

    /**
     * S3-incident shape: backend returns "Key not found" for pack/blob references.
     *
     * This shape occurs when the backend (S3, B2, etc.) loses objects but the
     * local index still references them. The error lines contain the same
     * `data/<hex>` token pattern that the parser extracts.
     *
     * Verbatim incident strings from the task spec notes:
     *   Load(<data/df905a51b5>, 291, 29558) failed: Key not found
     *   Fatal: There were 10 errors
     */
    public const S3_INCIDENT = <<<'OUT'
using temporary cache in /tmp/restic-check-cache-1600234421
create exclusive lock for repository
load indexes
check all packs
Load(<data/df905a51b5>, 291, 29558) failed: Key not found
Load(<data/aa11bb22cc>, 145, 8192) failed: Key not found
Load(<data/1234567890>, 12, 4096) failed: Key not found
Load(<data/df905a51b5>, 291, 29558) failed: Key not found
Load(<data/aa11bb22cc>, 145, 8192) failed: Key not found
Load(<data/1234567890>, 12, 4096) failed: Key not found
Load(<data/df905a51b5>, 291, 29558) failed: Key not found
Load(<data/aa11bb22cc>, 145, 8192) failed: Key not found
Load(<data/1234567890>, 12, 4096) failed: Key not found
Load(<data/df905a51b5>, 291, 29558) failed: Key not found
Fatal: There were 10 errors

OUT;
}
