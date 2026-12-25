<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Support\Lists;

/** Invoices sent to an address (S-1783). To whom an invoice went is proof and stays as long as the invoice. */
final class ContactInvoices implements ContactRecords
{
    public function area(): string
    {
        return 'invoices';
    }

    public function label(): string
    {
        return __('invoices:title');
    }

    public function export(string $email): array
    {
        $sent = OneAddress::rows(InvoiceDelivery::query(), 'recipient', $email);
        $numbers = Invoice::query()->whereIn('id', Lists::strings($sent->pluck('invoice_id')))->pluck('number', 'id');

        return ['sent' => array_values($sent->map(fn (InvoiceDelivery $d): array => ['invoice' => $numbers[$d->invoice_id] ?? null, 'at' => $d->created_at?->toIso8601ZuluString(), 'as' => $d->kind, 'status' => $d->status, 'subject' => $d->subject, 'message' => $d->message])->all())];
    }

    public function forget(string $email): void {}
}
