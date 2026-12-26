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
 * What stands in one field of one project (BL-052), work package or contract (S-1811, S-1812).
 *
 * @property string $id
 * @property string|null $project_id
 * @property string|null $work_package_id
 * @property string|null $contract_id
 * @property string $project_field_id
 * @property string $value
 */
#[Fillable(['project_id', 'work_package_id', 'contract_id', 'project_field_id', 'value'])]
class ProjectFieldValue extends Model
{
    use BelongsToTenant, HasUlids;
}
