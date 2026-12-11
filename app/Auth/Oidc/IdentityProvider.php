<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Where people of a company have an account they may sign in with.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $issuer
 * @property string $client_id
 * @property string|null $client_secret
 */
#[Fillable(['name', 'issuer', 'client_id', 'client_secret'])]
#[Hidden(['client_secret'])]
class IdentityProvider extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['client_secret' => 'encrypted'];
    }
}
