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

it('rewrites custom-tagged compose document without throwing and re-emits the tag', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    ports: !reset []\n    volumes:\n      - /data/app:/var/www\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);

    $out = $rewriter->rewrite($yaml);

    expect($out)->not->toBe($yaml)
        ->and($out)->toContain('!reset')
        ->and($out)->toContain('/restore/target/data/app:/var/www');
});

it('returns invalid YAML unchanged without throwing', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n      bad:\n        :\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);

    $out = $rewriter->rewrite($yaml);

    expect($out)->toBe($yaml);
});

it('rewrites short-syntax source under a restored host path', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app/uploads:/app/uploads\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app/uploads:/app/uploads');
});

it('leaves sibling paths and relative short sources unchanged', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app2:/x\n      - ./data:/app/data\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/data/app2:/x');
    expect($out)->toContain('./data:/app/data');
    expect($out)->not->toContain('/restore/target');
});

it('rewrites long-syntax bind source under a restored host path', function (): void {
    $yaml = "services:\n  web:\n    volumes:\n      - type: bind\n        source: /data/app/uploads\n        target: /var/www\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app/uploads');
    expect($out)->toContain('target: /var/www');
});

it('prefixes an exact long-syntax source only once', function (): void {
    $yaml = "services:\n  web:\n    volumes:\n      - type: bind\n        source: /data/app\n        target: /var/www\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app');
    expect($out)->not->toContain('/restore/target/restore/target');
});
