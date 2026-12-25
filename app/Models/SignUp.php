<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Somebody wants a workspace and has not confirmed the address yet (S-1776).
 * Belongs to no tenant, there is none yet; deleted after 24 hours.
 *
 * @property string $id
 * @property string $company
 * @property string $name
 * @property string $email
 * @property string $country
 * @property string $locale
 * @property string $token SHA-256 of the token in the mail
 * @property array<string, string> $accepted addresses of the texts that were accepted
 * @property Carbon $created_at
 */
#[Fillable(['company', 'name', 'email', 'country', 'locale', 'token', 'accepted'])]
class SignUp extends Model
{
    use HasUlids;

    public const int HOURS = 24;

    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['accepted' => 'array'];
    }
}
