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
 * A query somebody keeps, or the fields of the list, and how the list looks.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $name
 * @property string $query
 * @property bool $shared
 * @property array<string, string>|null $look parts of the address of the list; null for one kept before S-1757
 */
#[Fillable(['owner_id', 'name', 'query', 'shared', 'look'])]
class WorkFilter extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['shared' => 'boolean', 'look' => 'array'];
    }
}
