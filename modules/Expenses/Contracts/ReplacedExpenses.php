<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Expenses\Contracts;

/**
 * Expenses a person said are the same cost as an invoice of a supplier (S-1833). They count with that
 * invoice in the result of the period, not here; the expense itself does not change.
 */
interface ReplacedExpenses
{
    /**
     * @param  bool  $assigned  only where the invoice is assigned to a project, as only then it is in the cost of one
     * @return array<string, array{0: int, 1: string}> by expense, the amount with tax and the currency of the invoice that counts for it
     */
    public function amounts(bool $assigned = false): array;
}
