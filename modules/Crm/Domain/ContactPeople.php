<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Privacy\ContactRecords;
use App\Support\Lists;

/** A person as contact of companies (S-1783). */
final class ContactPeople implements ContactRecords
{
    public function area(): string
    {
        return 'contacts';
    }

    public function label(): string
    {
        return __('crm:title');
    }

    public function export(string $email): array
    {
        $contacts = Contact::query()->where('email_normalized', $email)->orderBy('id')->get();
        $companies = Company::query()->whereIn('id', Lists::strings($contacts->pluck('company_id')))->get()->keyBy('id');

        return ['contacts' => array_values($contacts->map(fn (Contact $c): array => [
            'company' => $companies->get($c->company_id)?->name, 'first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $c->email_normalized, 'phone' => $c->phone, 'position' => $c->position, 'gets_invoices' => $c->invoice_recipient,
        ])->all())];
    }

    public function forget(string $email): void
    {
        Contact::query()->where('email_normalized', $email)->delete();
    }
}
