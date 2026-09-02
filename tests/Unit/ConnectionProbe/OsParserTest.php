<?php

use App\Services\ConnectionProbe\OsParser;

it('parses os and kernel from a real uname -a line', function (): void {
    $raw = "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n";

    expect(OsParser::parse($raw))->toBe([
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
    ]);
});

it('parses os and kernel from a Proxmox kernel line', function (): void {
    $raw = "Linux pve 6.8.12-4-pve #1 SMP PREEMPT_DYNAMIC PMX 6.8.12-4 (Wed, 11 Sep 2024 13:22:32 +0200) x86_64 GNU/Linux\n";

    expect(OsParser::parse($raw))->toBe([
        'os' => 'Linux',
        'kernel' => '6.8.12-4-pve',
    ]);
});

it('returns nulls for empty output', function (): void {
    expect(OsParser::parse(''))->toBe([
        'os' => null,
        'kernel' => null,
    ]);
});
