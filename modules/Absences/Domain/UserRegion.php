<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Whose public holidays a person has, when not those of the company.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $region
 */
#[Fillable(['user_id', 'region'])]
class UserRegion extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_regions';
}
