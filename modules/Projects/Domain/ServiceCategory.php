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
 * A kind of service in the words of the company (S-1829).
 *
 * @property string $id
 * @property string $key
 * @property string|null $name for every language; null: the name that ships
 * @property array<string, string>|null $names for single languages of documents
 * @property bool $hidden
 * @property string $rate_class
 * @property int $sort_order
 */
#[Fillable(['key', 'name', 'names', 'hidden', 'rate_class', 'sort_order'])]
class ServiceCategory extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['names' => 'array', 'hidden' => 'boolean', 'sort_order' => 'integer'];
    }
}
