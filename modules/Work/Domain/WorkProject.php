<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tasks of a project: its short name and the next number.
 *
 * @property string $id
 * @property string $project_id
 * @property string $key
 * @property int $next_no
 */
#[Fillable(['project_id', 'key', 'next_no'])]
class WorkProject extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['next_no' => 'integer'];
    }
}
