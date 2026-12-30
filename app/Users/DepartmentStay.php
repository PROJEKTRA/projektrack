<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * From this day on a person is in this department, or in none (S-2036). Only Departments writes it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string|null $department_id
 * @property CarbonImmutable $valid_from
 */
#[Fillable(['user_id', 'department_id', 'valid_from'])]
class DepartmentStay extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['valid_from' => 'immutable_date'];
    }
}
