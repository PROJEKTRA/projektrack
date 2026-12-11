<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use App\Support\PublicAddress;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * OpenID Connect, authorization code flow with PKCE (PRD-INT-06). The identity
 * comes straight from the token endpoint of the provider over a checked TLS
 * connection, which stands in for its signature (OpenID Connect Core 3.1.3.7, 6).
 *
 * @phpstan-type Attempt array{provider: string, state: string, nonce: string, verifier: string, user: string|null, until: int}
 */
final class OidcClient
{
    /** How long a person may take at the provider. */
    private const int SECONDS = 600;

    public function __construct(private readonly PublicAddress $addresses) {}

    /**
     * @param  string|null  $userId  a signed-in person who connects an account
     * @return array{url: string, attempt: Attempt}
     *
     * @throws OidcFailed
     */
    public function start(IdentityProvider $provider, string $redirect, ?string $userId = null): array
    {
        $at = $this->discover($provider->issuer)['authorization_endpoint'];
        $attempt = ['provider' => $provider->id, 'state' => Str::random(43), 'nonce' => Str::random(43), 'verifier' => Str::random(64), 'user' => $userId, 'until' => now()->getTimestamp() + self::SECONDS];
        $query = http_build_query([
            'response_type' => 'code', 'client_id' => $provider->client_id, 'redirect_uri' => $redirect, 'scope' => 'openid',
            'state' => $attempt['state'], 'nonce' => $attempt['nonce'],
            'code_challenge' => self::base64Url(hash('sha256', $attempt['verifier'], true)), 'code_challenge_method' => 'S256',
            ...($userId === null ? [] : ['prompt' => 'login']),
        ], '', '&', PHP_QUERY_RFC3986);

        return ['url' => $at.(str_contains($at, '?') ? '&' : '?').$query, 'attempt' => $attempt];
    }

    /**
     * @param  Attempt  $attempt
     * @return string the name of the account at the provider
     *
     * @throws OidcFailed
     */
    public function finish(IdentityProvider $provider, array $attempt, string $state, string $code, ?string $issuer, string $redirect): string
    {
        if ($attempt['provider'] !== $provider->id || ! hash_equals($attempt['state'], $state) || $attempt['until'] < now()->getTimestamp()) {
            throw new OidcFailed('state');
        }
        // RFC 9207: an answer that names another issuer belongs to another sign-in.
        if ($issuer !== null && $issuer !== $provider->issuer) {
            throw new OidcFailed('issuer of the answer');
        }
        $found = $this->discover($provider->issuer);
        if ($issuer === null && $found['names_itself']) {
            throw new OidcFailed('the answer names no issuer');
        }
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $attempt['verifier'], 'client_id' => $provider->client_id];
        $client = $this->client($found['token_endpoint'])->asForm();
        if (($provider->client_secret ?? '') !== '') {
            if (in_array('client_secret_post', $found['auth'], true) && ! in_array('client_secret_basic', $found['auth'], true)) {
                $form['client_secret'] = $provider->client_secret;
            } else {
                $client = $client->withBasicAuth(rawurlencode($provider->client_id), rawurlencode((string) $provider->client_secret));
            }
        }
        try {
            $answer = $client->post($found['token_endpoint'], $form);
        } catch (Throwable) {
            throw new OidcFailed('token endpoint not reached');
        }
        $token = $answer->successful() ? $answer->json('id_token') : null;
        if (! is_string($token)) {
            throw new OidcFailed("token endpoint answered {$answer->status()}");
        }

        return self::identity($provider, $attempt['nonce'], $token);
    }

    /** @return string the name of the account at the provider */
    private static function identity(IdentityProvider $provider, string $nonce, string $token): string
    {
        $parts = explode('.', $token);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (! is_array($claims)) {
            throw new OidcFailed('not a token');
        }
        $now = now()->getTimestamp();
        $audience = (array) ($claims['aud'] ?? []);
        $party = $claims['azp'] ?? null;
        $problem = match (true) {
            ($claims['iss'] ?? null) !== $provider->issuer => 'issuer',
            ! in_array($provider->client_id, $audience, true) => 'audience',
            (count($audience) > 1 || $party !== null) && $party !== $provider->client_id => 'authorized party',
            ! is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] <= $now - 60 => 'expired',
            ! is_numeric($claims['iat'] ?? null) || (int) $claims['iat'] > $now + 300 => 'issued in the future',
            ! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce']) => 'nonce',
            ! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255 => 'subject',
            default => null,
        };
        if ($problem !== null) {
            throw new OidcFailed($problem);
        }

        return (string) $claims['sub'];
    }

    /**
     * @return array{authorization_endpoint: string, token_endpoint: string, auth: list<string>, names_itself: bool}
     *
     * @throws OidcFailed
     */
    public function discover(string $issuer): array
    {
        $key = 'oidc.'.hash('sha256', $issuer);
        $kept = Cache::get($key);
        if (is_array($kept) && is_string($kept['authorization_endpoint'] ?? null) && is_string($kept['token_endpoint'] ?? null) && is_array($kept['auth'] ?? null) && is_bool($kept['names_itself'] ?? null)) {
            return ['authorization_endpoint' => $kept['authorization_endpoint'], 'token_endpoint' => $kept['token_endpoint'], 'auth' => array_values(array_filter($kept['auth'], is_string(...))), 'names_itself' => $kept['names_itself']];
        }
        $url = rtrim($issuer, '/').'/.well-known/openid-configuration';
        try {
            $answer = $this->client($url)->acceptJson()->get($url);
        } catch (OidcFailed $e) {
            throw $e;
        } catch (Throwable) {
            throw new OidcFailed('provider not reached');
        }
        $data = $answer->successful() ? $answer->json() : null;
        $authorize = is_array($data) ? $data['authorization_endpoint'] ?? null : null;
        $token = is_array($data) ? $data['token_endpoint'] ?? null : null;
        if (! is_array($data) || ($data['issuer'] ?? null) !== $issuer) {
            throw new OidcFailed('the provider names another issuer');
        }
        if (! is_string($authorize) || ! is_string($token) || ! PublicAddress::looksRight($authorize) || ! PublicAddress::looksRight($token)) {
            throw new OidcFailed('addresses of the provider');
        }
        $auth = $data['token_endpoint_auth_methods_supported'] ?? null;
        $found = ['authorization_endpoint' => $authorize, 'token_endpoint' => $token, 'auth' => array_values(array_filter(is_array($auth) ? $auth : [], is_string(...))), 'names_itself' => ($data['authorization_response_iss_parameter_supported'] ?? null) === true];
        Cache::put($key, $found, now()->addHour());

        return $found;
    }

    private function client(string $url): PendingRequest
    {
        return $this->addresses->client($url) ?? throw new OidcFailed('address of the provider');
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
