<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Contracts;

/**
 * Which invoices hold expenses. The module that bills them answers.
 */
interface BilledExpenses
{
    /**
     * @param  list<string>  $expenseIds
     * @return array<string, array{id: string, number: string|null}> by expense, only those a standing invoice or draft holds
     */
    public function invoices(array $expenseIds): array;
}
