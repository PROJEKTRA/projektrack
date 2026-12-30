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
 * One report for one person at one time (S-1924).
 *
 * @property string $id
 * @property string $schedule_id
 * @property string $user_id
 * @property string $status
 * @property CarbonImmutable $due_at
 */
#[Fillable(['schedule_id', 'user_id', 'due_at', 'status'])]
class ReportDelivery extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'controlling_deliveries';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['due_at' => 'immutable_datetime'];
    }
}
