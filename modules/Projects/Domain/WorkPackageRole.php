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
 * A work role a work package is assigned to (S-1710).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $work_package_id
 * @property string $job_role_id
 */
#[Fillable(['work_package_id', 'job_role_id'])]
class WorkPackageRole extends Model
{
    use BelongsToTenant, HasUlids;
}
