<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Audit\AuditLog;
use App\Models\ApiToken;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2.0, authorization code flow, always with PKCE (RFC 6749, RFC 7636,
 * RFC 9700). Codes work once and for a minute, access tokens for an hour.
 * Every use of a refresh token replaces it; an old one that comes back means
 * somebody else has it, so all the app has from this person ends.
 *
 * @phpstan-type Asked array{app: OauthApp, redirect: string, scopes: list<string>, state: string|null, challenge: string}
 * @phpstan-type Tokens array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string}
 */
final class OauthServer
{
    private const int CODE_SECONDS = 60;

    private const int ACCESS_SECONDS = 3600;

    /** Without use in this time a person is asked again. */
    private const int REFRESH_DAYS = 30;

    /** And after this time in any case. */
    private const int GRANT_DAYS = 180;

    public function __construct(private readonly OauthApps $apps, private readonly AuditLog $audit) {}

    /** The app; null when it or the address is not registered, so nothing is ever sent there. */
    public function known(string $clientId, string $redirect): ?OauthApp
    {
        $app = OauthApp::query()->find($clientId);

        return $app !== null && in_array($redirect, $app->redirects, true) ? $app : null;
    }

    /**
     * @param  array<array-key, mixed>  $query
     * @return Asked
     *
     * @throws OauthError
     */
    public function asked(OauthApp $app, string $redirect, array $query): array
    {
        $text = fn (string $key): string => is_string($query[$key] ?? null) ? $query[$key] : '';
        if ($text('response_type') !== 'code') {
            throw new OauthError('unsupported_response_type');
        }
        if ($text('code_challenge_method') !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}\z/', $text('code_challenge')) !== 1) {
            throw new OauthError('invalid_request');
        }
        $scopes = $text('scope') === '' ? $app->scopes : array_values(array_unique(explode(' ', $text('scope'))));
        if ($scopes === [] || array_diff($scopes, $app->scopes) !== [] || array_diff($scopes, array_keys($this->apps->scopes())) !== []) {
            throw new OauthError('invalid_scope');
        }

        return ['app' => $app, 'redirect' => $redirect, 'scopes' => $scopes, 'state' => $text('state') === '' ? null : $text('state'), 'challenge' => $text('code_challenge')];
    }

    /**
     * The person said yes.
     *
     * @param  Asked  $asked
     */
    public function allow(array $asked, User $user): string
    {
        $code = Str::random(43);
        $grant = OauthGrant::query()->create(['app_id' => $asked['app']->id, 'user_id' => $user->id, 'scopes' => $asked['scopes'], 'redirect' => $asked['redirect'], 'code' => hash('sha256', $code), 'challenge' => $asked['challenge'], 'code_until' => now()->addSeconds(self::CODE_SECONDS), 'expires_at' => now()->addSeconds(self::CODE_SECONDS)]);
        $this->audit->record('oauth.allowed', $grant, ['app' => $asked['app']->name, 'scopes' => $asked['scopes']], $user);

        return $code;
    }

    /** @throws OauthError */
    public function client(string $id, string $secret): OauthApp
    {
        $app = OauthApp::query()->find($id);
        if ($app === null || ($app->secret !== null && ! hash_equals($app->secret, hash('sha256', $secret)))) {
            throw new OauthError('invalid_client');
        }

        return $app;
    }

    /**
     * @return Tokens
     *
     * @throws OauthError
     */
    public function exchange(OauthApp $app, string $code, string $redirect, string $verifier): array
    {
        return $this->locked(OauthGrant::query()->where('app_id', $app->id)->where('code', hash('sha256', $code)), function (OauthGrant $grant) use ($app, $redirect, $verifier): ?array {
            if ($grant->code_used_at !== null) {
                $this->end($grant, 'code_again');

                return null;
            }
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if ($grant->code_until === null || $grant->code_until->isPast() || $grant->redirect !== $redirect || preg_match('/^[A-Za-z0-9._~-]{43,128}\z/', $verifier) !== 1 || ! hash_equals((string) $grant->challenge, $challenge)) {
                return null;
            }
            $grant->forceFill(['code_used_at' => now()]);

            return $this->issue($app, $grant);
        });
    }

    /**
     * @return Tokens
     *
     * @throws OauthError
     */
    public function refresh(OauthApp $app, string $token): array
    {
        return $this->locked(self::byRefresh($app, $token), function (OauthGrant $grant) use ($app, $token): ?array {
            // However old it is: one of the two who hold it stole it.
            if (! hash_equals((string) $grant->refresh, hash('sha256', $token))) {
                $this->end($grant, 'refresh_again');

                return null;
            }

            return $grant->expires_at->isPast() || $grant->created_at->addDays(self::GRANT_DAYS)->isPast() ? null : $this->issue($app, $grant, $token);
        });
    }

    /** A token the app no longer needs; nothing is said about one that is not there (RFC 7009). */
    public function revoke(OauthApp $app, string $token): void
    {
        $grant = self::byRefresh($app, $token)->first();
        $access = $grant === null ? ApiToken::findToken($token) : null;
        if ($access instanceof ApiToken && $access->app_id === $app->id) {
            $grant = OauthGrant::query()->find($access->grant_id);
        }
        if ($grant !== null) {
            $this->end($grant, 'app');
        }
    }

    /** A person takes back what they allowed an app. */
    public function withdraw(string $appId, User $user): void
    {
        foreach (OauthGrant::query()->where('app_id', $appId)->where('user_id', $user->id)->get() as $grant) {
            $this->end($grant, 'person');
        }
    }

    /**
     * A refresh token is "<family>.<random>"; the family stays the same for all of a grant.
     *
     * @return Builder<OauthGrant>
     */
    private static function byRefresh(OauthApp $app, string $token): Builder
    {
        return OauthGrant::query()->where('app_id', $app->id)->where('refresh_family', hash('sha256', explode('.', $token)[0]));
    }

    /**
     * Errors only after the transaction, so ending a stolen grant is kept.
     *
     * @param  Builder<OauthGrant>  $find
     * @param  Closure(OauthGrant): (Tokens|null)  $then
     * @return Tokens
     *
     * @throws OauthError
     */
    private function locked(Builder $find, Closure $then): array
    {
        $tokens = DB::transaction(function () use ($find, $then): ?array {
            $grant = $find->lockForUpdate()->first();
            $user = $grant === null ? null : User::query()->find($grant->user_id);

            return $grant === null || $user === null || $user->deactivated_at !== null ? null : $then($grant);
        });

        return $tokens ?? throw new OauthError('invalid_grant');
    }

    /** @return Tokens|null */
    private function issue(OauthApp $app, OauthGrant $grant, ?string $before = null): ?array
    {
        // What a module that went offered is gone here too.
        $scopes = array_values(array_intersect($grant->scopes, $app->scopes, array_keys($this->apps->scopes())));
        $user = User::query()->find($grant->user_id);
        if ($scopes === [] || $user === null) {
            return null;
        }
        $family = $before === null ? Str::random(43) : explode('.', $before)[0];
        $refresh = $family.'.'.Str::random(43);
        $grant->forceFill(['refresh_family' => hash('sha256', $family), 'refresh' => hash('sha256', $refresh), 'expires_at' => now()->addDays(self::REFRESH_DAYS)])->save();
        ApiToken::query()->where('grant_id', $grant->id)->delete();
        $made = $user->createToken($app->name, $scopes, now()->addSeconds(self::ACCESS_SECONDS));
        $made->accessToken->forceFill(['grant_id' => $grant->id, 'app_id' => $app->id])->save();

        return ['access_token' => $made->plainTextToken, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_SECONDS, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes)];
    }

    private function end(OauthGrant $grant, string $why): void
    {
        $this->audit->record('oauth.ended', $grant, ['why' => $why]);
        ApiToken::query()->where('grant_id', $grant->id)->delete();
        $grant->delete();
    }
}
