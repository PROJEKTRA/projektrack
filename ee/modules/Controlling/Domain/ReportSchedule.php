<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Controlling\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A report that is sent by mail at fixed times (S-1924).
 *
 * @property CarbonImmutable|null $next_at
 */
#[Fillable(['owner_id', 'report', 'only_for', 'period', 'file_format', 'every', 'weekday', 'monthday', 'at_time', 'send_empty', 'next_at'])]
class ReportSchedule extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_schedules';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['send_empty' => 'boolean', 'next_at' => 'immutable_datetime', 'weekday' => 'integer', 'monthday' => 'integer'];
    }
}
