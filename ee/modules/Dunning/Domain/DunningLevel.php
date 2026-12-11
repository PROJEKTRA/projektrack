<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Domain;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One step of reminding: when, what it costs and what it says.
 *
 * @property string $id
 * @property int $level_no
 * @property int $days_after_due
 * @property int $pay_within_days
 * @property int $fee_minor in the base currency
 * @property int $interest_ppm per year, in millionths
 * @property int $private_interest_ppm the same for private customers
 * @property array<string, array{title?: string, text?: string}> $texts by language
 */
#[Fillable(['level_no', 'days_after_due', 'pay_within_days', 'fee_minor', 'interest_ppm', 'private_interest_ppm', 'texts'])]
class DunningLevel extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['level_no' => 'integer', 'days_after_due' => 'integer', 'pay_within_days' => 'integer', 'fee_minor' => 'integer', 'interest_ppm' => 'integer', 'private_interest_ppm' => 'integer', 'texts' => 'array'];
    }
}
