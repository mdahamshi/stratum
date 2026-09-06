<?php

use App\Services\SshKeyGenerator;
use phpseclib4\Crypt\PublicKeyLoader;

it('generates a valid Ed25519 OpenSSH keypair', function (): void {
    $generator = new SshKeyGenerator;

    $pair = $generator->generate();

    expect($pair['private_key'])->toContain('-----BEGIN OPENSSH PRIVATE KEY-----')
        ->and($pair['public_key'])->toStartWith('ssh-ed25519 ')
        ->and($pair['key_fingerprint'])->toStartWith('SHA256:');
});

it('uses a new random keypair on each generation', function (): void {
    $generator = new SshKeyGenerator;

    $first = $generator->generate();
    $second = $generator->generate();

    expect($first['public_key'])->not->toBe($second['public_key'])
        ->and($first['private_key'])->not->toBe($second['private_key'])
        ->and($first['key_fingerprint'])->not->toBe($second['key_fingerprint']);
});

it('computes the fingerprint as the base64-encoded SHA256 of the raw public key blob', function (): void {
    $generator = new SshKeyGenerator;

    $public = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIB9Rk7Zq9GqZvUvTmJkdfQkX/9hS5LkcA3tWjQ8yB/gZ generator-test';

    $blob = base64_decode(explode(' ', $public)[1], true);
    $expected = 'SHA256:'.base64_encode(hash('sha256', $blob, true));

    expect($generator->fingerprint($public))->toBe($expected);
});

it('produces a private key phpseclib can reload and whose public key matches', function (): void {
    $generator = new SshKeyGenerator;

    $pair = $generator->generate();

    $private = PublicKeyLoader::loadPrivateKey($pair['private_key']);
    $derivedPublic = $private->getPublicKey()->toString('OpenSSH');

    expect($derivedPublic)->toBe($pair['public_key'])
        ->and($generator->fingerprint($derivedPublic))->toBe($pair['key_fingerprint']);
});

it('treats commented public keys the same as bare keys for fingerprinting', function (): void {
    $generator = new SshKeyGenerator;

    $pair = $generator->generate();

    $withComment = $pair['public_key'].' my-labelled-key';

    expect($generator->fingerprint($withComment))->toBe($pair['key_fingerprint']);
});
