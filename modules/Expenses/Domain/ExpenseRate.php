<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a kilometer or a day away is worth, for a time. A changed rate is a new
 * row; expenses keep the rate they were entered with.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $type mileage or per_diem
 * @property string $name
 * @property string $rate
 * @property string $currency
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 */
#[Fillable(['type', 'name', 'rate', 'currency', 'valid_from', 'valid_to'])]
class ExpenseRate extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'valid_from' => 'date', 'valid_to' => 'date'];
    }
}
