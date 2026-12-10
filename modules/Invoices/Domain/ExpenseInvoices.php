<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use Modules\Expenses\Contracts\BilledExpenses;

final class ExpenseInvoices implements BilledExpenses
{
    public function invoices(array $expenseIds): array
    {
        // Read with a lock: taking an expense back must see an invoice that was saved a moment ago.
        $held = InvoiceExpense::query()->whereIn('active_key', $expenseIds)->sharedLock()->get(['id', 'tenant_id', 'invoice_id', 'active_key']);
        $numbers = Invoice::query()->whereIn('id', $held->pluck('invoice_id')->unique()->values())->pluck('number', 'id');
        $result = [];
        foreach ($held as $row) {
            $number = $numbers->get($row->invoice_id);
            $result[(string) $row->active_key] = ['id' => $row->invoice_id, 'number' => is_string($number) ? $number : null];
        }

        return $result;
    }
}
