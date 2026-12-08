<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Timesheets\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A month that is locked or was reopened (S-0948).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $month
 * @property bool $locked
 */
#[Fillable(['month', 'locked'])]
class TimePeriod extends Model
{
    use BelongsToTenant, HasUlids;

    public static function isLocked(string $date): bool
    {
        return self::query()->where('month', substr($date, 0, 7))->where('locked', true)->exists();
    }

    /**
     * Whether the month is locked, read under a shared lock on its row until the
     * transaction ends (BL-032): a month close waits for bookings and approvals
     * that saw the month open. A missing row is created open.
     */
    public static function lockedForWrite(string $date): bool
    {
        $month = substr($date, 0, 7);
        $row = self::query()->where('month', $month)->sharedLock()->first();
        if ($row === null) {
            self::query()->createOrFirst(['month' => $month], ['locked' => false]);
            $row = self::query()->where('month', $month)->sharedLock()->firstOrFail();
        }

        return $row->locked;
    }

    protected function casts(): array
    {
        return ['locked' => 'boolean'];
    }
}
