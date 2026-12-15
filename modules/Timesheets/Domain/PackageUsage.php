<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Support\Lists;
use Modules\Projects\Contracts\PackageUse;

/**
 * Work packages with booked time, a running timer or a recurring booking.
 */
final class PackageUsage implements PackageUse
{
    public function used(array $packageIds): array
    {
        // Booked time is also refused by the database; timers and recurring bookings go with a deleted package
        // (their foreign keys cascade), so they are read with a lock: the range stays closed to new ones until
        // the transaction that removes the packages ends (BL-102). No DISTINCT, PostgreSQL refuses it with a lock.
        $used = Lists::strings(TimeEntry::query()->whereIn('work_package_id', $packageIds)->distinct()->pluck('work_package_id'));
        foreach ([Timer::class, RecurringBooking::class] as $model) {
            $used = [...$used, ...Lists::strings($model::query()->whereIn('work_package_id', $packageIds)->lockForUpdate()->pluck('work_package_id'))];
        }

        return array_values(array_unique($used));
    }
}
