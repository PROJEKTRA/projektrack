<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Who gets the report of a schedule (S-1924). */
#[Fillable(['schedule_id', 'user_id'])]
class SchedulePerson extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_schedule_people';
}
