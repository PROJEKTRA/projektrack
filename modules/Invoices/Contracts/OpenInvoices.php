<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

use Illuminate\Validation\ValidationException;

/**
 * Issued invoices that are not paid, for modules that remind customers (PRD-INV-17).
 *
 * @phpstan-type OpenInvoice array{id: string, number: string, company_id: string, currency: string, locale: string, issue_date: string, due_date: string, gross_minor: int, open_minor: int}
 */
interface OpenInvoices
{
    /** @return list<OpenInvoice> due before the day and not paid in full, the oldest first, at most 500; or only the one asked for */
    public function overdue(string $day, ?string $id = null): array;

    /**
     * The same for one invoice, locked until the transaction ends, so that no payment comes in between.
     *
     * @return OpenInvoice|null null when nothing is overdue
     */
    public function lock(string $id, string $day): ?array;

    /**
     * Those for which nothing shows that the client got them (S-1803): no handover noted for a client without mail, or
     * every mail to the client failed.
     *
     * @param  list<OpenInvoice>  $invoices
     * @return list<string> ids
     */
    public function undelivered(array $invoices): array;

    /**
     * Addresses that never got an invoice of their customer and are no contact of it, or only since a moment ago (S-1845).
     *
     * @param  array<string, list<string>>  $to  customer => addresses
     * @return list<string> in small letters
     */
    public function newRecipients(array $to): array;

    /**
     * Refuses to send to a new address nobody said they looked at.
     *
     * @param  list<string>  $new
     * @param  list<string>  $confirmed
     *
     * @throws ValidationException
     */
    public function ensureConfirmed(array $new, array $confirmed): void;

    /** The file of the invoice as it was issued. */
    public function pdf(string $id): string;
}
