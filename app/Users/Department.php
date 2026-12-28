<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A department of the company (S-1855). Who is in it is kept with the person (users.department_id).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $lead_id
 */
#[Fillable(['name', 'lead_id'])]
class Department extends Model
{
    use BelongsToTenant, HasUlids;
}
