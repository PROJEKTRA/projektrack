<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

/** What repeated invoices will bill, for whoever looks ahead (S-2032). */
interface ComingInvoices
{
    /**
     * Every period that gets its invoice up to a day, as the nightly run makes them: none after the last period or the
     * end of the contract. A draft that waits is one of them until it is issued.
     *
     * @param  string  $until  last day (Y-m-d), included
     * @return list<array{company_id: string, contract_id: string|null, day: string, currency: string, net_minor: int}> "day" is the one the draft is made, also one that is over
     */
    public function until(string $until): array;

    /**
     * Down payments no invoice has taken off yet, less what was given back of them: the final invoice will bill less.
     *
     * @return list<array{company_id: string, project_id: string|null, contract_number: string|null, currency: string, net_minor: int}>
     */
    public function downPayments(): array;

    /** @return list<string> ids of the contracts that are billed by a repeated invoice */
    public function contracts(): array;
}
