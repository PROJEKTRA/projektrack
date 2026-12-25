<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SavedViews;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The address of a list under a name.
 *
 * @property string $id
 * @property string $owner_id
 * @property string $list
 * @property string $name
 * @property array<string, string|array<string, string>> $address
 * @property bool $shared
 */
#[Fillable(['owner_id', 'list', 'name', 'address', 'shared'])]
class SavedView extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['address' => 'array', 'shared' => 'boolean'];
    }
}
