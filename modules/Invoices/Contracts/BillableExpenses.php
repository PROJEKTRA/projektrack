<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

/**
 * Approved expenses a customer pays for (S-0999). Modules with expenses answer.
 *
 * @phpstan-type BillableExpense array{id: string, date: string, person: string, description: string, net_minor: int, currency: string}
 */
interface BillableExpenses
{
    /**
     * Approved re-billable expenses of these projects that no invoice holds, in date order, at most 500.
     * The amount is without tax only where the company gets the tax on the receipt back.
     *
     * @param  list<string>  $projectIds
     * @return list<BillableExpense> the description is in the language asked for
     */
    public function open(array $projectIds, string $locale): array;

    /**
     * The same for chosen ones, locked until the transaction ends. Others than approved re-billable ones of these projects are left out.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $projectIds
     * @return list<BillableExpense>
     */
    public function lock(array $ids, array $projectIds, string $locale): array;
}
