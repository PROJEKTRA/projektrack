<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Rounding and the minimum of a client where they differ from the company (S-1836).
 *
 * @property string $id
 * @property string $company_id
 * @property int|null $rounding_minutes null: as the company
 * @property int|null $minimum_minutes null: as the company
 */
#[Fillable(['company_id', 'rounding_minutes', 'minimum_minutes'])]
class ClientRounding extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['rounding_minutes' => 'integer', 'minimum_minutes' => 'integer'];
    }
}
