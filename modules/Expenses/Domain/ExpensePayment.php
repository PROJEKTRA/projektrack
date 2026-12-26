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
 * The day an approved expense was paid back to the person. A marker only: the
 * expense itself does not change.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $expense_id
 * @property CarbonInterface $paid_back_on
 * @property string $paid_by
 * @property string|null $reference
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['expense_id', 'paid_back_on', 'paid_by', 'reference'])]
class ExpensePayment extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['paid_back_on' => 'date'];
    }
}
