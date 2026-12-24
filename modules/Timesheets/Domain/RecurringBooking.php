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
 * @property string $user_id
 * @property string $work_package_id
 * @property string|null $job_role_id the job it books in; empty for the main one
 * @property int $weekdays one bit per day, Monday is 1
 * @property int $minutes
 * @property string|null $description
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 */
#[Fillable(['user_id', 'work_package_id', 'job_role_id', 'weekdays', 'minutes', 'description', 'valid_from', 'valid_to'])]
class RecurringBooking extends Model
{
    use BelongsToTenant, HasUlids;

    /** @return list<int> ISO days of the week, Monday is 1 */
    public function days(): array
    {
        return array_values(array_filter(range(1, 7), fn (int $day): bool => ($this->weekdays & (1 << ($day - 1))) !== 0));
    }

    protected function casts(): array
    {
        return ['weekdays' => 'integer', 'minutes' => 'integer', 'valid_from' => 'date', 'valid_to' => 'date'];
    }
}
