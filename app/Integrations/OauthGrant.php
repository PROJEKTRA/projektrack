<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What one person allowed one app. Codes and tokens are stored hashed.
 *
 * @property string $id
 * @property string $app_id
 * @property string $user_id
 * @property list<string> $scopes
 * @property string $redirect
 * @property string|null $code
 * @property string|null $challenge
 * @property CarbonInterface|null $code_until
 * @property CarbonInterface|null $code_used_at
 * @property string|null $refresh
 * @property string|null $refresh_family
 * @property CarbonInterface $expires_at
 * @property CarbonInterface $created_at
 */
#[Fillable(['app_id', 'user_id', 'scopes', 'redirect', 'code', 'challenge', 'code_until', 'code_used_at', 'refresh', 'refresh_family', 'expires_at'])]
#[Hidden(['code', 'challenge', 'refresh', 'refresh_family'])]
class OauthGrant extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['scopes' => 'array', 'code_until' => 'datetime', 'code_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
