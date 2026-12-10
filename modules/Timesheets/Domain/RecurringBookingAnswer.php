<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $recurring_booking_id
 * @property CarbonInterface $work_date
 * @property bool $booked false when the person did not want it
 */
#[Fillable(['recurring_booking_id', 'work_date', 'booked'])]
class RecurringBookingAnswer extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['work_date' => 'date', 'booked' => 'boolean'];
    }
}
