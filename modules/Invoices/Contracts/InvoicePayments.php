<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

use App\Models\User;

/**
 * What a module that sees the bank may do with the payments of invoices (S-1728). The module never reads the
 * tables of invoices: it asks here for the open ones and records a payment through the same rules as a person
 * would (a finalized invoice, no future day, never above what is open).
 *
 * @phpstan-type OpenForPayment array{id: string, number: string, company_id: string, customer: string, currency: string, issue_date: string, gross_minor: int, open_minor: int}
 */
interface InvoicePayments
{
    /** @return list<OpenForPayment> finalized invoices of the currency that are not paid in full, the oldest first, at most 1000 */
    public function open(string $currency): array;

    /** @return list<string> the numbers of all issued documents (any state, any currency), at most 5000: a text that names one of them is about that document */
    public function numbers(): array;

    /**
     * Records a payment of the invoice, or a negative one that takes a payment back. Refused for a user
     * without the right to record payments, for another currency than the invoice and for an invoice that cannot be paid.
     *
     * @return string the id of the payment
     */
    public function record(string $invoiceId, string $currency, string $paidOn, int $amountMinor, string $note, User $actor): string;

    /** Cancelled with nothing paid on it: no payment can be recorded there any more, and none is owed back. */
    public function isClosed(string $invoiceId): bool;
}
