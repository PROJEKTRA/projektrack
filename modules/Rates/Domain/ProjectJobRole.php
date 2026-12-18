<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A job a person has in one project.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $user_id
 * @property string $job_role_id
 * @property CarbonInterface|null $removed_at
 */
#[Fillable(['project_id', 'user_id', 'job_role_id', 'removed_at'])]
class ProjectJobRole extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }
}
