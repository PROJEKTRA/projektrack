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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A working day of a waiting or approved absence, whole (2) or half (1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $request_id
 * @property string $user_id
 * @property CarbonInterface $day
 * @property int $halves 0 for hours
 * @property int|null $minutes hours off, when the absence is by the hour (S-1854)
 * @property int|null $day_minutes what the person had to work that day
 * @property-read AbsenceRequest $request
 */
#[Fillable(['request_id', 'user_id', 'day', 'halves', 'minutes', 'day_minutes'])]
class AbsenceDay extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    /** @return BelongsTo<AbsenceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AbsenceRequest::class, 'request_id');
    }

    protected function casts(): array
    {
        return ['day' => 'date', 'halves' => 'integer', 'minutes' => 'integer', 'day_minutes' => 'integer'];
    }
}
