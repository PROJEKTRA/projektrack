<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An address that is entered and not proved yet (S-1777).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $host
 * @property string $token
 */
#[Fillable(['host', 'token'])]
class TenantDomainClaim extends Model
{
    use BelongsToTenant, HasUlids;

    /** Name of the TXT entry to make at the domain provider. */
    public function entry(): string
    {
        return "_verify.{$this->host}";
    }

    /** Its value; names neither the product nor the organization. */
    public function proof(): string
    {
        return "verify={$this->token}";
    }
}
