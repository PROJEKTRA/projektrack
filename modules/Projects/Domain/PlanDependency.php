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
 * One item of a plan waits for another (PRD-GANTT-02). The first letter of
 * the kind is the predecessor, the second the successor: S start, F finish.
 *
 * @property string $id
 * @property string $project_id
 * @property string $predecessor "type:id"
 * @property string $successor "type:id"
 * @property string $kind
 * @property int $lag_days negative: may begin that much earlier
 */
#[Fillable(['project_id', 'predecessor', 'successor', 'kind', 'lag_days'])]
class PlanDependency extends Model
{
    use BelongsToTenant, HasUlids;

    public const array KINDS = ['FS', 'SS', 'FF', 'SF'];

    public const int MAX_LAG = 365;

    protected function casts(): array
    {
        return ['lag_days' => 'integer'];
    }
}
