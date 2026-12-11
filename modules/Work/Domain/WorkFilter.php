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
 * A query somebody keeps.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property string $query
 * @property bool $shared
 */
#[Fillable(['owner_id', 'name', 'query', 'shared'])]
class WorkFilter extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['shared' => 'boolean'];
    }
}
