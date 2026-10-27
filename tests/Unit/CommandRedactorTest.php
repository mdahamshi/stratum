<?php

use App\Support\CommandRedactor;
use App\Support\ShellQuote;

/**
 * Unit tests for the redaction seam's masking rules (ADR 0001 decision 4).
 *
 * The load-bearing property is: every `-e` VALUE goes, the KEY stays, and the
 * rest of the command is byte-for-byte intact. A redaction pass that quietly
 * eats the whole command would pass a naive "no secret in output" assertion
 * while destroying the debugging signal the message exists to carry.
 */
it('masks every -e assignment — including RESTIC_REPOSITORY — and keeps the keys visible', function (): void {
    $command = 'docker run -d --name stratum-restic-1-2'
        ." -e RESTIC_REPOSITORY='s3:bucket/path'"
        ." -e RESTIC_PASSWORD='hunter2'"
        ." -e AWS_ACCESS_KEY_ID='AKIA'"
        ." -e AWS_SECRET_ACCESS_KEY='shhh'"
        .' restic/restic backup --json /srv/data';

    $redacted = CommandRedactor::redact($command);

    expect($redacted)
        ->not->toContain('hunter2')
        ->not->toContain('shhh')
        ->not->toContain('AKIA')
        // RESTIC_REPOSITORY goes too: there is no allowlist (ADR 0001), and a
        // backend can carry a credential inside the repository URL itself.
        ->not->toContain('s3:bucket/path')
        ->toContain('-e RESTIC_REPOSITORY=***')
        ->toContain('-e RESTIC_PASSWORD=***')
        ->toContain('-e AWS_ACCESS_KEY_ID=***')
        ->toContain('-e AWS_SECRET_ACCESS_KEY=***')
        ->toStartWith('docker run -d --name stratum-restic-1-2')
        ->toEndWith('restic/restic backup --json /srv/data');
});

it('masks a quoted value containing spaces — a naive token split would leak the tail', function (): void {
    $redacted = CommandRedactor::redact("docker run -d -e PGPASSWORD='correct horse battery' postgres:16 pg_dump");

    expect($redacted)
        ->not->toContain('correct horse battery')
        ->not->toContain('horse')
        ->toContain('-e PGPASSWORD=***')
        ->toEndWith('postgres:16 pg_dump');
});

it("masks a value containing a single quote escaped the shell's way", function (): void {
    $quoted = "'".str_replace("'", "'\\''", "pa'ss")."'";

    $redacted = CommandRedactor::redact("docker run -d -e MYSQL_PWD={$quoted} mysql:8.0 mysqldump");

    expect($redacted)
        ->not->toContain('pa')
        ->not->toContain('ss')
        ->toContain('-e MYSQL_PWD=***');
});

it('masks a double-quoted value', function (): void {
    $redacted = CommandRedactor::redact('docker run -d -e RESTIC_PASSWORD="a b\"c" restic/restic backup');

    expect($redacted)
        ->not->toContain('a b')
        ->toContain('-e RESTIC_PASSWORD=***');
});

it('masks an unquoted value', function (): void {
    expect(CommandRedactor::redact('restic -r s3:bucket --password s3cret forget --prune'))
        ->not->toContain('s3cret')
        ->toContain('--password=***')
        ->toEndWith('forget --prune');
});

it('masks the = form of --password too', function (): void {
    expect(CommandRedactor::redact('restic --password=s3cret backup'))
        ->not->toContain('s3cret')
        ->toContain('--password=***');
});

it('masks a key it has never heard of — the allowlist-drift failure mode', function (): void {
    $redacted = CommandRedactor::redact('docker run -d -e SOME_FUTURE_BACKEND_TOKEN=leak restic/restic backup');

    expect($redacted)
        ->not->toContain('leak')
        ->toContain('-e SOME_FUTURE_BACKEND_TOKEN=***');
});

it('masks a bare -e KEY= with an empty value', function (): void {
    expect(CommandRedactor::redact('docker run -d -e RESTIC_PASSWORD= restic/restic cat config'))
        ->toContain('-e RESTIC_PASSWORD=***');
});

it('leaves a credential-free command byte-for-byte identical', function (): void {
    $command = 'docker inspect --format \'{{json .State}}\' stratum-restic-1-2';

    expect(CommandRedactor::redact($command))->toBe($command);
});

it('returns an empty or whitespace command unchanged', function (): void {
    expect(CommandRedactor::redact(''))->toBe('')
        ->and(CommandRedactor::redact("  \n"))->toBe("  \n");
});

it('tolerates the -e flag without whitespace before the key (no false negative on the key)', function (): void {
    $redacted = CommandRedactor::redact('docker run -eRESTIC_PASSWORD=nope restic/restic');

    // No space means it is not the documented `-e KEY=value` shape; leave it be
    // rather than guess, but make sure the pass does not mangle the rest.
    expect($redacted)->toBe('docker run -eRESTIC_PASSWORD=nope restic/restic');
});

describe('Bare shell credential assignments (MYSQL_PWD, PGPASSWORD, etc.)', function (): void {
    it('masks MYSQL_PWD with single-quoted value', function (): void {
        $redacted = CommandRedactor::redact("sh -c 'MYSQL_PWD='\''secret'\'' mysql -u root'");

        expect($redacted)
            ->not->toContain('secret')
            ->toContain('MYSQL_PWD=***');
    });

    it('masks MYSQL_PWD with unquoted value', function (): void {
        $redacted = CommandRedactor::redact('MYSQL_PWD=secret mysql -u root');

        expect($redacted)
            ->not->toContain('secret')
            ->toContain('MYSQL_PWD=***');
    });

    it('masks PGPASSWORD with double-quoted value', function (): void {
        $redacted = CommandRedactor::redact('PGPASSWORD="secret" pg_dump');

        expect($redacted)
            ->not->toContain('secret')
            ->toContain('PGPASSWORD=***');
    });

    it('masks MYSQL_ROOT_PASSWORD with single-quoted value', function (): void {
        $redacted = CommandRedactor::redact("MYSQL_ROOT_PASSWORD='rootsecret' mysqldump");

        expect($redacted)
            ->not->toContain('rootsecret')
            ->toContain('MYSQL_ROOT_PASSWORD=***');
    });

    it('masks POSTGRES_PASSWORD with unquoted value', function (): void {
        $redacted = CommandRedactor::redact('POSTGRES_PASSWORD=pgsecret psql');

        expect($redacted)
            ->not->toContain('pgsecret')
            ->toContain('POSTGRES_PASSWORD=***');
    });

    it('masks bare credential inside sh -c command with escaped single quotes', function (): void {
        // Simulate the exact pattern DatabaseImporter produces: ShellQuote::quote wraps in single quotes
        // and escapes embedded single quotes as '\''
        $password = "pa'ss";
        $quotedPassword = ShellQuote::quote($password); // 'pa'\''ss'
        $inner = "MYSQL_PWD={$quotedPassword} mysql -u root";
        $cmd = 'sh -c '.ShellQuote::quote($inner);

        $redacted = CommandRedactor::redact($cmd);

        expect($redacted)
            ->not->toContain("pa'ss")
            ->not->toContain('pa')
            ->not->toContain('ss')
            ->toContain('MYSQL_PWD=***');
    });

    it('does not mask ordinary KEY=value assignments', function (): void {
        $redacted = CommandRedactor::redact("FOO=bar baz=qux sh -c 'MYSQL_PWD=secret mysql'");

        expect($redacted)
            ->toContain('FOO=bar')
            ->toContain('baz=qux')
            ->toContain('MYSQL_PWD=***');
    });

    it('keeps existing -e and --password redaction working', function (): void {
        $redacted = CommandRedactor::redact("docker run -e MYSQL_PWD='secret' --password=hidden restic backup");

        expect($redacted)
            ->not->toContain('secret')
            ->not->toContain('hidden')
            ->toContain('-e MYSQL_PWD=***')
            ->toContain('--password=***');
    });
});
