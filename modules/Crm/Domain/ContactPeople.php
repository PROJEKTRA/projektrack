<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Crm\Domain;

use App\Audit\AuditLog;
use App\Privacy\ContactRecords;
use App\Privacy\NamesContacts;
use App\Privacy\OneAddress;
use App\Privacy\WarnsOfRemoval;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\ContactsChanged;

/** A person as contact of companies (S-1783). */
final class ContactPeople implements ContactRecords, NamesContacts, WarnsOfRemoval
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
        $contacts = OneAddress::rows(Contact::query(), 'email_normalized', $email);
        $companies = Company::query()->whereIn('id', Lists::strings($contacts->pluck('company_id')))->get()->keyBy('id');

        return ['contacts' => array_values($contacts->map(fn (Contact $c): array => [
            'company' => $companies->get($c->company_id)?->name, 'first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $c->email_normalized, 'phone' => $c->phone, 'position' => $c->position, 'gets_invoices' => $c->invoice_recipient,
        ])->all())];
    }

    public function names(string $email): array
    {
        return array_values(OneAddress::rows(Contact::query(), 'email_normalized', $email)->map(fn (Contact $c): string => trim("{$c->first_name} {$c->last_name}"))->all());
    }

    /** Clients that would be left without anybody who gets their invoices, and people who are a client themselves. */
    public function warnings(string $email): array
    {
        $contacts = OneAddress::rows(Contact::query(), 'email_normalized', $email);
        $gets = Lists::strings($contacts->where('invoice_recipient', true)->pluck('company_id'));
        $others = Lists::strings(Contact::query()->whereIn('company_id', $gets)->where('invoice_recipient', true)->whereKeyNot($contacts->modelKeys())->pluck('company_id'));
        $alone = self::companies(Company::query()->whereKey(array_diff($gets, $others)));
        $private = self::companies(Company::query()->whereKey(Lists::strings($contacts->pluck('company_id')))->whereHas('taxProfiles', fn (Builder $q) => $q->where('tax_status', 'private')));

        return [
            ...($alone === '' ? [] : [__('crm:contacts.only_recipient', ['companies' => $alone])]),
            ...($private === '' ? [] : [__('crm:contacts.private_client', ['companies' => $private])]),
        ];
    }

    public function forget(string $email): void
    {
        $contacts = OneAddress::rows(Contact::query(), 'email_normalized', $email);
        if ($contacts->isEmpty()) {
            return;
        }
        $clients = Company::query()->whereKey(Lists::strings($contacts->pluck('company_id')))->orderBy('number')->pluck('number')->all();
        Contact::query()->whereKey($contacts->modelKeys())->delete();
        foreach (array_unique(Lists::strings($contacts->pluck('company_id'))) as $companyId) {
            event(new ContactsChanged($companyId));
        }
        // Numbers of the clients only: whoever looks after them has to know that a contact is gone.
        app(AuditLog::class)->record('crm.contacts.erased', null, ['companies' => $clients]);
    }

    /** @param  Builder<Company>  $query */
    private static function companies(Builder $query): string
    {
        return implode(', ', Lists::strings($query->orderBy('name')->pluck('name')));
    }
}
