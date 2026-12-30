<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

/** The one sum of issued documents (S-1920): the result of the dashboard and the revenue of customers and projects read it. */
interface IssuedIncome
{
    /**
     * Net sums by month of issue, customer and what the documents name, in their own currency. Every issued document
     * counts with its sign: a credit note and a cancellation take off in the month they were issued, and a down
     * payment is what the final invoice took off. They go where the document they correct went.
     *
     * @param  string  $from  first and last day of issue (Y-m-d), both included
     * @return list<array{month: string, company_id: string, project_id: string|null, contract_id: string|null, contract_number: string|null, currency: string, net_minor: int, expenses_minor: int}> "expenses_minor" is the part of the net that is expenses passed on, "contract_id" the contract of a monthly invoice
     */
    public function sums(string $from, string $to): array;

    /**
     * What counts as income in one currency, a sum for each document. Documents in euros that carry their value in
     * the convertible mark are in it, converted at the rate fixed by law, which is the one on them.
     *
     * @return array{amounts: list<array{0: string, 1: int}>, other: bool, converted: bool} month and minor units; "other" when documents in further currencies are left out
     */
    public function inCurrency(string $from, string $to, string $currency): array;
}
