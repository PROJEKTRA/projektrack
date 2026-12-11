<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Licensing\Domain;

use App\Licensing\LicenseToken;
use RuntimeException;

/**
 * Signs licenses on this instance, only when the licensor switched that on
 * (ADR-0003 section 3): with the key file of ee/licensing/issue.php outside the
 * web root and its passphrase in the environment. Without it licenses are
 * signed offline, and no private key is ever here.
 */
final class Signer
{
    public function configured(): bool
    {
        return $this->setting('key_file') !== '' && $this->setting('passphrase') !== '';
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws RuntimeException when the key file cannot be opened
     */
    public function sign(array $payload): string
    {
        $path = $this->setting('key_file');
        $file = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $part = fn (string $name): string => is_array($file) && is_string($file[$name] ?? null) ? (string) base64_decode($file[$name], true) : '';
        $kid = is_array($file) ? ($file['kid'] ?? null) : null;
        if (! is_string($kid) || strlen($part('salt')) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || strlen($part('nonce')) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('The license key file is missing or is not one.');
        }
        $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $this->setting('passphrase'), $part('salt'),
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $secret = sodium_crypto_secretbox_open($part('key'), $part('nonce'), $key);
        if (! is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('The passphrase is wrong or the license key file is damaged.');
        }

        return LicenseToken::encode([...$payload, 'kid' => $kid, 'issued_at' => gmdate('Y-m-d\TH:i:s\Z', now()->getTimestamp())], $secret);
    }

    private function setting(string $key): string
    {
        $value = config("licensing.signing.{$key}");

        return is_string($value) ? $value : '';
    }
}
