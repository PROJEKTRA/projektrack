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
 * A field the company added to its projects (BL-052), work packages or contracts (S-1811, S-1812).
 *
 * @property string $id
 * @property string $object project, work_package or contract
 * @property string $name
 * @property string $type
 * @property list<string>|null $options
 * @property bool $required
 * @property bool $restricted
 * @property bool $in_list
 * @property int $sort_order
 */
#[Fillable(['object', 'name', 'type', 'options', 'required', 'restricted', 'in_list', 'sort_order'])]
class ProjectField extends Model
{
    use BelongsToTenant, HasUlids;

    public const array TYPES = ['text', 'number', 'date', 'select'];

    protected function casts(): array
    {
        return ['options' => 'array', 'required' => 'boolean', 'restricted' => 'boolean', 'in_list' => 'boolean', 'sort_order' => 'integer'];
    }
}
