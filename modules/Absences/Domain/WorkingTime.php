<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Absences\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The working time of a person from a day on, until the next one begins.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property CarbonInterface $valid_from
 * @property list<int> $minutes from Monday to Sunday
 */
#[Fillable(['user_id', 'valid_from', 'minutes'])]
class WorkingTime extends Model
{
    use BelongsToTenant, HasUlids;

    protected $table = 'absence_working_times';

    /**
     * Minutes of a day by the working times of a person, oldest first; null before the first.
     *
     * @param  list<WorkingTime>  $times
     */
    public static function minutesOn(array $times, string $date): ?int
    {
        $minutes = null;
        foreach ($times as $time) {
            if ($time->valid_from->toDateString() <= $date) {
                $minutes = $time->minutes[CarbonImmutable::parse($date, 'UTC')->dayOfWeekIso - 1] ?? 0;
            }
        }

        return $minutes;
    }

    /** @return list<WorkingTime> oldest first */
    public static function of(string $userId): array
    {
        return array_values(self::query()->where('user_id', $userId)->orderBy('valid_from')->get()->all());
    }

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'minutes' => 'array'];
    }
}
