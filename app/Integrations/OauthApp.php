<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A program that may act for people who allow it (PRD-INT-02). Its id is the client id.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $secret SHA-256; null for a program that cannot keep one
 * @property list<string> $redirects
 * @property list<string> $scopes
 * @property int $per_minute
 */
#[Fillable(['name', 'secret', 'redirects', 'scopes', 'per_minute'])]
#[Hidden(['secret'])]
class OauthApp extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['redirects' => 'array', 'scopes' => 'array', 'per_minute' => 'integer'];
    }
}
