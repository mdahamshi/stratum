<?php

use App\Services\ConnectionProbe\DiskLayoutParser;

$lsblkRaw = <<<'JSON'
{
   "blockdevices": [
      {"name":"sda","maj:min":"8:0","rm":false,"size":"512.1G","ro":false,"type":"disk","mountpoints":[]},
      {"name":"sda1","maj:min":"8:1","rm":false,"size":"512G","ro":false,"type":"part","mountpoints":["/"]},
      {"name":"sda2","maj:min":"8:2","rm":false,"size":"12.1G","ro":false,"type":"part","mountpoints":["[SWAP]"]}
   ]
}
JSON;

$findmntRaw = <<<'JSON'
{
   "filesystems": [
      {"target":"/","source":"/dev/sda1","fstype":"ext4","options":"rw,relatime","children":[
         {"target":"/var/lib/docker","source":"/dev/sda1","fstype":"ext4","options":"rw,relatime"}
      ]}
   ]
}
JSON;

$dfRaw = <<<'TXT'
Filesystem      Size  Used Avail Use% Mounted on
/dev/sda1       488G  120G  348G  26% /
tmpfs           3.9G     0  3.9G   0% /dev/shm
TXT;

it('combines lsblk, findmnt and df into a structured disk_layout', function () use ($lsblkRaw, $findmntRaw, $dfRaw): void {
    $layout = DiskLayoutParser::parse($lsblkRaw, $findmntRaw, $dfRaw);

    expect($layout)->toBe(
        [
            'lsblk' => [
                ['name' => 'sda', 'maj:min' => '8:0', 'rm' => false, 'size' => '512.1G', 'ro' => false, 'type' => 'disk', 'mountpoints' => []],
                ['name' => 'sda1', 'maj:min' => '8:1', 'rm' => false, 'size' => '512G', 'ro' => false, 'type' => 'part', 'mountpoints' => ['/']],
                ['name' => 'sda2', 'maj:min' => '8:2', 'rm' => false, 'size' => '12.1G', 'ro' => false, 'type' => 'part', 'mountpoints' => ['[SWAP]']],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'options' => 'rw,relatime'],
                ]],
            ],
            'df' => [
                ['filesystem' => '/dev/sda1', 'size' => '488G', 'used' => '120G', 'avail' => '348G', 'use_percent' => '26%', 'mounted_on' => '/'],
                ['filesystem' => 'tmpfs', 'size' => '3.9G', 'used' => '0', 'avail' => '3.9G', 'use_percent' => '0%', 'mounted_on' => '/dev/shm'],
            ],
        ]
    );
});

it('preserves mount points that contain spaces', function (): void {
    $df = <<<'TXT'
Filesystem      Size  Used Avail Use% Mounted on
/dev/sda1       488G  120G  348G  26% /run/media/my disk
TXT;

    $layout = DiskLayoutParser::parse('', '', $df);

    expect($layout['df'][0]['mounted_on'])->toBe('/run/media/my disk');
});

it('returns empty arrays when the JSON block sources are missing or invalid', function (): void {
    $layout = DiskLayoutParser::parse('not json', '', '');

    expect($layout['lsblk'])->toBe([])
        ->and($layout['findmnt'])->toBe([])
        ->and($layout['df'])->toBe([]);
});

it('ignores the df header line and blank lines', function (): void {
    $df = "Filesystem      Size  Used Avail Use% Mounted on\n\n/dev/sda1       488G  120G  348G  26% /\n";

    $layout = DiskLayoutParser::parse('', '', $df);

    expect($layout['df'])->toHaveCount(1)
        ->and($layout['df'][0]['filesystem'])->toBe('/dev/sda1');
});
