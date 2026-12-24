<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One entry of the cash book (S-1733). Never changed and never deleted: a mistake is taken back by a
 * reversing entry.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $number
 * @property string $series_period
 * @property int $series_value
 * @property CarbonInterface $day
 * @property int $amount_minor
 * @property string $currency
 * @property string $description
 * @property string|null $reference
 * @property string|null $reverses_id
 * @property string|null $reason
 * @property string $created_by
 */
#[Fillable(['number', 'series_period', 'series_value', 'day', 'amount_minor', 'currency', 'description', 'reference', 'reverses_id', 'reason', 'created_by'])]
class CashEntry extends Model
{
    use BelongsToTenant, HasUlids;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An entry of the cash book does not change: it is reversed.'));
        static::deleting(fn () => throw new LogicException('An entry of the cash book is never deleted.'));
    }

    protected function casts(): array
    {
        return ['day' => 'date', 'series_value' => 'integer', 'amount_minor' => 'integer'];
    }
}
