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
 * The days between the day a person left and the day they came back (S-1782).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property CarbonInterface $first_day
 * @property CarbonInterface $last_day
 */
#[Fillable(['user_id', 'first_day', 'last_day'])]
class AwayPeriod extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_away_periods';

    protected function casts(): array
    {
        return ['first_day' => 'date', 'last_day' => 'date'];
    }
}
