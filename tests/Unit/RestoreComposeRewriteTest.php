<?php

use App\Services\Restore\RestoreComposeRewriter;

it('rewrites bind-mount source equal to known host_path', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n    environment:\n      FOO: bar\n    ports:\n      - '80:80'\n    networks:\n      - webnet\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app:/var/www');
    expect($out)->toContain('FOO: bar');
    expect($out)->toContain("'80:80'");
    expect($out)->toContain('webnet');
});

it('leaves named volumes untouched', function (): void {
    $yaml = "services:\n  web:\n    volumes:\n      - dbdata:/var/lib/mysql\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('dbdata:/var/lib/mysql');
    expect($out)->not->toContain('/restore/target');
});

it('handles long syntax bind mounts', function (): void {
    $yaml = "services:\n  web:\n    volumes:\n      - type: bind\n        source: /data/app\n        target: /var/www\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app');
});
