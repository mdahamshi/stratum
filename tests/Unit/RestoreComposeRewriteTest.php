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

it('rewrites scalar env_file to ./.env when .env is staged', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app'], ['.env']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('./.env');
    expect($out)->not->toContain('/data/coolify/source/.env');
});

it('handles list-form env_file entries', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - ./.env.local\n      - /data/coolify/source/.env\n      - /data/coolify/source/unmatched.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app'], ['.env']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('./.env.local');
    expect($out)->toContain("      - ./.env\n");
    expect($out)->toContain('/data/coolify/source/unmatched.env');
});

it('keeps object-form env_file shape', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - path: /data/coolify/source/.env\n        required: true\n      - path: /data/coolify/source/unmatched.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app'], ['.env']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('path: ./.env');
    expect($out)->toContain('/data/coolify/source/unmatched.env');
    expect($out)->toContain('required: true');
});

it('behaves exactly as before without staged basenames', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    volumes:\n      - /data/app:/var/www\n    env_file: /data/coolify/source/.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app']);
    $out = $rewriter->rewrite($yaml);
    expect($out)->toContain('/restore/target/data/app:/var/www');
    expect($out)->toContain('/data/coolify/source/.env');
    expect($out)->not->toContain('./.env');
});

it('appends an unmatched-env warning to the warnings collector and nothing for relative or matched entries', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file:\n      - ./.env.local\n      - /data/coolify/source/.env\n      - /data/coolify/source/unmatched.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app'], ['.env']);

    $warnings = [];
    $out = $rewriter->rewrite($yaml, $warnings);

    expect($warnings)->toBe([
        'env_file /data/coolify/source/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file',
    ]);
    expect($out)->toContain('./.env.local');
    expect($out)->toContain("      - ./.env\n");
    expect($out)->toContain('/data/coolify/source/unmatched.env');
});

it('appends an unmatched-env warning for scalar and object forms', function (): void {
    $yaml = "services:\n  web:\n    image: nginx\n    env_file: /data/coolify/source/unmatched.env\n";
    $rewriter = new RestoreComposeRewriter('/restore/target', ['/data/app'], ['.env']);

    $warnings = [];
    $rewriter->rewrite($yaml, $warnings);
    expect($warnings)->toBe([
        'env_file /data/coolify/source/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file',
    ]);

    $yaml2 = "services:\n  web:\n    image: nginx\n    env_file:\n      - path: /data/coolify/source/unmatched.env\n        required: true\n";
    $warnings2 = [];
    $rewriter->rewrite($yaml2, $warnings2);
    expect($warnings2)->toBe([
        'env_file /data/coolify/source/unmatched.env was not staged into the bundle; the restored stack will not start until you provide it beside the compose file',
    ]);
});
