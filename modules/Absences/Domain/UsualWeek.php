<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The usual working week of the company from a day on, until the next one begins (S-1788).
 *
 * @property string $id
 * @property string $tenant_id
 * @property CarbonInterface $valid_from
 * @property list<int> $minutes from Monday to Sunday
 * @property string $created_by
 */
#[Fillable(['valid_from', 'minutes', 'created_by'])]
class UsualWeek extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_usual_weeks';

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'minutes' => 'array'];
    }
}
