<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use ParagonIE\ConstantTime\Base64UrlSafe;

/** A device with one passkey, as the browser would answer for it: an own key, no attestation. */
final class SoftPasskey
{
    public int $counter = 0;

    /** Whether the device checked the person: finger, face or PIN. */
    public bool $checked = true;

    /** Whether the store of the device copies the passkey to other devices. */
    public bool $synced = false;

    public string $origin;

    private readonly \OpenSSLAsymmetricKey $key;

    private readonly string $id;

    private string $handle = '';

    public function __construct()
    {
        // PHP on Windows looks for a settings file of OpenSSL that is not there; an empty one does.
        $settings = (string) tempnam(sys_get_temp_dir(), 'ssl');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $settings]);
        unlink($settings);
        assert($key !== false);
        $this->key = $key;
        $this->id = random_bytes(32);
        $this->origin = url('');
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function create(array $options): array
    {
        $this->handle = $options['user']['id'];
        $point = openssl_pkey_get_details($this->key)['ec'];
        [$x, $y] = array_map(fn (string $n): string => str_pad($n, 32, "\0", STR_PAD_LEFT), [$point['x'], $point['y']]);
        $cose = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20{$x}\x22\x58\x20{$y}";
        $data = $this->data($options['rp']['id'], 0x40).str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$cose;
        $attestation = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58".chr(strlen($data)).$data;

        return $this->answer(['clientDataJSON' => $this->client('webauthn.create', $options), 'attestationObject' => $attestation]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function get(array $options): array
    {
        $this->counter++;
        $data = $this->data($options['rpId'], 0);
        $client = $this->client('webauthn.get', $options);
        openssl_sign($data.hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->answer(['clientDataJSON' => $client, 'authenticatorData' => $data, 'signature' => $signature], ['userHandle' => $this->handle]);
    }

    private function data(string $address, int $flags): string
    {
        return hash('sha256', $address, true).chr($flags | 0x01 | ($this->checked ? 0x04 : 0) | ($this->synced ? 0x18 : 0)).pack('N', $this->counter);
    }

    /** @param  array<string, mixed>  $options */
    private function client(string $type, array $options): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => $options['challenge'], 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, string>  $parts
     * @param  array<string, string>  $more
     * @return array<string, mixed>
     */
    private function answer(array $parts, array $more = []): array
    {
        $id = Base64UrlSafe::encodeUnpadded($this->id);

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'clientExtensionResults' => [], 'response' => array_map(Base64UrlSafe::encodeUnpadded(...), $parts) + $more];
    }
}
