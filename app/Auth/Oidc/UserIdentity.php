<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The account of a person at a provider.
 *
 * @property string $id
 * @property string $provider_id
 * @property string $user_id
 * @property string $subject SHA-256
 * @property CarbonInterface|null $used_at
 */
#[Fillable(['provider_id', 'user_id', 'subject', 'used_at'])]
class UserIdentity extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['used_at' => 'datetime'];
    }
}
