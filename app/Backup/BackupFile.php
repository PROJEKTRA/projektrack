<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Backup;

use RuntimeException;

/**
 * An encrypted backup file. Writing needs only the public key, so a stolen
 * server cannot read its own backups; the secret key is kept elsewhere.
 * Layout: magic, sealed stream key, stream header, then encrypted chunks.
 * A signed backup (BL-036) has its own magic and ends with an Ed25519
 * signature over everything before it. The signing key stays on the server,
 * the verify key is kept off it with the secret key: anyone with the public
 * key can write a backup, but only this installation can sign one.
 */
final class BackupFile
{
    private const string MAGIC = "PTKBAK1\n";

    private const string SIGNED = "PTKBAK2\n";

    private const string CONTEXT = "PTKBAK2 signature\n";

    private const int CHUNK = 65536;

    /** @return array{public: string, secret: string, signing: string, verify: string} base64 */
    public static function generateKeys(): array
    {
        $pair = sodium_crypto_box_keypair();
        $sign = sodium_crypto_sign_keypair();

        return [
            'public' => base64_encode(sodium_crypto_box_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_box_secretkey($pair)),
            'signing' => base64_encode(sodium_crypto_sign_secretkey($sign)),
            'verify' => base64_encode(sodium_crypto_sign_publickey($sign)),
        ];
    }

    public static function encrypt(string $plainFile, string $target, string $publicKey, ?string $signingKey = null): void
    {
        $public = self::key($publicKey, SODIUM_CRYPTO_BOX_PUBLICKEYBYTES);
        $signing = $signingKey === null ? null : self::key($signingKey, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        $in = self::open($plainFile, 'rb');
        $out = self::open($target, 'xb');
        @chmod($target, 0600);
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        /** @var array{string, string} $started */
        $started = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        [$state, $header] = $started;
        $hash = hash_init('sha512');
        $write = function (string $data) use ($out, $hash): void {
            if (fwrite($out, $data) !== strlen($data)) {
                throw new RuntimeException('The backup could not be written. Is the disk full?');
            }
            hash_update($hash, $data);
        };
        $write(($signing === null ? self::MAGIC : self::SIGNED).sodium_crypto_box_seal($key, $public).$header);
        do {
            $chunk = (string) stream_get_contents($in, self::CHUNK);
            $last = feof($in) || strlen($chunk) < self::CHUNK;
            $write(sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
        } while (! $last);
        if ($signing !== null) {
            $signature = sodium_crypto_sign_detached(self::CONTEXT.hash_final($hash, true), $signing);
            if (fwrite($out, $signature) !== strlen($signature)) {
                throw new RuntimeException('The backup could not be written. Is the disk full?');
            }
            sodium_memzero($signing);
        }
        sodium_memzero($key);
        fclose($in);
        fclose($out);
    }

    /**
     * With a verify key only a backup signed by that installation is read;
     * the signature is checked before anything is decrypted.
     */
    public static function decrypt(string $file, string $plainFile, string $secretKey, ?string $verifyKey = null): void
    {
        // Checks and decrypts one private copy, so the file cannot change
        // between the signature check and the decryption.
        $copy = tempnam(dirname($plainFile), 'ptkbak');
        if ($copy === false) {
            throw new RuntimeException('The disk is full.');
        }

        try {
            @chmod($copy, 0600);
            $source = self::open($file, 'rb');
            $target = self::open($copy, 'wb');
            $copied = stream_copy_to_stream($source, $target);
            fclose($source);
            if (fclose($target) === false || $copied === false) {
                throw new RuntimeException('The disk is full.');
            }
            self::decryptCopy($copy, $plainFile, $secretKey, $verifyKey);
        } finally {
            @unlink($copy);
        }
    }

    private static function decryptCopy(string $file, string $plainFile, string $secretKey, ?string $verifyKey): void
    {
        $secret = self::key($secretKey, SODIUM_CRYPTO_BOX_SECRETKEYBYTES);
        $verify = $verifyKey === null ? null : self::key($verifyKey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, sodium_crypto_box_publickey_from_secretkey($secret));
        $in = self::open($file, 'rb');
        $sealed = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES + SODIUM_CRYPTO_BOX_SEALBYTES;
        $magic = stream_get_contents($in, strlen(self::MAGIC));
        $end = (int) filesize($file);
        if ($magic === self::SIGNED) {
            if ($verify === null) {
                throw new RuntimeException('This backup is signed: give the verify key to check where it comes from.');
            }
            $end -= SODIUM_CRYPTO_SIGN_BYTES;
            self::verify($in, $end, $verify);
        } elseif ($magic !== self::MAGIC) {
            throw new RuntimeException('This is not a backup file.');
        } elseif ($verify !== null) {
            throw new RuntimeException('This backup is not signed, so where it comes from cannot be checked.');
        }
        $key = sodium_crypto_box_seal_open((string) stream_get_contents($in, $sealed), $pair);
        if ($key === false) {
            throw new RuntimeException('The key does not fit this backup.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull((string) stream_get_contents($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
        $out = self::open($plainFile, 'xb');
        @chmod($plainFile, 0600);
        $tag = null;
        while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            $chunk = (string) stream_get_contents($in, max(0, min(self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES, $end - (int) ftell($in))));
            $result = $chunk === '' ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
            if ($result === false) {
                // Also a file that was cut off: its last part is missing.
                throw new RuntimeException('The backup is damaged.');
            }
            /** @var array{string, int} $result */
            [$plain, $tag] = $result;
            if (fwrite($out, $plain) !== strlen($plain)) {
                throw new RuntimeException('The disk is full.');
            }
        }
        fclose($in);
        fclose($out);
    }

    /**
     * Hashes everything before the signature and checks it, then puts the
     * file pointer back behind the magic.
     *
     * @param  resource  $in
     * @param  non-empty-string  $verify
     */
    private static function verify($in, int $end, string $verify): void
    {
        $start = (int) ftell($in);
        if ($end < $start) {
            throw new RuntimeException('The backup is damaged.');
        }
        rewind($in);
        $hash = hash_init('sha512');
        $left = $end;
        while ($left > 0) {
            $part = (string) stream_get_contents($in, min(self::CHUNK, $left));
            if ($part === '') {
                throw new RuntimeException('The backup is damaged.');
            }
            hash_update($hash, $part);
            $left -= strlen($part);
        }
        $signature = (string) stream_get_contents($in, SODIUM_CRYPTO_SIGN_BYTES);
        $digest = hash_final($hash, true);
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || ! sodium_crypto_sign_verify_detached($signature, self::CONTEXT.$digest, $verify)) {
            throw new RuntimeException('The signature does not fit: this backup was not made by this installation, or it was changed.');
        }
        fseek($in, $start);
    }

    /** @return non-empty-string */
    private static function key(string $base64, int $length): string
    {
        $key = base64_decode(trim($base64), true);
        if ($key === false || $key === '' || strlen($key) !== $length) {
            throw new RuntimeException('The backup key is not valid.');
        }

        return $key;
    }

    /** @return resource */
    private static function open(string $file, string $mode)
    {
        $handle = @fopen($file, $mode);
        if ($handle === false) {
            throw new RuntimeException(basename($file).' cannot be opened.');
        }

        return $handle;
    }
}
