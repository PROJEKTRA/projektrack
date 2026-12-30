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
 * One rule for the light of a project (S-1921). Without a row the company, or the project itself, says nothing.
 *
 * @property string $id
 * @property string|null $project_id null: for every project of the company
 * @property string $rule
 * @property int|null $amber null, as red: the rule is off
 * @property int|null $red
 */
#[Fillable(['project_id', 'rule', 'amber', 'red'])]
class HealthRule extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'project_health_rules';

    protected function casts(): array
    {
        return ['amber' => 'integer', 'red' => 'integer'];
    }
}
