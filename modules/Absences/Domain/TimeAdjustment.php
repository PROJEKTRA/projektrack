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
use LogicException;

/**
 * Overtime brought along, paid out or corrected by hand. Never changed: a
 * mistake gets an entry the other way round.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property CarbonInterface $day
 * @property int $minutes negative when taken away
 * @property string $reason
 * @property string $created_by
 */
#[Fillable(['user_id', 'day', 'minutes', 'reason', 'created_by'])]
class TimeAdjustment extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_time_adjustments';

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Adjustments are not changed.'));
        static::deleting(fn () => throw new LogicException('Adjustments are not deleted.'));
    }

    protected function casts(): array
    {
        return ['day' => 'date', 'minutes' => 'integer', 'reason' => 'encrypted'];
    }
}
