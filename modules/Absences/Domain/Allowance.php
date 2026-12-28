<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Vacation of a person in a year, in half days; without a row the setting counts.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property int $year
 * @property int|null $halves null: the vacation of the company
 * @property int $carried_halves from the year before
 * @property int $carried_parts the hours beside them, in parts of a day (DayParts)
 * @property bool $carried_over they came by the carry-over, not by hand (S-1846)
 */
#[Fillable(['user_id', 'year', 'halves', 'carried_halves', 'carried_parts', 'carried_over'])]
class Allowance extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_allowances';

    protected function casts(): array
    {
        return ['year' => 'integer', 'halves' => 'integer', 'carried_halves' => 'integer', 'carried_parts' => 'integer', 'carried_over' => 'boolean'];
    }
}
