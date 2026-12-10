<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Domain;

use Modules\Expenses\Contracts\BilledExpenses;

final class NothingBilled implements BilledExpenses
{
    public function invoices(array $expenseIds): array
    {
        return [];
    }
}
