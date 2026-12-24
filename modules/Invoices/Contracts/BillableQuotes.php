<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

namespace Modules\Invoices\Contracts;

use App\Models\User;

/**
 * The accepted quotes that wait for their invoice, for the invoices window
 * (S-1718). The draft is made through the route each row carries, so invoices
 * knows nothing about quotes.
 */
interface BillableQuotes
{
    /** Whether this person may make an invoice from a quote here. */
    public function offered(User $user): bool;

    /**
     * Newest acceptance first; empty where nothing is offered.
     *
     * @return list<array{id: string, number: string, company: string, title: string, net_minor: int, currency: string, url: string}>
     */
    public function waiting(User $user): array;
}
