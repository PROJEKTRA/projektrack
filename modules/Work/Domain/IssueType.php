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
 * @property string $id
 * @property string $name a string key for a shipped one until somebody renames it
 * @property string|null $standard
 * @property int $level 1 holds others, 0 is work, -1 is a part of it
 * @property string $workflow_id
 * @property bool $active
 * @property int $sort_order
 */
#[Fillable(['name', 'standard', 'level', 'workflow_id', 'active', 'sort_order'])]
class IssueType extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['level' => 'integer', 'active' => 'boolean', 'sort_order' => 'integer'];
    }
}
