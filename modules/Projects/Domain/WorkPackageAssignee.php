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
 * A person assigned to a work package (S-0942); always a member of the project.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $work_package_id
 * @property string $user_id
 */
#[Fillable(['work_package_id', 'user_id'])]
class WorkPackageAssignee extends Model
{
    use BelongsToTenant, HasUlids;
}
