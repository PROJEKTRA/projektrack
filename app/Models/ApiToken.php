<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use App\Integrations\OauthApp;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A personal access token for the REST API (S-0913). Only the SHA-256 of the
 * secret is stored; the tenant scope means a token is not even found on
 * another tenant's host.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property string $token
 * @property list<string> $abilities
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface $expires_at
 * @property CarbonInterface|null $created_at
 */
class ApiToken extends PersonalAccessToken
{
    use BelongsToTenant, HasUlids;

    protected $table = 'api_tokens';

    /** @var list<string> */
    protected $hidden = ['token'];

    /** `last_used_at` is written at most once in this many seconds (BL-012). */
    public const int LAST_USED_PRECISION = 60;

    /** Requests a minute of the app this token belongs to, for all its people; null for a personal token. */
    public function appLimit(): ?int
    {
        return $this->app_id === null ? null : OauthApp::query()->find($this->app_id)->per_minute ?? 1;
    }

    protected static function booted(): void
    {
        // Every request with a token would write it; once a minute is precise enough.
        static::saving(function (ApiToken $token): ?bool {
            $previous = $token->getOriginal('last_used_at');

            return $token->exists && array_keys($token->getDirty()) === ['last_used_at']
                && $previous instanceof CarbonInterface && $previous->diffInSeconds(now(), true) < self::LAST_USED_PRECISION
                ? false
                : null;
        });
    }

    /**
     * Only scopes named on the token count; a wildcard grants nothing.
     *
     * @param  string  $ability
     */
    public function can($ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    /**
     * @param  string  $ability
     */
    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }
}
