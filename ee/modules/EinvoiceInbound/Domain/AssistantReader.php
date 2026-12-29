<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Assistant\ExactReader;
use App\I18n\Formats;
use App\Models\User;
use App\Settings\Settings;

/** An e-invoice given to the assistant is read by the program and taken in as on the page of supplier invoices (S-1864). */
final class AssistantReader implements ExactReader
{
    public function __construct(private readonly InvoiceReader $reader, private readonly Formats $formats, private readonly Settings $settings) {}

    public function module(): string
    {
        return 'einvoice_inbound';
    }

    public function recognize(User $user, string $bytes): ?array
    {
        try {
            $invoice = $this->reader->read($bytes);
        } catch (Unreadable) {
            return null;
        }

        // Our own invoice to a customer is none of a supplier; its text can still be read.
        $plain = fn (mixed $id): string => is_string($id) ? strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $id)) : '';
        $seller = $invoice['seller'];
        // A number can stand in either place: that of a company in BiH is written as a tax number.
        $own = array_filter([$plain($this->settings->get('invoices.vat_id')), $plain($this->settings->get('invoices.tax_number'))]);
        $name = $this->settings->get('invoices.legal_name');
        if (array_intersect($own, [$plain($seller['vat_id']), $plain($seller['tax_number'])]) !== [] || (is_string($name) && trim($name) !== '' && mb_strtolower(trim($name)) === mb_strtolower(trim($seller['name'])))) {
            return null;
        }

        return [
            'text' => (string) __('einvoice_inbound:assistant.found', ['number' => $invoice['number'], 'seller' => $invoice['seller']['name'], 'date' => $invoice['issue_date'], 'amount' => $this->formats->for($user)->money($invoice['gross_minor'], $invoice['currency'])]),
            'url' => $user->can('einvoice_inbound.view') && $user->can('einvoice_inbound.receive') ? route('einvoice_inbound.store', [], false) : null,
        ];
    }
}
