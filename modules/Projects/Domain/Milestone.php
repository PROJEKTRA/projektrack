<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A day by which something is reached (PRD-PROJ-07).
 *
 * @property string $id
 * @property string $project_id
 * @property string|null $work_package_id
 * @property string $name
 * @property CarbonInterface $due_date
 * @property string $status
 * @property bool $billing_relevant
 */
#[Fillable(['project_id', 'work_package_id', 'name', 'due_date', 'status', 'billing_relevant'])]
class Milestone extends Model
{
    use BelongsToTenant, HasUlids;

    public const array STATUSES = ['open', 'reached'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'billing_relevant' => 'boolean'];
    }
}
