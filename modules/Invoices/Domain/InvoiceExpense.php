<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Tenancy\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * An expense on an invoice, like InvoiceTime. The active key is unique, so an
 * expense is on one standing invoice only; it is emptied when that is cancelled.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property string $expense_id
 * @property CarbonInterface $spent_on
 * @property string|null $active_key
 */
#[Fillable(['invoice_id', 'expense_id', 'active_key', 'spent_on'])]
class InvoiceExpense extends Model
{
    use BelongsToTenant, HasUlids;

    protected function casts(): array
    {
        return ['spent_on' => 'date'];
    }
}
