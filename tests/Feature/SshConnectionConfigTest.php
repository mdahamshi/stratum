<?php

use App\Services\SshConnection;
use Illuminate\Support\Facades\Config;

test('the SshConnection resolved from the container uses the configured SSH timeout', function (): void {
    $connection = app(SshConnection::class);

    expect($connection->getTimeout())->toBe((int) config('ssh.timeout'));
});

test('the SshConnection binding picks up a live config override at resolution time', function (): void {
    Config::set('ssh.timeout', 45);

    $connection = app(SshConnection::class);

    expect($connection->getTimeout())->toBe(45);
});
