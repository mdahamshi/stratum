<?php

namespace App\Services;

use phpseclib4\Crypt\EC;
use phpseclib4\Crypt\PublicKeyLoader;

/**
 * Generates per-user SSH keypairs (Ed25519) for the app.
 *
 * Algorithm choice (2026-09-06): **Ed25519** via `EC::createKey('Ed25519')`,
 * not RSA. Ed25519 is phpseclib4's modern default — small (~400 byte public)
 * keys, fast generation, short fingerprint, no exponent-size knob. It is a
 * first-class OpenSSH type (`ssh-ed25519`) that `SshConnection`'s
 * `PublicKeyLoader::loadPrivateKey()` accepts in its native `-----BEGIN
 * OPENSSH PRIVATE KEY-----` form (EC/Formats/Keys/OpenSSH). RSA (2048+) would
 * work but is larger and slower for no benefit here. phpseclib4's `EC` class
 * (rather than a bare Curves\Ed25519) is used because it wires up the whole
 * key lifecycle — generate, export private (OpenSSH PEM), export public
 * (authorized_keys line), and round-trip via PublicKeyLoader.
 *
 * This is the only place private key material is created; it is never logged,
 * serialized, or exposed beyond the UserSshKey `private_key` column (which is
 * Laravel `encrypted`-cast at rest).
 */
class SshKeyGenerator
{
    /**
     * Generate a fresh Ed25519 keypair.
     *
     * @return array{private_key: string, public_key: string, key_fingerprint: string}
     */
    public function generate(): array
    {
        $privateKey = EC::createKey('Ed25519');

        $privateKeyPem = $privateKey->toString('OpenSSH');
        $publicKey = $privateKey->getPublicKey()->toString('OpenSSH');

        return [
            'private_key' => $privateKeyPem,
            'public_key' => $publicKey,
            'key_fingerprint' => $this->fingerprint($publicKey),
        ];
    }

    /**
     * Compute the standard `ssh-keygen -lf` SHA256 fingerprint for a public key.
     *
     * Accepts a full authorized_keys line (`ssh-ed25519 <base64> [comment]`) or
     * the bare `<type> <base64>` form, strips any trailing comment, and hashes
     * the decoded blob (which itself begins with the `ssh-ed25519\0...` type
     * prefix) to produce `SHA256:<base64>`.
     */
    public function fingerprint(string $publicKey): string
    {
        $blob = $this->publicKeyBlob($publicKey);

        return 'SHA256:'.base64_encode(hash('sha256', $blob, true));
    }

    /**
     * Extract the raw binary public-key blob from an OpenSSH public key line.
     */
    protected function publicKeyBlob(string $publicKey): string
    {
        $parts = preg_split('/\s+/', trim($publicKey));

        // The blob is the base64 token following the key type.
        $encoded = $parts[1] ?? '';

        return base64_decode($encoded, true) ?: '';
    }
}
